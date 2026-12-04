<?php
/**
 * Base test case.
 *
 * @package Simline
 */

namespace Simline\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Yoast\PHPUnitPolyfills\TestCases\TestCase as PolyfillTestCase;

abstract class TestCase extends PolyfillTestCase {

	/** @var array Options store for get_option / update_option. */
	protected $options = array();

	protected function set_up() {
		parent::set_up();
		Monkey\setUp();
		Functions\stubTranslationFunctions();
		Functions\stubEscapeFunctions();
		$options = &$this->options;
		Functions\when( 'get_option' )->alias(
			static function ( $name, $default = false ) use ( &$options ) {
				return array_key_exists( $name, $options ) ? $options[ $name ] : $default;
			}
		);
		Functions\when( 'update_option' )->alias(
			static function ( $name, $value ) use ( &$options ) {
				$options[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'add_option' )->alias(
			static function ( $name, $value ) use ( &$options ) {
				$options[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'wp_salt' )->justReturn( 'unit-test-salt' );
		Functions\when( 'get_bloginfo' )->justReturn( 'Acme Shop' );
		Functions\when( 'wp_specialchars_decode' )->returnArg();
		Functions\when( 'home_url' )->justReturn( 'https://shop.example' );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'current_time' )->justReturn( '2026-12-03 10:00:00' );
		Functions\when( 'is_wp_error' )->alias(
			static function ( $thing ) {
				return $thing instanceof \WP_Error;
			}
		);
		$GLOBALS['wpdb'] = new \Simline_Fake_Wpdb();
	}

	protected function tear_down() {
		Monkey\tearDown();
		parent::tear_down();
	}
}
