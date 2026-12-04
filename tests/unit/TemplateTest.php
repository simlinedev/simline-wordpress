<?php
/**
 * Template rendering and SMS segment counting.
 *
 * @package Simline
 */

namespace Simline\Tests;

use Simline_Template;

class TemplateTest extends TestCase {

	public function test_replaces_known_placeholders() {
		$text = Simline_Template::render(
			'Hi {first_name}, order #{order_number} ({order_total}) is on its way. {shop_name}',
			array(
				'first_name'   => 'Ada',
				'order_number' => '1042',
				'order_total'  => '59,90 €',
				'shop_name'    => 'Acme Shop',
			)
		);
		$this->assertSame( 'Hi Ada, order #1042 (59,90 €) is on its way. Acme Shop', $text );
	}

	public function test_leaves_unknown_placeholders_visible() {
		$this->assertSame( 'Hi {frist_name}', Simline_Template::render( 'Hi {frist_name}', array( 'first_name' => 'Ada' ) ) );
	}

	public function test_empty_value_tidies_spaces() {
		$text = Simline_Template::render( 'Shipped! {tracking_url} {shop_name}', array( 'tracking_url' => '', 'shop_name' => 'Acme' ) );
		$this->assertSame( 'Shipped! Acme', $text );
	}

	public function test_keeps_french_spacing_before_punctuation() {
		$this->assertSame( 'Bonjour Ada !', Simline_Template::render( 'Bonjour {first_name} !', array( 'first_name' => 'Ada' ) ) );
	}

	public function test_values_cannot_inject_lines_or_control_characters() {
		$text = Simline_Template::render( 'Hi {first_name}', array( 'first_name' => "Ada\n\nSTOP\x07" ) );
		$this->assertSame( 'Hi Ada STOP', $text );
	}

	public function test_no_break_spaces_in_values_keep_the_text_gsm() {
		$text = Simline_Template::render( 'Total: {order_total}', array( 'order_total' => "49,90\u{00A0}€" ) );
		$this->assertSame( 'Total: 49,90 €', $text );
		$this->assertSame( 'GSM-7', Simline_Template::segments( $text )['encoding'] );
	}

	public function test_non_scalar_values_render_empty() {
		$this->assertSame( 'Hi', Simline_Template::render( 'Hi {first_name}', array( 'first_name' => array( 'x' ) ) ) );
	}

	public function test_keeps_line_breaks_in_template_and_caps_length() {
		$this->assertSame( "Line 1\n\nLine 2", Simline_Template::render( "Line 1\r\n\r\n\r\n\r\nLine 2  ", array() ) );
		$long = Simline_Template::render( str_repeat( 'a', 2000 ), array() );
		$this->assertSame( 1600, strlen( $long ) );
	}

	public function test_keeps_rtl_marks_and_emoji_joiners() {
		$text = "\u{200F}שלום {first_name} 👩\u{200D}💻";
		$this->assertSame( "\u{200F}שלום Ada 👩\u{200D}💻", Simline_Template::render( $text, array( 'first_name' => 'Ada' ) ) );
	}

	public function test_segments_gsm() {
		$this->assertSame( array( 'encoding' => 'GSM-7', 'units' => 160, 'segments' => 1 ), Simline_Template::segments( str_repeat( 'a', 160 ) ) );
		$this->assertSame( 2, Simline_Template::segments( str_repeat( 'a', 161 ) )['segments'] );
		$this->assertSame( 0, Simline_Template::segments( '' )['segments'] );
	}

	public function test_segments_extended_characters_count_twice() {
		$info = Simline_Template::segments( str_repeat( '€', 80 ) );
		$this->assertSame( 'GSM-7', $info['encoding'] );
		$this->assertSame( 160, $info['units'] );
		$this->assertSame( 1, $info['segments'] );
	}

	public function test_segments_unicode() {
		$info = Simline_Template::segments( 'Your order is on its way 🚚' );
		$this->assertSame( 'UCS-2', $info['encoding'] );
		$this->assertSame( 27, $info['units'] );
		$this->assertSame( 1, $info['segments'] );
		$this->assertSame( 2, Simline_Template::segments( str_repeat( 'é', 60 ) . str_repeat( 'ç', 11 ) )['segments'] );
		$this->assertSame( 'UCS-2', Simline_Template::segments( 'مرحبا' )['encoding'] );
	}
}
