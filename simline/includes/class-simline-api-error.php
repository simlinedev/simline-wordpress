<?php
/**
 * A failed call to the Simline API.
 *
 * @package Simline
 */

defined( 'ABSPATH' ) || exit;

/**
 * Error returned by the Simline REST API (`{ "error": "...", "message": "..." }`) or a
 * transport failure (`network`). Knows whether trying again later can help.
 */
class Simline_Api_Error extends Exception {

	/**
	 * HTTP status, 0 for a network failure.
	 *
	 * @var int
	 */
	private $status;

	/**
	 * The API's `error` code, e.g. `no_device` or `contact_opted_out`.
	 *
	 * @var string
	 */
	private $error_code;

	/**
	 * Seconds from the `Retry-After` header, or 0.
	 *
	 * @var int
	 */
	private $retry_after;

	/**
	 * Constructor.
	 *
	 * @param int    $status      HTTP status (0 for network).
	 * @param string $error_code  API error code.
	 * @param string $message     API message (English, from the server).
	 * @param int    $retry_after Seconds to wait, from Retry-After.
	 */
	public function __construct( $status, $error_code, $message, $retry_after = 0 ) {
		parent::__construct( (string) $message );
		$this->status      = (int) $status;
		$this->error_code  = (string) $error_code;
		$this->retry_after = max( 0, (int) $retry_after );
	}

	/**
	 * HTTP status, 0 for a network failure.
	 *
	 * @return int
	 */
	public function get_status() {
		return $this->status;
	}

	/**
	 * API error code.
	 *
	 * @return string
	 */
	public function get_error_code() {
		return $this->error_code;
	}

	/**
	 * Seconds from the Retry-After header (0 when absent).
	 *
	 * @return int
	 */
	public function get_retry_after() {
		return $this->retry_after;
	}

	/**
	 * Whether the same request may succeed later: network failures, server errors, a phone
	 * session that could not take the message, and rate limits. Everything else (bad key,
	 * opted-out contact, no phone, plan limit, bad number) needs a person to act.
	 *
	 * @return bool
	 */
	public function is_retryable() {
		if ( 0 === $this->status || 429 === $this->status ) {
			return true;
		}
		return $this->status >= 500;
	}

	/**
	 * A translated sentence for the shop owner (order notes, admin notices).
	 *
	 * @return string
	 */
	public function user_message() {
		switch ( $this->error_code ) {
			case 'network':
				return __( 'Could not reach Simline. Check that this site can make outgoing HTTPS requests.', 'simline' );
			case 'unauthorized':
				return __( 'The Simline API key is invalid or was revoked. Add a new key in Simline settings.', 'simline' );
			case 'forbidden':
				return __( 'The Simline API key is missing a permission. Create a key with both the "send" and "read" scopes.', 'simline' );
			case 'contact_opted_out':
				return __( 'The customer replied STOP and opted out of texts. They can opt back in by texting START.', 'simline' );
			case 'no_device':
				return __( 'No phone could send the text. Open the Simline app on your phone and check it is connected.', 'simline' );
			case 'device_update_required':
				return __( 'The Simline app on your phone is out of date and must be updated before it can send.', 'simline' );
			case 'plan_limit_texts':
				return __( "This month's texts on your Simline plan are used up.", 'simline' );
			case 'usage_limit':
			case 'ramp_limit':
				return __( "Today's sending limit for your Simline workspace is reached. The text will be tried again later.", 'simline' );
			case 'workspace_suspended':
			case 'sending_paused_review':
				return __( 'Sending is paused for your Simline workspace. Contact Simline support.', 'simline' );
			case 'dispatch_failed':
				return __( "Your phone's connection could not take the text. It will be tried again.", 'simline' );
			case 'bad_request':
				/* translators: %s: the API's explanation, in English. */
				return sprintf( __( 'Simline refused the text: %s', 'simline' ), $this->getMessage() );
			default:
				/* translators: 1: HTTP status code, 2: the API's explanation, in English. */
				return sprintf( __( 'Simline error (%1$d): %2$s', 'simline' ), $this->status, $this->getMessage() );
		}
	}
}
