<?php
/**
 * Secrets at rest.
 *
 * @package Simline
 */

namespace Simline\Tests;

use Brain\Monkey\Functions;
use Simline_Settings;

class SettingsTest extends TestCase {

	public function test_api_key_is_encrypted_at_rest_and_not_autoloaded() {
		$autoload = null;
		Functions\when( 'add_option' )->alias(
			function ( $name, $value, $deprecated, $auto ) use ( &$autoload ) {
				$this->options[ $name ] = $value;
				$autoload               = $auto;
				return true;
			}
		);
		Simline_Settings::set_api_key( 'sl_live_secretvalue1234' );
		$stored = $this->options[ Simline_Settings::SECRETS_OPTION ]['api_key'];
		$this->assertStringStartsWith( 's1:', $stored );
		$this->assertStringNotContainsString( 'secretvalue', $stored );
		$this->assertFalse( $autoload );
		$this->assertSame( 'sl_live_secretvalue1234', Simline_Settings::api_key() );
		$this->assertSame( 'sl_live_se…1234', Simline_Settings::api_key_hint() );
	}

	public function test_changed_salts_or_tampering_read_as_no_key() {
		$this->options[ Simline_Settings::SECRETS_OPTION ] = array( 'api_key' => Simline_Settings::encrypt( 'sl_live_secretvalue1234' ) );
		Functions\when( 'wp_salt' )->justReturn( 'rotated-salt' );
		$this->assertSame( '', Simline_Settings::api_key() );
		$this->assertNull( Simline_Settings::decrypt( 's1:not-base64!' ) );
		$this->assertNull( Simline_Settings::decrypt( 'plain' ) );
	}

	public function test_status_defaults() {
		$this->assertTrue( Simline_Settings::status_config( 'processing' )['enabled'] );
		$this->assertFalse( Simline_Settings::status_config( 'on-hold' )['enabled'] );
		$this->assertStringContainsString( '{order_number}', Simline_Settings::status_config( 'completed' )['template'] );
		$this->assertSame( '', Simline_Settings::status_config( 'custom-status' )['template'] );
		$this->options['simline_settings'] = array( 'statuses' => array( 'processing' => array( 'enabled' => true, 'template' => 'Custom {first_name}' ) ) );
		$this->assertSame( 'Custom {first_name}', Simline_Settings::status_config( 'processing' )['template'] );
	}
}
