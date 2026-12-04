<?php
/**
 * Phone number normalisation.
 *
 * @package Simline
 */

defined( 'ABSPATH' ) || exit;

/**
 * Turns what customers type into E.164, the only format the API accepts.
 */
class Simline_Phone {

	/**
	 * E.164 as validated by the API.
	 */
	const E164 = '/^\+[1-9]\d{6,14}$/';

	/**
	 * Normalises a number. Accepts `+…`, `00…` (international prefix) and national numbers
	 * when the country calling code is known (a single leading trunk `0` is dropped, as in
	 * most of Europe and Africa).
	 *
	 * @param string $raw          What was typed.
	 * @param string $calling_code Country calling code, e.g. `33` or `+33`; empty if unknown.
	 * @return string|null E.164, or null if it cannot be made valid.
	 */
	public static function to_e164( $raw, $calling_code = '' ) {
		$raw = trim( (string) $raw );
		if ( '' === $raw ) {
			return null;
		}
		$plus   = 0 === strpos( $raw, '+' );
		$digits = preg_replace( '/\D+/', '', $raw );
		if ( '' === $digits ) {
			return null;
		}
		$code = preg_replace( '/\D+/', '', (string) $calling_code );

		if ( $plus ) {
			$number = '+' . $digits;
		} elseif ( 0 === strpos( $digits, '00' ) ) {
			$number = '+' . substr( $digits, 2 );
		} elseif ( '' !== $code ) {
			if ( 0 === strpos( $digits, $code ) && strlen( $digits ) > strlen( $code ) + 8 ) {
				$number = '+' . $digits; // Typed with the country code but without "+".
			} else {
				$number = '+' . $code . preg_replace( '/^0/', '', $digits );
			}
		} else {
			return null;
		}
		return preg_match( self::E164, $number ) ? $number : null;
	}

	/**
	 * Splits a comma, semicolon or newline separated list and keeps the valid numbers.
	 *
	 * @param string $numbers         Numbers.
	 * @param string $calling_code Default country calling code.
	 * @return string[] Unique E.164 numbers.
	 */
	public static function parse_list( $numbers, $calling_code = '' ) {
		$out = array();
		foreach ( preg_split( '/[,;\n]+/', (string) $numbers ) as $item ) {
			$number = self::to_e164( $item, $calling_code );
			if ( null !== $number ) {
				$out[ $number ] = true;
			}
		}
		return array_keys( $out );
	}

	/**
	 * `+33 6 12 34 56 78` → `+33 6•••••78`, for logs shown to staff.
	 *
	 * @param string $e164 Number.
	 * @return string
	 */
	public static function mask( $e164 ) {
		$e164 = (string) $e164;
		if ( strlen( $e164 ) < 8 ) {
			return $e164;
		}
		return substr( $e164, 0, 4 ) . str_repeat( '•', strlen( $e164 ) - 6 ) . substr( $e164, -2 );
	}
}
