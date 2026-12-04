<?php
/**
 * Webhook signature verification.
 *
 * @package Simline
 */

defined( 'ABSPATH' ) || exit;

/**
 * Verifies `Simline-Signature: t=<unix seconds>,v1=<hex HMAC-SHA256(secret, t + "." + body)>`.
 * During a secret rotation the header carries one `v1=` per secret; any match is accepted.
 */
class Simline_Signature {

	/**
	 * Replay window in seconds.
	 */
	const TOLERANCE = 300;

	/**
	 * Whether the header is a valid signature of the raw body for this secret.
	 *
	 * @param string   $secret Webhook secret (`whsec_…`), used as-is as the HMAC key.
	 * @param string   $header `Simline-Signature` header.
	 * @param string   $body   Raw request body, byte for byte.
	 * @param int|null $now    Unix time (null for the current time).
	 * @return bool
	 */
	public static function verify( $secret, $header, $body, $now = null ) {
		$secret = (string) $secret;
		if ( '' === $secret ) {
			return false;
		}
		$now       = null === $now ? time() : (int) $now;
		$timestamp = null;
		$macs      = array();
		foreach ( explode( ',', (string) $header ) as $part ) {
			$eq = strpos( $part, '=' );
			if ( false === $eq ) {
				continue;
			}
			$key   = trim( substr( $part, 0, $eq ) );
			$value = trim( substr( $part, $eq + 1 ) );
			if ( 't' === $key && preg_match( '/^\d+$/', $value ) ) {
				$timestamp = (int) $value;
			} elseif ( 'v1' === $key ) {
				$macs[] = strtolower( $value );
			}
		}
		if ( null === $timestamp || abs( $now - $timestamp ) > self::TOLERANCE ) {
			return false;
		}
		$expected = hash_hmac( 'sha256', $timestamp . '.' . $body, $secret );
		foreach ( $macs as $mac ) {
			if ( hash_equals( $expected, $mac ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Builds a header (used by tests and the local "simulate delivery" tooling).
	 *
	 * @param string $secret    Secret.
	 * @param int    $timestamp Unix time.
	 * @param string $body      Raw body.
	 * @return string
	 */
	public static function sign( $secret, $timestamp, $body ) {
		return 't=' . (int) $timestamp . ',v1=' . hash_hmac( 'sha256', (int) $timestamp . '.' . $body, (string) $secret );
	}
}
