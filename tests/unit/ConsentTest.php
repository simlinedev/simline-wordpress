<?php
/**
 * Consent gating: only customers who opted in are texted automatically.
 *
 * @package Simline
 */

namespace Simline\Tests;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Simline_Consent;
use Simline_Queue;
use Simline_WooCommerce;
use WC_Order;

class ConsentTest extends TestCase {

	protected function set_up() {
		parent::set_up();
		$this->options['simline_secrets'] = array( 'api_key' => \Simline_Settings::encrypt( 'sl_live_testkey123456' ) );
		Functions\when( 'wc_price' )->justReturn( '<span>59,90&nbsp;&euro;</span>' );
		Functions\when( 'wp_strip_all_tags' )->alias( 'strip_tags' );
		Functions\when( 'wc_get_order_status_name' )->returnArg();
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'wp_schedule_single_event' )->justReturn( true );
	}

	public function test_has_consent() {
		$this->assertTrue( Simline_Consent::has_consent( new WC_Order( array(), array( Simline_Consent::META => 'yes' ) ) ) );
		$this->assertFalse( Simline_Consent::has_consent( new WC_Order( array(), array( Simline_Consent::META => 'no' ) ) ) );
		$this->assertFalse( Simline_Consent::has_consent( new WC_Order() ) );
		$this->assertTrue( Simline_Consent::has_consent( new WC_Order( array(), array( Simline_Consent::BLOCK_FIELD_META => '1' ) ) ) );
		$this->assertFalse( Simline_Consent::has_consent( new WC_Order( array(), array( Simline_Consent::META => 'no', Simline_Consent::BLOCK_FIELD_META => '1' ) ) ) );
	}

	public function test_record_stores_choice_time_and_text() {
		$order = new WC_Order();
		Simline_Consent::record( $order, true, 'Text me updates' );
		$this->assertSame( 'yes', $order->meta[ Simline_Consent::META ] );
		$this->assertSame( 'Text me updates', $order->meta[ Simline_Consent::META_TEXT ] );
		$this->assertNotEmpty( $order->meta[ Simline_Consent::META_AT ] );
	}

	public function test_filter_can_only_restrict() {
		Filters\expectApplied( 'simline_may_text_customer' )->andReturn( true );
		$this->assertFalse( Simline_Consent::may_text_customer( new WC_Order() ) );
	}

	public function test_filter_can_block_a_consenting_customer() {
		Filters\expectApplied( 'simline_may_text_customer' )->andReturn( false );
		$this->assertFalse( Simline_Consent::may_text_customer( new WC_Order( array(), array( Simline_Consent::META => 'yes' ) ) ) );
	}

	public function test_customer_without_consent_is_not_texted_and_gets_one_note() {
		$order = new WC_Order( array(), array( Simline_Consent::META => 'no' ) );
		$this->assertSame( 0, Simline_WooCommerce::maybe_text_customer( $order, 'processing' ) );
		$this->assertSame( 0, Simline_WooCommerce::maybe_text_customer( $order, 'completed' ) );
		$this->assertCount( 0, $GLOBALS['wpdb']->rows );
		$this->assertCount( 1, $order->notes );
	}

	public function test_consenting_customer_is_queued_once_per_status() {
		$order = new WC_Order( array(), array( Simline_Consent::META => 'yes' ) );
		$id    = Simline_WooCommerce::maybe_text_customer( $order, 'processing' );
		$this->assertGreaterThan( 0, $id );
		$row = $GLOBALS['wpdb']->rows[ $id ];
		$this->assertSame( '+33612345678', $row['to_number'] );
		$this->assertSame( 'Hi Ada, thanks for your order #42 (59,90 €)! We are getting it ready. Acme Shop', $row['body'] );
		$this->assertSame( Simline_WooCommerce::idempotency_key( 'https://shop.example', 42, 'status-processing' ), $row['idempotency_key'] );

		// Back to processing later (e.g. after on-hold): no second text.
		$this->assertSame( 0, Simline_WooCommerce::maybe_text_customer( $order, 'processing' ) );
		// A status that is off by default.
		$this->assertSame( 0, Simline_WooCommerce::maybe_text_customer( $order, 'on-hold' ) );
	}

	public function test_disabled_status_and_master_switch() {
		$order                             = new WC_Order( array(), array( Simline_Consent::META => 'yes' ) );
		$this->options['simline_settings'] = array( 'statuses' => array( 'processing' => array( 'enabled' => false, 'template' => '' ) ) );
		$this->assertSame( 0, Simline_WooCommerce::maybe_text_customer( $order, 'processing' ) );
		$this->options['simline_settings'] = array( 'orders_enabled' => false );
		$this->assertSame( 0, Simline_WooCommerce::maybe_text_customer( $order, 'completed' ) );
	}

	public function test_invalid_phone_adds_a_note() {
		$order = new WC_Order( array( 'billing_phone' => '12' ), array( Simline_Consent::META => 'yes' ) );
		$this->assertSame( 0, Simline_WooCommerce::maybe_text_customer( $order, 'processing' ) );
		$this->assertCount( 1, $order->notes );
	}

	public function test_idempotency_key_is_per_site_order_and_event() {
		$a = Simline_WooCommerce::idempotency_key( 'https://a.example', 42, 'status-processing' );
		$this->assertSame( $a, Simline_WooCommerce::idempotency_key( 'https://a.example', 42, 'status-processing' ) );
		$this->assertNotSame( $a, Simline_WooCommerce::idempotency_key( 'https://b.example', 42, 'status-processing' ) );
		$this->assertNotSame( $a, Simline_WooCommerce::idempotency_key( 'https://a.example', 43, 'status-processing' ) );
		$this->assertLessThanOrEqual( 255, strlen( Simline_WooCommerce::idempotency_key( 'https://a.example', PHP_INT_MAX, 'admin-+123456789012345' ) ) );
	}
}
