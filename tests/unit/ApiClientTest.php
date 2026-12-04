<?php
/**
 * API client: requests and error handling.
 *
 * @package Simline
 */

namespace Simline\Tests;

use Brain\Monkey\Functions;
use Simline_Api_Client;
use Simline_Api_Error;

class ApiClientTest extends TestCase {

	/** @var array Last request. */
	private $last = array();

	/**
	 * Fakes the HTTP layer with one response.
	 *
	 * @param mixed $response Array response or WP_Error.
	 */
	private function respond( $response ) {
		$last = &$this->last;
		Functions\when( 'wp_remote_request' )->alias(
			static function ( $url, $args ) use ( $response, &$last ) {
				$last = array( 'url' => $url, 'args' => $args );
				return $response;
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->alias(
			static function ( $r ) {
				return $r['response']['code'];
			}
		);
		Functions\when( 'wp_remote_retrieve_body' )->alias(
			static function ( $r ) {
				return $r['body'];
			}
		);
		Functions\when( 'wp_remote_retrieve_header' )->alias(
			static function ( $r, $name ) {
				return isset( $r['headers'][ $name ] ) ? $r['headers'][ $name ] : '';
			}
		);
	}

	private static function http( $code, $body, array $headers = array() ) {
		return array(
			'response' => array( 'code' => $code ),
			'body'     => is_string( $body ) ? $body : json_encode( $body ),
			'headers'  => $headers,
		);
	}

	private function client() {
		return new Simline_Api_Client( 'sl_live_testkey123456', 'https://api.example/' );
	}

	private function error_of( callable $call ) {
		try {
			$call();
		} catch ( Simline_Api_Error $error ) {
			return $error;
		}
		$this->fail( 'Expected Simline_Api_Error' );
	}

	public function test_send_message_posts_json_with_key_and_idempotency_key() {
		$this->respond( self::http( 202, array( 'id' => 'msg_1', 'status' => 'dispatched', 'finalStatus' => false ) ) );
		$message = $this->client()->send_message( '+33612345678', 'Hello', 'sim_abc', 'wp-1-order-42-status-processing' );

		$this->assertSame( 'msg_1', $message['id'] );
		$this->assertSame( 'https://api.example/v1/messages', $this->last['url'] );
		$this->assertSame( 'POST', $this->last['args']['method'] );
		$this->assertSame( 'Bearer sl_live_testkey123456', $this->last['args']['headers']['Authorization'] );
		$this->assertSame(
			array( 'to' => '+33612345678', 'body' => 'Hello', 'from' => 'sim_abc', 'idempotencyKey' => 'wp-1-order-42-status-processing' ),
			json_decode( $this->last['args']['body'], true )
		);
	}

	public function test_auto_sender_is_omitted() {
		$this->respond( self::http( 200, array( 'id' => 'msg_1', 'status' => 'delivered' ) ) );
		$this->client()->send_message( '+33612345678', 'Hello', 'auto' );
		$this->assertArrayNotHasKey( 'from', json_decode( $this->last['args']['body'], true ) );
		$this->assertArrayNotHasKey( 'idempotencyKey', json_decode( $this->last['args']['body'], true ) );
	}

	public function test_opted_out_contact_is_permanent() {
		$this->respond( self::http( 409, array( 'error' => 'contact_opted_out', 'message' => '+33612345678 replied STOP' ) ) );
		$error = $this->error_of(
			function () {
				$this->client()->send_message( '+33612345678', 'Hello' );
			}
		);
		$this->assertSame( 409, $error->get_status() );
		$this->assertSame( 'contact_opted_out', $error->get_error_code() );
		$this->assertFalse( $error->is_retryable() );
		$this->assertStringContainsString( 'STOP', $error->user_message() );
	}

	public function test_dispatch_failed_is_retryable_with_retry_after() {
		$this->respond( self::http( 503, array( 'error' => 'dispatch_failed', 'message' => 'x' ), array( 'retry-after' => '5' ) ) );
		$error = $this->error_of(
			function () {
				$this->client()->send_message( '+33612345678', 'Hello' );
			}
		);
		$this->assertTrue( $error->is_retryable() );
		$this->assertSame( 5, $error->get_retry_after() );
	}

	public function test_rate_limit_is_retryable_but_plan_limit_is_not() {
		$this->respond( self::http( 429, array( 'error' => 'ramp_limit', 'message' => 'x' ) ) );
		$this->assertTrue( $this->error_of( function () { $this->client()->send_message( '+33612345678', 'Hi' ); } )->is_retryable() );
		$this->respond( self::http( 402, array( 'error' => 'plan_limit_texts', 'message' => 'x' ) ) );
		$this->assertFalse( $this->error_of( function () { $this->client()->send_message( '+33612345678', 'Hi' ); } )->is_retryable() );
	}

	public function test_network_failure() {
		$this->respond( new \WP_Error( 'http_request_failed', 'cURL error 28: timed out' ) );
		$error = $this->error_of(
			function () {
				$this->client()->list_messages();
			}
		);
		$this->assertSame( 'network', $error->get_error_code() );
		$this->assertSame( 0, $error->get_status() );
		$this->assertTrue( $error->is_retryable() );
	}

	public function test_bad_key_and_unexpected_bodies() {
		$this->respond( self::http( 401, array( 'error' => 'unauthorized', 'message' => 'Sign in or provide a valid token' ) ) );
		$this->assertSame( 'unauthorized', $this->error_of( function () { $this->client()->list_messages(); } )->get_error_code() );

		$this->respond( self::http( 502, '<html>Bad gateway</html>' ) );
		$error = $this->error_of( function () { $this->client()->list_messages(); } );
		$this->assertSame( 'http_502', $error->get_error_code() );
		$this->assertTrue( $error->is_retryable() );

		$this->respond( self::http( 200, 'not json' ) );
		$this->assertSame( 'invalid_response', $this->error_of( function () { $this->client()->list_messages(); } )->get_error_code() );
	}

	public function test_no_key_never_calls_the_api() {
		Functions\expect( 'wp_remote_request' )->never();
		$client = new Simline_Api_Client( '' );
		$this->assertSame( 'unauthorized', $this->error_of( function () use ( $client ) { $client->list_messages(); } )->get_error_code() );
	}

	public function test_webhook_calls_use_documented_routes() {
		$this->respond( self::http( 201, array( 'id' => 'whe_1', 'secret' => 'whsec_x' ) ) );
		$this->client()->create_webhook( 'https://shop.example/wp-json/simline/v1/webhook', 'WordPress: Acme' );
		$this->assertSame( 'https://api.example/v1/webhooks', $this->last['url'] );
		$body = json_decode( $this->last['args']['body'], true );
		$this->assertSame( array( 'message.sent', 'message.delivered', 'message.failed', 'device.online', 'device.offline' ), $body['events'] );

		$this->respond( self::http( 204, '' ) );
		$this->client()->delete_webhook( 'whe_1' );
		$this->assertSame( 'DELETE', $this->last['args']['method'] );
		$this->assertSame( 'https://api.example/v1/webhooks/whe_1', $this->last['url'] );
	}
}
