<?php
/**
 * Message templates: placeholders and SMS segment counting.
 *
 * @package Simline
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders `{placeholder}` templates. Pure functions, no WordPress state.
 */
class Simline_Template {

	/**
	 * Longest text the API accepts.
	 */
	const MAX_LENGTH = 1600;

	/**
	 * GSM 03.38 basic character set (one septet each).
	 */
	const GSM_BASIC = "@£\$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà";

	/**
	 * GSM 03.38 extension table (two septets each).
	 */
	const GSM_EXTENDED = '^{}\\[~]|€';

	/**
	 * Replaces each known `{name}` with its value. Unknown placeholders are left as typed so a
	 * typo shows up in the preview; a known placeholder with no value (e.g. no tracking URL)
	 * becomes empty and the spaces around it are tidied.
	 *
	 * @param string $template Template text.
	 * @param array  $vars     Placeholder name => value.
	 * @return string
	 */
	public static function render( $template, array $vars ) {
		$text = preg_replace_callback(
			'/\{([a-z_]+)\}/',
			static function ( $found ) use ( $vars ) {
				return array_key_exists( $found[1], $vars ) ? self::clean_value( $vars[ $found[1] ] ) : $found[0];
			},
			(string) $template
		);
		return self::tidy( (string) $text );
	}

	/**
	 * Whitespace and length clean-up applied to every outgoing text.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function tidy( $text ) {
		$text  = str_replace( array( "\r\n", "\r", "\t" ), array( "\n", "\n", ' ' ), (string) $text );
		$text  = preg_replace( '/[^\P{Cc}\n]+/u', '', $text );
		$lines = array();
		foreach ( explode( "\n", (string) $text ) as $line ) {
			$lines[] = trim( (string) preg_replace( '/ {2,}/', ' ', $line ) );
		}
		$text = preg_replace( "/\n{3,}/", "\n\n", implode( "\n", $lines ) );
		$text = trim( (string) $text );
		if ( self::length( $text ) > self::MAX_LENGTH ) {
			$text = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, self::MAX_LENGTH, 'UTF-8' ) : substr( $text, 0, self::MAX_LENGTH );
		}
		return $text;
	}

	/**
	 * Placeholder values are single-line plain text.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private static function clean_value( $value ) {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		// No-break spaces (e.g. in prices: "49,90 €") would force the whole text into UCS-2.
		$value = preg_replace( '/[\s\x{00A0}\x{2007}\x{202F}]+/u', ' ', (string) $value );
		return trim( (string) $value );
	}

	/**
	 * Characters (code points).
	 *
	 * @param string $text Text.
	 * @return int
	 */
	public static function length( $text ) {
		return function_exists( 'mb_strlen' ) ? mb_strlen( (string) $text, 'UTF-8' ) : strlen( (string) $text );
	}

	/**
	 * How a carrier will split the text: GSM-7 (160 per SMS, 153 when split) or UCS-2 for
	 * anything else, e.g. emoji or Arabic (70, 67 when split; emoji count twice).
	 *
	 * @param string $text Text.
	 * @return array{encoding:string,units:int,segments:int}
	 */
	public static function segments( $text ) {
		$text  = (string) $text;
		$chars = preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY );
		$chars = is_array( $chars ) ? $chars : array();
		$gsm   = true;
		$units = 0;
		foreach ( $chars as $char ) {
			if ( false !== strpos( self::GSM_EXTENDED, $char ) ) {
				$units += 2;
			} elseif ( false !== strpos( self::GSM_BASIC, $char ) ) {
				++$units;
			} else {
				$gsm = false;
				break;
			}
		}
		if ( ! $gsm ) {
			$units = 0;
			foreach ( $chars as $char ) {
				$units += strlen( $char ) >= 4 ? 2 : 1; // Outside the BMP: a UTF-16 surrogate pair.
			}
			$single = 70;
			$multi  = 67;
		} else {
			$single = 160;
			$multi  = 153;
		}
		if ( 0 === $units ) {
			$segments = 0;
		} elseif ( $units <= $single ) {
			$segments = 1;
		} else {
			$segments = (int) ceil( $units / $multi );
		}
		return array(
			'encoding' => $gsm ? 'GSM-7' : 'UCS-2',
			'units'    => $units,
			'segments' => $segments,
		);
	}
}
