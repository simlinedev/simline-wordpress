<?php
/**
 * Webhook signature verification (same scheme as apps/api/src/webhooks/signature.ts).
 *
 * @package Simline
 */

namespace Simline\Tests;

use Simline_Signature;

class SignatureTest extends TestCase {

	const SECRET = 'whsec_test_secret_123';
	const BODY   = '{"id":"evt_1","type":"message.delivered","createdAt":"2026-12-03T10:00:00.000Z","data":{"id":"msg_abc","status":"delivered","finalStatus":true,"attempt":1,"contact":"+33612345678"}}';
	const T      = 1764756000;
	/** HMAC-SHA256 computed independently with Node's crypto. */
	const MAC = '244ced07d7f2e47730cb3c4dbbf75fa9bb797320d5e62413ad06f159447da19a';

	public function test_accepts_a_signature_made_by_the_api_scheme() {
		$this->assertTrue( Simline_Signature::verify( self::SECRET, 't=' . self::T . ',v1=' . self::MAC, self::BODY, self::T + 10 ) );
		$this->assertSame( 't=' . self::T . ',v1=' . self::MAC, Simline_Signature::sign( self::SECRET, self::T, self::BODY ) );
	}

	public function test_rejects_wrong_secret_or_tampered_body() {
		$header = 't=' . self::T . ',v1=' . self::MAC;
		$this->assertFalse( Simline_Signature::verify( 'whsec_other', $header, self::BODY, self::T ) );
		$this->assertFalse( Simline_Signature::verify( self::SECRET, $header, str_replace( 'delivered', 'failed', self::BODY ), self::T ) );
		$this->assertFalse( Simline_Signature::verify( '', $header, self::BODY, self::T ) );
	}

	public function test_rejects_old_or_future_timestamps() {
		$header = 't=' . self::T . ',v1=' . self::MAC;
		$this->assertFalse( Simline_Signature::verify( self::SECRET, $header, self::BODY, self::T + 301 ) );
		$this->assertFalse( Simline_Signature::verify( self::SECRET, $header, self::BODY, self::T - 301 ) );
		$this->assertTrue( Simline_Signature::verify( self::SECRET, $header, self::BODY, self::T + 300 ) );
	}

	public function test_accepts_any_v1_during_secret_rotation() {
		$header = 't=' . self::T . ',v1=' . str_repeat( 'a', 64 ) . ', v1=' . self::MAC;
		$this->assertTrue( Simline_Signature::verify( self::SECRET, $header, self::BODY, self::T ) );
	}

	public function test_rejects_malformed_headers() {
		foreach ( array( '', 'v1=' . self::MAC, 't=abc,v1=' . self::MAC, 't=' . self::T, 'garbage' ) as $header ) {
			$this->assertFalse( Simline_Signature::verify( self::SECRET, $header, self::BODY, self::T ), $header );
		}
	}
}
