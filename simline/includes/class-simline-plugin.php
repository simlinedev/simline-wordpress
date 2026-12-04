<?php
/**
 * Bootstrap.
 *
 * @package Simline
 */

defined( 'ABSPATH' ) || exit;

/**
 * Wires the plugin together.
 */
class Simline_Plugin {

	const DAILY_HOOK = 'simline_daily';

	/**
	 * `plugins_loaded`.
	 *
	 * @return void
	 */
	public static function boot() {
		add_action( 'init', array( __CLASS__, 'load_textdomain' ) );
		if ( get_option( Simline_Log::DB_VERSION_OPTION ) !== Simline_Log::DB_VERSION ) {
			Simline_Log::install();
		}
		add_action( self::DAILY_HOOK, array( 'Simline_Log', 'purge' ) );
		Simline_Queue::init();
		Simline_Webhook::init();
		Simline_Forms::init();
		if ( class_exists( 'WooCommerce' ) ) {
			Simline_WooCommerce::init();
		}
		if ( is_admin() && class_exists( 'Simline_Admin' ) ) {
			Simline_Admin::init();
		}
	}

	/**
	 * Loads bundled translations (WordPress.org language packs take precedence once published).
	 *
	 * @return void
	 */
	public static function load_textdomain() {
		load_plugin_textdomain( 'simline', false, dirname( plugin_basename( SIMLINE_FILE ) ) . '/languages' );
	}

	/**
	 * Activation: table and daily clean-up.
	 *
	 * @return void
	 */
	public static function activate() {
		Simline_Log::install();
		if ( ! wp_next_scheduled( self::DAILY_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::DAILY_HOOK );
		}
	}

	/**
	 * Deactivation: stop background work (settings and the webhook stay until uninstall).
	 *
	 * @return void
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( self::DAILY_HOOK );
		Simline_Queue::unschedule_all();
	}

	/**
	 * The shop's own numbers for alerts, in E.164.
	 *
	 * @return string[]
	 */
	public static function admin_numbers() {
		$code = class_exists( 'Simline_WooCommerce' ) ? Simline_WooCommerce::calling_code() : '';
		return Simline_Phone::parse_list( (string) Simline_Settings::get( 'admin_phones' ), $code );
	}

	/**
	 * Human label for a message status.
	 *
	 * @param string $status Status.
	 * @return string
	 */
	public static function status_label( $status ) {
		$labels = array(
			'pending'    => __( 'Waiting', 'simline' ),
			'queued'     => __( 'Queued', 'simline' ),
			'dispatched' => __( 'Sent to phone', 'simline' ),
			'accepted'   => __( 'Sending', 'simline' ),
			'sent'       => __( 'Sent', 'simline' ),
			'delivered'  => __( 'Delivered', 'simline' ),
			'failed'     => __( 'Failed', 'simline' ),
			'skipped'    => __( 'Skipped', 'simline' ),
		);
		return isset( $labels[ $status ] ) ? $labels[ $status ] : (string) $status;
	}

	/**
	 * What triggered a text, for tables and order notes.
	 *
	 * @param string $source  `order_status`, `admin_alert`, `manual`, `form` or `test`.
	 * @param string $context Status slug or form name.
	 * @return string
	 */
	public static function source_label( $source, $context ) {
		switch ( $source ) {
			case 'order_status':
				$name = function_exists( 'wc_get_order_status_name' ) ? wc_get_order_status_name( $context ) : $context;
				/* translators: %s: order status, e.g. Processing. */
				return sprintf( __( 'Order update (%s)', 'simline' ), $name );
			case 'admin_alert':
				return __( 'New order alert', 'simline' );
			case 'manual':
				return __( 'Manual', 'simline' );
			case 'form':
				/* translators: %s: form name. */
				return '' !== $context ? sprintf( __( 'Form alert (%s)', 'simline' ), $context ) : __( 'Form alert', 'simline' );
			case 'test':
				return __( 'Test', 'simline' );
			default:
				return (string) $source;
		}
	}
}
