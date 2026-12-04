<?php
/**
 * Contact Form 7 and WPForms alerts.
 *
 * @package Simline
 */

defined( 'ABSPATH' ) || exit;

/**
 * Texts the shop's numbers when a Contact Form 7 or WPForms form is submitted. Visitors are
 * never texted: forms do not collect consent for that.
 */
class Simline_Forms {

	/**
	 * Longest field summary in an alert.
	 */
	const SUMMARY_LENGTH = 300;

	/**
	 * Registers hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'wpcf7_submit', array( __CLASS__, 'on_cf7' ), 10, 2 );
		add_action( 'wpforms_process_complete', array( __CLASS__, 'on_wpforms' ), 10, 4 );
	}

	/**
	 * Which supported form plugins are active.
	 *
	 * @return string[] Names.
	 */
	public static function detected() {
		$found = array();
		if ( defined( 'WPCF7_VERSION' ) ) {
			$found[] = 'Contact Form 7';
		}
		if ( function_exists( 'wpforms' ) ) {
			$found[] = 'WPForms';
		}
		return $found;
	}

	/**
	 * Contact Form 7 accepted a submission (whether or not its email went out: a text is
	 * most useful exactly when the email failed). Spam and invalid submissions are ignored.
	 *
	 * @param WPCF7_ContactForm $form   Form.
	 * @param array             $result Result, with `status`.
	 * @return void
	 */
	public static function on_cf7( $form, $result = array() ) {
		$status = is_array( $result ) && isset( $result['status'] ) ? $result['status'] : '';
		if ( ! in_array( $status, array( 'mail_sent', 'mail_failed' ), true ) || ! class_exists( 'WPCF7_Submission' ) ) {
			return;
		}
		$submission = WPCF7_Submission::get_instance();
		if ( ! $submission ) {
			return;
		}
		$fields = array();
		foreach ( (array) $submission->get_posted_data() as $name => $value ) {
			if ( 0 === strpos( (string) $name, '_' ) ) {
				continue;
			}
			$label            = preg_replace( '/^your[-_]/', '', (string) $name );
			$label            = ucfirst( str_replace( array( '-', '_' ), ' ', $label ) );
			$fields[ $label ] = $value;
		}
		self::alert( 'cf7-' . $form->id(), (string) $form->title(), $fields );
	}

	/**
	 * WPForms saved an entry.
	 *
	 * @param array $fields    Fields (each with `name` and `value`).
	 * @param array $entry     Raw entry.
	 * @param array $form_data Form settings.
	 * @param int   $entry_id  Entry id.
	 * @return void
	 */
	public static function on_wpforms( $fields, $entry, $form_data, $entry_id = 0 ) {
		unset( $entry, $entry_id );
		$named = array();
		foreach ( (array) $fields as $field ) {
			if ( is_array( $field ) && isset( $field['name'], $field['value'] ) ) {
				$named[ (string) $field['name'] ] = $field['value'];
			}
		}
		$title = isset( $form_data['settings']['form_title'] ) ? (string) $form_data['settings']['form_title'] : '';
		$id    = isset( $form_data['id'] ) ? (int) $form_data['id'] : 0;
		self::alert( 'wpforms-' . $id, $title, $named );
	}

	/**
	 * `Name: Ada; Message: Hello…`, at most SUMMARY_LENGTH characters.
	 *
	 * @param array $fields Label => value.
	 * @return string
	 */
	public static function summary( array $fields ) {
		$parts = array();
		foreach ( $fields as $label => $value ) {
			if ( is_array( $value ) ) {
				$value = implode( ', ', array_filter( array_map( 'strval', array_filter( $value, 'is_scalar' ) ) ) );
			}
			$value = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $value ) ) );
			if ( '' === $value ) {
				continue;
			}
			$parts[] = trim( (string) $label ) . ': ' . $value;
		}
		$summary = implode( '; ', $parts );
		if ( Simline_Template::length( $summary ) > self::SUMMARY_LENGTH ) {
			$summary = rtrim( mb_substr( $summary, 0, self::SUMMARY_LENGTH - 1, 'UTF-8' ) ) . '…';
		}
		return $summary;
	}

	/**
	 * Queues the alert to every shop number.
	 *
	 * @param string $form_key  `cf7-12` or `wpforms-34`.
	 * @param string $form_name Form title.
	 * @param array  $fields    Label => value.
	 * @return int Texts queued.
	 */
	public static function alert( $form_key, $form_name, array $fields ) {
		if ( ! Simline_Settings::get( 'forms_enabled' ) || ! Simline_Settings::has_api_key() ) {
			return 0;
		}
		$numbers = Simline_Plugin::admin_numbers();
		if ( empty( $numbers ) ) {
			return 0;
		}
		$body       = Simline_Template::render(
			Simline_Settings::forms_template(),
			array(
				'form_name' => $form_name,
				'fields'    => self::summary( $fields ),
				'shop_name' => Simline_Settings::shop_name(),
			)
		);
		$submission = wp_generate_uuid4();
		$queued     = 0;
		foreach ( $numbers as $number ) {
			$queued += Simline_Queue::enqueue(
				array(
					'source'          => 'form',
					'context'         => sanitize_text_field( $form_name ),
					'to'              => $number,
					'body'            => $body,
					'idempotency_key' => 'wp-' . substr( md5( home_url() ), 0, 10 ) . '-' . $form_key . '-' . $submission . '-' . $number,
				)
			) > 0 ? 1 : 0;
		}
		return $queued;
	}
}
