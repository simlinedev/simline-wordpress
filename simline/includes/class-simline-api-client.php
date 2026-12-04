<?php
/**
 * Simline REST API v1 client.
 *
 * @package Simline
 */

defined( 'ABSPATH' ) || exit;

/**
 * Thin client for the public API at https://api.simline.dev (spec: `GET /v1/openapi.json`).
 * Uses the WordPress HTTP API. Every failure is a Simline_Api_Error.
 */
class Simline_Api_Client {

	const DEFAULT_BASE = 'https://api.simline.dev';

	/**
	 * Events the plugin's webhook subscribes to.
	 */
	const WEBHOOK_EVENTS = array( 'message.sent', 'message.delivered', 'message.failed', 'device.online', 'device.offline' );

	/**
	 * API key (`sl_live_…`).
	 *
	 * @var string
	 */
	private $api_key;

	/**
	 * Base URL without a trailing slash.
	 *
	 * @var string
	 */
	private $base;

	/**
	 * Constructor.
	 *
	 * @param string $api_key API key.
	 * @param string $base    Base URL (defaults to the production API).
	 */
	public function __construct( $api_key, $base = self::DEFAULT_BASE ) {
		$this->api_key = (string) $api_key;
		$this->base    = rtrim( (string) $base, '/' );
	}

	/**
	 * `POST /v1/messages`. Returns the stored message (202, or 200 for an idempotent replay).
	 *
	 * @param string $to              E.164 number.
	 * @param string $body            Text, 1–1600 characters.
	 * @param string $from            Sender: `auto`, `dev_…`, `sim_…` or the SIM's number.
	 * @param string $idempotency_key Same key within 24 h returns the original message.
	 * @return array The message (`id`, `status`, `finalStatus`, …).
	 * @throws Simline_Api_Error On failure.
	 */
	public function send_message( $to, $body, $from = 'auto', $idempotency_key = '' ) {
		$payload = array(
			'to'   => (string) $to,
			'body' => (string) $body,
		);
		if ( '' !== $from && 'auto' !== $from ) {
			$payload['from'] = (string) $from;
		}
		if ( '' !== $idempotency_key ) {
			$payload['idempotencyKey'] = substr( (string) $idempotency_key, 0, 255 );
		}
		return $this->request( 'POST', '/v1/messages', $payload );
	}

	/**
	 * `GET /v1/messages/{id}`: the message with its status timeline.
	 *
	 * @param string $id `msg_…`.
	 * @return array
	 * @throws Simline_Api_Error On failure.
	 */
	public function get_message( $id ) {
		return $this->request( 'GET', '/v1/messages/' . rawurlencode( (string) $id ) );
	}

	/**
	 * `GET /v1/messages?limit=`: newest first. Used as the key check (needs scope `read`).
	 *
	 * @param int $limit 1–100.
	 * @return array `{ messages, nextCursor }`.
	 * @throws Simline_Api_Error On failure.
	 */
	public function list_messages( $limit = 5 ) {
		return $this->request( 'GET', '/v1/messages?limit=' . max( 1, min( 100, (int) $limit ) ) );
	}

	/**
	 * `GET /v1/webhooks` (needs `read` + `send`).
	 *
	 * @return array List of endpoints.
	 * @throws Simline_Api_Error On failure.
	 */
	public function list_webhooks() {
		$result = $this->request( 'GET', '/v1/webhooks' );
		return isset( $result['webhooks'] ) && is_array( $result['webhooks'] ) ? $result['webhooks'] : array();
	}

	/**
	 * `POST /v1/webhooks`. The response carries the `whsec_…` secret once.
	 *
	 * @param string $url         Public https URL.
	 * @param string $description Shown in the Simline dashboard.
	 * @return array Endpoint with `id` and `secret`.
	 * @throws Simline_Api_Error On failure.
	 */
	public function create_webhook( $url, $description ) {
		return $this->request(
			'POST',
			'/v1/webhooks',
			array(
				'url'         => (string) $url,
				'events'      => self::WEBHOOK_EVENTS,
				'description' => (string) $description,
			)
		);
	}

	/**
	 * `DELETE /v1/webhooks/{id}`.
	 *
	 * @param string $id `whe_…`.
	 * @return void
	 * @throws Simline_Api_Error On failure.
	 */
	public function delete_webhook( $id ) {
		$this->request( 'DELETE', '/v1/webhooks/' . rawurlencode( (string) $id ) );
	}

	/**
	 * One API call.
	 *
	 * @param string     $method HTTP method.
	 * @param string     $path   Path with query.
	 * @param array|null $body   JSON body.
	 * @return array Decoded JSON (empty for 204).
	 * @throws Simline_Api_Error On failure.
	 */
	private function request( $method, $path, $body = null ) {
		// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exceptions are not output; callers escape user_message().
		if ( '' === $this->api_key ) {
			throw new Simline_Api_Error( 401, 'unauthorized', 'No API key configured' );
		}
		$args = array(
			'method'      => $method,
			'timeout'     => 15,
			'redirection' => 0,
			'user-agent'  => 'Simline-WordPress/' . ( defined( 'SIMLINE_VERSION' ) ? SIMLINE_VERSION : 'dev' ),
			'headers'     => array(
				'Authorization' => 'Bearer ' . $this->api_key,
				'Accept'        => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}

		$response = wp_remote_request( $this->base . $path, $args );
		if ( is_wp_error( $response ) ) {
			throw new Simline_Api_Error( 0, 'network', $response->get_error_message() );
		}

		$status  = (int) wp_remote_retrieve_response_code( $response );
		$raw     = (string) wp_remote_retrieve_body( $response );
		$decoded = '' === $raw ? array() : json_decode( $raw, true );

		if ( $status >= 200 && $status < 300 ) {
			if ( ! is_array( $decoded ) ) {
				throw new Simline_Api_Error( $status, 'invalid_response', 'The API returned a response that is not JSON' );
			}
			return $decoded;
		}

		$code    = is_array( $decoded ) && isset( $decoded['error'] ) && is_string( $decoded['error'] ) ? $decoded['error'] : 'http_' . $status;
		$message = is_array( $decoded ) && isset( $decoded['message'] ) && is_string( $decoded['message'] ) ? $decoded['message'] : 'HTTP ' . $status;
		$retry   = (int) wp_remote_retrieve_header( $response, 'retry-after' );
		throw new Simline_Api_Error( $status, $code, $message, $retry );
		// phpcs:enable
	}
}
