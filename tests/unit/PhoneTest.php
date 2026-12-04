<?php
/**
 * Phone number normalisation.
 *
 * @package Simline
 */

namespace Simline\Tests;

use Simline_Phone;

class PhoneTest extends TestCase {

	/**
	 * @dataProvider numbers
	 */
	public function test_to_e164( $raw, $code, $expected ) {
		$this->assertSame( $expected, Simline_Phone::to_e164( $raw, $code ) );
	}

	public function numbers() {
		return array(
			'international'          => array( '+33 6 12 34 56 78', '', '+33612345678' ),
			'00 prefix'              => array( '0033 6 12 34 56 78', '', '+33612345678' ),
			'national with trunk 0'  => array( '06 12 34 56 78', '33', '+33612345678' ),
			'national, plus in code' => array( '(11) 98765-4321', '+55', '+5511987654321' ),
			'code typed without plus' => array( '33612345678', '33', '+33612345678' ),
			'national unknown code'  => array( '0612345678', '', null ),
			'too short'              => array( '+331', '', null ),
			'letters'                => array( 'call me', '33', null ),
			'empty'                  => array( '', '33', null ),
		);
	}

	public function test_parse_list_dedupes_and_drops_invalid() {
		$this->assertSame(
			array( '+33612345678', '+251911234567' ),
			Simline_Phone::parse_list( "+33 6 12 34 56 78, nope;\n+251 91 123 4567, 06 12 34 56 78", '33' )
		);
	}

	public function test_mask() {
		$this->assertSame( '+336••••••78', Simline_Phone::mask( '+33612345678' ) );
	}
}
