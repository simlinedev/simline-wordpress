<?php
/**
 * Background sending: retries, permanent failures, status updates.
 *
 * @package Simline
 */

namespace Simline\Tests;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Simline_Log;
use Simline_Queue;
use Simline_Settings;
use Simline_Webhook;

class QueueTest extends TestCase {

	/** @var array Scheduled events. */
	private $scheduled = array();

	/** @var array Response queue for wp_remote_request. */
	private $responses = array();

	protected function set_up() {
		parent::set_up();
		$this->options['simline_secrets'] = array(
			'api_key'    => Simline_Settings::encrypt( 'sl_live_testkey123456' ),
			'webhook_id' => Simline_Settings::encrypt( 'whe_1' ),
		);
		$scheduled = &$this->scheduled;
		Functions\when( 'wp_schedule_single_event' )->alias(
			static function ( $time, $hook, $args ) use ( &$scheduled ) {
				$scheduled[] = array( $hook, $args, $time - time() );
				return true;
			}
		);
		$responses = &$this->responses;
		Functions\when( 'wp_remote_request' )->alias(
			static function () use ( &$responses ) {
				return array_shift( $responses );
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( static function ( $r ) { return $r['code']; } );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static function ( $r ) { return json_encode( $r['body'] ); } );
		Functions\when( 'wp_remote_retrieve_header' )->justReturn( '' );
		Functions\when( 'apply_filters' )->returnArg( 2 );
	}

	private function queue_one() {
		return Simline_Queue::enqueue(
			array(
				'source'          => 'order_status',
				'context'         => 'processing',
				'order_id'        => 42,
				'to'              => '+33612345678',
				'body'            => 'Hello',
				'idempotency_key' => 'k1',
			)
		);
	}

	public function test_enqueue_schedules_and_dedupes() {
		$id = $this->queue_one();
		$this->assertSame( array( Simline_Queue::SEND_HOOK, array( $id ), 0 ), $this->scheduled[0] );
		$this->assertSame( 0, $this->queue_one() );
		$this->assertCount( 1, $this->scheduled );
	}

	public function test_success_stores_message_id_and_status() {
		$id                = $this->queue_one();
		$this->responses[] = array( 'code' => 202, 'body' => array( 'id' => 'msg_1', 'status' => 'dispatched', 'finalStatus' => false, 'attempt' => 1 ) );
		Actions\expectDone( 'simline_text_status' )->once();
		$row = Simline_Queue::process( $id );
		$this->assertSame( 'msg_1', $row['message_id'] );
		$this->assertSame( 'dispatched', $row['status'] );
	}

	public function test_transient_error_is_retried_with_backoff() {
		$id                = $this->queue_one();
		$this->responses[] = array( 'code' => 503, 'body' => array( 'error' => 'dispatch_failed', 'message' => 'x' ) );
		$row               = Simline_Queue::process( $id );
		$this->assertSame( 'pending', $row['status'] );
		$this->assertSame( 1, $row['tries'] );
		$this->assertSame( Simline_Queue::SEND_HOOK, $this->scheduled[1][0] );
		$this->assertGreaterThanOrEqual( 119, $this->scheduled[1][2] );
	}

	public function test_permanent_error_fails_and_announces() {
		$id                = $this->queue_one();
		$this->responses[] = array( 'code' => 409, 'body' => array( 'error' => 'contact_opted_out', 'message' => 'x' ) );
		Actions\expectDone( 'simline_text_not_sent' )->once();
		$row = Simline_Queue::process( $id );
		$this->assertSame( 'failed', $row['status'] );
		$this->assertSame( 'contact_opted_out', $row['error_code'] );
		$this->assertCount( 1, $this->scheduled );
	}

	public function test_gives_up_after_max_tries() {
		$id = $this->queue_one();
		for ( $i = 0; $i < Simline_Queue::MAX_TRIES; $i++ ) {
			$this->responses[] = array( 'code' => 500, 'body' => array( 'error' => 'internal', 'message' => 'x' ) );
			$row               = Simline_Queue::process( $id );
		}
		$this->assertSame( 'failed', $row['status'] );
	}

	public function test_webhook_events_only_move_forward() {
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
		$id                = $this->queue_one();
		$this->responses[] = array( 'code' => 202, 'body' => array( 'id' => 'msg_1', 'status' => 'dispatched', 'attempt' => 1 ) );
		Simline_Queue::process( $id );

		$event = static function ( $evt, $status, $final ) {
			return array( 'id' => $evt, 'type' => 'message.' . $status, 'data' => array( 'id' => 'msg_1', 'status' => $status, 'finalStatus' => $final, 'attempt' => 1 ) );
		};
		Simline_Webhook::process_event( $event( 'evt_2', 'delivered', true ) );
		Simline_Webhook::process_event( $event( 'evt_1', 'sent', false ) ); // Late, out of order.
		$row = Simline_Log::get( $id );
		$this->assertSame( 'delivered', $row['status'] );
		$this->assertSame( 1, $row['final'] );
	}

	public function test_is_forward() {
		$this->assertTrue( Simline_Log::is_forward( 'queued', 'sent' ) );
		$this->assertFalse( Simline_Log::is_forward( 'delivered', 'sent' ) );
		$this->assertFalse( Simline_Log::is_forward( 'failed', 'delivered' ) );
		$this->assertTrue( Simline_Log::is_forward( 'failed', 'sent', 1, 2 ) );
		$this->assertFalse( Simline_Log::is_forward( 'sent', 'failed', 2, 1 ) );
	}
}
