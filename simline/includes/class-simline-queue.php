<?php
/**
 * Background sending.
 *
 * @package Simline
 */

defined( 'ABSPATH' ) || exit;

/**
 * Texts are sent in the background through Action Scheduler (bundled with WooCommerce), or
 * WP-Cron without WooCommerce, so checkout and status changes never wait for the API.
 * Transient failures are retried with backoff. Without a webhook (e.g. a site that is not
 * reachable from the internet), the final status is fetched a few times instead.
 */
class Simline_Queue {

	const SEND_HOOK = 'simline_send_text';
	const POLL_HOOK = 'simline_poll_text';
	const GROUP     = 'simline';
	const MAX_TRIES = 5;

	/**
	 * Delays (seconds) between status polls when there is no webhook.
	 */
	const POLL_DELAYS = array( 60, 120, 300, 900, 3600, 10800 );

	/**
	 * Registers the background hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( self::SEND_HOOK, array( __CLASS__, 'process' ) );
		add_action( self::POLL_HOOK, array( __CLASS__, 'poll' ) );
	}

	/**
	 * Queues a text. Returns the log row id, or 0 if a text with the same idempotency key was
	 * already queued (e.g. an order going back to a status it already texted about).
	 *
	 * @param array $job      {source, context, order_id, to, body, idempotency_key}.
	 * @param bool  $schedule Whether to schedule the send (false: the caller calls process()).
	 * @return int
	 */
	public static function enqueue( array $job, $schedule = true ) {
		$key = isset( $job['idempotency_key'] ) ? (string) $job['idempotency_key'] : '';
		if ( '' !== $key && Simline_Log::exists_for_key( $key ) ) {
			return 0;
		}
		$id = Simline_Log::insert(
			array(
				'source'          => (string) $job['source'],
				'context'         => isset( $job['context'] ) ? (string) $job['context'] : '',
				'order_id'        => empty( $job['order_id'] ) ? null : (int) $job['order_id'],
				'to_number'       => (string) $job['to'],
				'body'            => (string) $job['body'],
				'idempotency_key' => $key,
			)
		);
		if ( $id > 0 && $schedule ) {
			self::schedule( self::SEND_HOOK, $id, 0 );
		}
		return $id;
	}

	/**
	 * Sends a queued text now (also used for manual sends from the order screen).
	 *
	 * @param int $id Log row id.
	 * @return array|null The updated row, or null if there was nothing to send.
	 */
	public static function process( $id ) {
		$row = Simline_Log::get( (int) $id );
		if ( null === $row || 'pending' !== $row['status'] ) {
			return $row;
		}
		$tries = (int) $row['tries'] + 1;
		try {
			$message = Simline_Settings::client()->send_message(
				$row['to_number'],
				$row['body'],
				Simline_Settings::sender(),
				$row['idempotency_key']
			);
		} catch ( Simline_Api_Error $error ) {
			if ( $error->is_retryable() && $tries < self::MAX_TRIES ) {
				Simline_Log::update(
					$row['id'],
					array(
						'tries'         => $tries,
						'error_code'    => $error->get_error_code(),
						'error_message' => $error->getMessage(),
					)
				);
				$delay = min( 6 * HOUR_IN_SECONDS, max( $error->get_retry_after(), 60 * ( 2 ** $tries ) ) );
				self::schedule( self::SEND_HOOK, (int) $row['id'], $delay );
				return Simline_Log::get( $row['id'] );
			}
			Simline_Log::update(
				$row['id'],
				array(
					'tries'         => $tries,
					'status'        => 'failed',
					'final'         => 1,
					'error_code'    => $error->get_error_code(),
					'error_message' => $error->getMessage(),
				)
			);
			$updated = Simline_Log::get( $row['id'] );
			/**
			 * A text could not be handed to Simline.
			 *
			 * @param array             $row   Log row.
			 * @param Simline_Api_Error $error The error.
			 */
			do_action( 'simline_text_not_sent', $updated, $error );
			return $updated;
		}

		Simline_Log::update(
			$row['id'],
			array(
				'tries'         => 0,
				'message_id'    => isset( $message['id'] ) ? (string) $message['id'] : '',
				'status'        => 'queued',
				'error_code'    => '',
				'error_message' => '',
			)
		);
		$updated = self::apply_message( Simline_Log::get( $row['id'] ), $message );
		if ( null !== $updated && ! (int) $updated['final'] && '' === Simline_Settings::get_secret( 'webhook_id' ) ) {
			self::schedule( self::POLL_HOOK, (int) $row['id'], self::POLL_DELAYS[0] );
		}
		return $updated;
	}

	/**
	 * Fetches the status of a sent text (no webhook configured).
	 *
	 * @param int $id Log row id.
	 * @return void
	 */
	public static function poll( $id ) {
		$row = Simline_Log::get( (int) $id );
		if ( null === $row || (int) $row['final'] || '' === $row['message_id'] ) {
			return;
		}
		$polls = (int) $row['tries'] + 1;
		Simline_Log::update( $row['id'], array( 'tries' => $polls ) );
		try {
			$message = Simline_Settings::client()->get_message( $row['message_id'] );
			$row     = self::apply_message( Simline_Log::get( $row['id'] ), $message );
		} catch ( Simline_Api_Error $error ) {
			if ( ! $error->is_retryable() ) {
				return;
			}
		}
		if ( null !== $row && ! (int) $row['final'] && isset( self::POLL_DELAYS[ $polls ] ) ) {
			self::schedule( self::POLL_HOOK, (int) $row['id'], self::POLL_DELAYS[ $polls ] );
		}
	}

	/**
	 * Applies a Simline message (API response or webhook data) to its log row if it moves the
	 * row forward, and announces the change.
	 *
	 * @param array|null $row     Log row.
	 * @param array      $message Message.
	 * @return array|null The row after the update.
	 */
	public static function apply_message( $row, array $message ) {
		if ( null === $row || ! isset( $message['status'] ) ) {
			return $row;
		}
		$status  = (string) $message['status'];
		$attempt = isset( $message['attempt'] ) ? (int) $message['attempt'] : 0;
		if ( ! Simline_Log::is_forward( $row['status'], $status, (int) $row['api_attempt'], $attempt ) ) {
			return $row;
		}
		$fields = array(
			'status'      => $status,
			'final'       => ! empty( $message['finalStatus'] ) ? 1 : 0,
			'api_attempt' => $attempt,
		);
		if ( ! empty( $message['errorCode'] ) ) {
			$fields['error_code'] = (string) $message['errorCode'];
		}
		Simline_Log::update( $row['id'], $fields );
		$updated = Simline_Log::get( $row['id'] );
		/**
		 * A text's status moved forward (queued, sent, delivered, failed…).
		 *
		 * @param array  $updated  Log row after the change.
		 * @param string $previous Previous status.
		 */
		do_action( 'simline_text_status', $updated, (string) $row['status'] );
		return $updated;
	}

	/**
	 * Schedules a background action.
	 *
	 * @param string $hook  Hook.
	 * @param int    $id    Log row id.
	 * @param int    $delay Seconds from now.
	 * @return void
	 */
	private static function schedule( $hook, $id, $delay ) {
		$args = array( (int) $id );
		if ( function_exists( 'as_schedule_single_action' ) ) {
			if ( $delay <= 0 && function_exists( 'as_enqueue_async_action' ) ) {
				as_enqueue_async_action( $hook, $args, self::GROUP );
			} else {
				as_schedule_single_action( time() + (int) $delay, $hook, $args, self::GROUP );
			}
			return;
		}
		wp_schedule_single_event( time() + (int) $delay, $hook, $args );
	}

	/**
	 * Removes every scheduled action of the plugin.
	 *
	 * @return void
	 */
	public static function unschedule_all() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), self::GROUP );
		}
		wp_unschedule_hook( self::SEND_HOOK );
		wp_unschedule_hook( self::POLL_HOOK );
	}
}
