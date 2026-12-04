<?php
/**
 * Delivery updates from Simline.
 *
 * @package Simline
 */

defined( 'ABSPATH' ) || exit;

/**
 * `POST /wp-json/simline/v1/webhook`: signed Simline webhooks (message.sent / delivered /
 * failed, device.online / offline). Requests without a valid `Simline-Signature` are refused
 * before anything is read. The endpoint is created in Simline with the site's API key when
 * the key is saved, and deleted when the key is removed or the plugin uninstalled.
 */
class Simline_Webhook {

	const NAMESPACE_V1 = 'simline/v1';
	const ROUTE        = '/webhook';

	/**
	 * Registers the REST route.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_route' ) );
	}

	/**
	 * Route registration.
	 *
	 * @return void
	 */
	public static function register_route() {
		register_rest_route(
			self::NAMESPACE_V1,
			self::ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle' ),
				'permission_callback' => array( __CLASS__, 'verify_request' ),
			)
		);
	}

	/**
	 * Public URL of the endpoint.
	 *
	 * @return string
	 */
	public static function url() {
		return rest_url( self::NAMESPACE_V1 . self::ROUTE );
	}

	/**
	 * Permission check: the body must be signed with this site's webhook secret.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public static function verify_request( $request ) {
		$secret = Simline_Settings::get_secret( 'webhook_secret' );
		$header = (string) $request->get_header( 'simline_signature' );
		if ( '' === $secret || ! Simline_Signature::verify( $secret, $header, (string) $request->get_body() ) ) {
			return new WP_Error( 'simline_bad_signature', 'Invalid signature', array( 'status' => 401 ) );
		}
		return true;
	}

	/**
	 * Handles a verified event.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function handle( $request ) {
		$event = json_decode( (string) $request->get_body(), true );
		if ( ! is_array( $event ) || empty( $event['id'] ) || empty( $event['type'] ) ) {
			return new WP_REST_Response( array( 'ok' => false ), 400 );
		}
		self::process_event( $event );
		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}

	/**
	 * Applies an event. Events repeat (retries, replays) and can arrive out of order: each id
	 * is handled once, and a status only moves forward.
	 *
	 * @param array $event `{ id, type, createdAt, data }`.
	 * @return void
	 */
	public static function process_event( array $event ) {
		$seen_key = 'simline_evt_' . md5( (string) $event['id'] );
		if ( get_transient( $seen_key ) ) {
			return;
		}
		set_transient( $seen_key, 1, DAY_IN_SECONDS );

		$data = isset( $event['data'] ) && is_array( $event['data'] ) ? $event['data'] : array();
		$type = (string) $event['type'];

		if ( 0 === strpos( $type, 'message.' ) && ! empty( $data['id'] ) ) {
			$row = Simline_Log::find_by_message_id( (string) $data['id'] );
			if ( null !== $row ) {
				Simline_Queue::apply_message( $row, $data );
			}
			return;
		}

		if ( 0 === strpos( $type, 'device.' ) && ! empty( $data['deviceId'] ) ) {
			$devices                      = Simline_Settings::devices();
			$devices[ $data['deviceId'] ] = array(
				'name'     => isset( $data['name'] ) ? sanitize_text_field( (string) $data['name'] ) : '',
				'status'   => 'device.online' === $type ? 'online' : 'offline',
				'presence' => isset( $data['presence'] ) ? sanitize_key( (string) $data['presence'] ) : '',
				'at'       => isset( $data['at'] ) ? sanitize_text_field( (string) $data['at'] ) : gmdate( 'c' ),
			);
			update_option( Simline_Settings::DEVICES_OPTION, array_slice( $devices, -20, null, true ), false );
		}
	}

	/**
	 * Creates the webhook in Simline for this site (replacing a previous one), and stores its
	 * secret. Simline only delivers to public https URLs; on a local site this fails and the
	 * plugin falls back to polling for statuses.
	 *
	 * @return true|Simline_Api_Error
	 */
	public static function register_remote() {
		$client = Simline_Settings::client();
		self::unregister_remote();
		try {
			$created = $client->create_webhook(
				self::url(),
				/* translators: %s: site name. */
				sprintf( __( 'WordPress: %s', 'simline' ), wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) )
			);
		} catch ( Simline_Api_Error $error ) {
			return $error;
		}
		if ( empty( $created['id'] ) || empty( $created['secret'] ) ) {
			return new Simline_Api_Error( 500, 'invalid_response', 'Webhook created without a secret' );
		}
		Simline_Settings::set_secret( 'webhook_id', (string) $created['id'] );
		Simline_Settings::set_secret( 'webhook_secret', (string) $created['secret'] );
		return true;
	}

	/**
	 * Deletes this site's webhook in Simline (best effort) and forgets its secret.
	 *
	 * @return void
	 */
	public static function unregister_remote() {
		$id = Simline_Settings::get_secret( 'webhook_id' );
		if ( '' !== $id && Simline_Settings::has_api_key() ) {
			try {
				Simline_Settings::client()->delete_webhook( $id );
			} catch ( Simline_Api_Error $error ) {
				unset( $error ); // Already gone, or the key was revoked: nothing to clean up.
			}
		}
		Simline_Settings::set_secret( 'webhook_id', '' );
		Simline_Settings::set_secret( 'webhook_secret', '' );
	}
}
