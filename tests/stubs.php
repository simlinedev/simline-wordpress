<?php
/**
 * Minimal stand-ins for WordPress and WooCommerce classes used by the plugin.
 *
 * @package Simline
 */

// phpcs:ignoreFile

class WP_Error {
	private $message;
	public function __construct( $code = '', $message = '' ) {
		$this->message = $message;
	}
	public function get_error_message() {
		return $this->message;
	}
}

class WC_Order {
	public $meta  = array();
	public $notes = array();
	public $props = array();
	public $saved = 0;
	public function __construct( array $props = array(), array $meta = array() ) {
		$this->props = array_merge(
			array(
				'id'                 => 42,
				'billing_first_name' => 'Ada',
				'billing_last_name'  => 'Lovelace',
				'billing_phone'      => '+33 6 12 34 56 78',
				'billing_country'    => 'FR',
				'total'              => '59.90',
				'currency'           => 'EUR',
				'status'             => 'processing',
			),
			$props
		);
		$this->meta  = $meta;
	}
	public function get_id() { return $this->props['id']; }
	public function get_order_number() { return (string) $this->props['id']; }
	public function get_billing_first_name() { return $this->props['billing_first_name']; }
	public function get_billing_last_name() { return $this->props['billing_last_name']; }
	public function get_billing_phone() { return $this->props['billing_phone']; }
	public function get_shipping_phone() { return ''; }
	public function get_billing_country() { return $this->props['billing_country']; }
	public function get_total() { return $this->props['total']; }
	public function get_currency() { return $this->props['currency']; }
	public function get_status() { return $this->props['status']; }
	public function get_meta( $key ) { return isset( $this->meta[ $key ] ) ? $this->meta[ $key ] : ''; }
	public function update_meta_data( $key, $value ) { $this->meta[ $key ] = $value; }
	public function add_order_note( $note ) { $this->notes[] = $note; }
	public function save() { $this->saved++; }
	public function save_meta_data() { $this->saved++; }
}

/** In-memory stand-in for $wpdb, enough for Simline_Log. */
class Simline_Fake_Wpdb {
	public $prefix    = 'wp_';
	public $insert_id = 0;
	public $rows      = array();
	public function prepare( $query, ...$args ) {
		return array( $query, $args );
	}
	public function insert( $table, $row ) {
		$this->insert_id++;
		$row['id']                       = $this->insert_id;
		$this->rows[ $this->insert_id ] = array_merge(
			array(
				'context'         => '',
				'order_id'        => null,
				'idempotency_key' => '',
				'message_id'      => '',
				'final'           => 0,
				'api_attempt'     => 0,
				'tries'           => 0,
				'error_code'      => '',
				'error_message'   => '',
			),
			$row
		);
		return 1;
	}
	public function update( $table, $fields, $where ) {
		$this->rows[ $where['id'] ] = array_merge( $this->rows[ $where['id'] ], $fields );
		return 1;
	}
	public function get_var( $prepared ) {
		list( $query, $args ) = $prepared;
		foreach ( $this->rows as $row ) {
			if ( false !== strpos( $query, 'idempotency_key' ) && $row['idempotency_key'] === $args[1] ) {
				return $row['id'];
			}
		}
		return null;
	}
	public function get_row( $prepared ) {
		list( $query, $args ) = $prepared;
		foreach ( array_reverse( $this->rows ) as $row ) {
			if ( false !== strpos( $query, 'WHERE id' ) && (int) $row['id'] === (int) $args[1] ) {
				return $row;
			}
			if ( false !== strpos( $query, 'message_id' ) && $row['message_id'] === $args[1] ) {
				return $row;
			}
		}
		return null;
	}
}
