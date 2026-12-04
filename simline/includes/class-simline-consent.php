<?php
/**
 * Customer consent to order texts.
 *
 * @package Simline
 */

defined( 'ABSPATH' ) || exit;

/**
 * The opt-in recorded on an order at checkout. Customers are only ever texted automatically
 * when this says yes; a STOP reply is honoured by Simline itself (the API refuses the send
 * with `contact_opted_out`).
 */
class Simline_Consent {

	/**
	 * Order meta: `yes` or `no`.
	 */
	const META = '_simline_sms_consent';

	/**
	 * Order meta: when the choice was made (UTC, ISO 8601).
	 */
	const META_AT = '_simline_sms_consent_at';

	/**
	 * Order meta: the checkbox text the customer saw.
	 */
	const META_TEXT = '_simline_sms_consent_text';

	/**
	 * Additional checkout field id for the block checkout.
	 */
	const BLOCK_FIELD = 'simline/sms-consent';

	/**
	 * Where WooCommerce stores an order-location additional field.
	 */
	const BLOCK_FIELD_META = '_wc_other/simline/sms-consent';

	/**
	 * Records the customer's choice on the order (does not save it).
	 *
	 * @param object $order    WC_Order.
	 * @param bool   $consents Whether the box was ticked.
	 * @param string $label    The text shown next to the box.
	 * @return void
	 */
	public static function record( $order, $consents, $label ) {
		$order->update_meta_data( self::META, $consents ? 'yes' : 'no' );
		$order->update_meta_data( self::META_AT, gmdate( 'c' ) );
		$order->update_meta_data( self::META_TEXT, (string) $label );
	}

	/**
	 * Whether the customer agreed to order texts.
	 *
	 * @param object $order WC_Order.
	 * @return bool
	 */
	public static function has_consent( $order ) {
		$value = $order->get_meta( self::META );
		if ( 'yes' === $value ) {
			return true;
		}
		if ( 'no' === $value ) {
			return false;
		}
		// Block checkout without our hook having run (e.g. order created before an update).
		$block = $order->get_meta( self::BLOCK_FIELD_META );
		return true === $block || '1' === $block || 1 === $block || 'yes' === $block;
	}

	/**
	 * Whether an automatic text may go to this order's customer: they opted in, and the
	 * `simline_may_text_customer` filter (e.g. a CRM-level opt-out) agrees.
	 *
	 * @param object $order WC_Order.
	 * @return bool
	 */
	public static function may_text_customer( $order ) {
		$allowed = self::has_consent( $order );
		/**
		 * Filters whether the customer on this order may be texted automatically.
		 *
		 * The plugin never texts customers who did not tick the opt-in at checkout; this filter can
		 * only be used to add more conditions, returning true without consent is ignored.
		 *
		 * @param bool   $allowed Whether the customer consented.
		 * @param object $order   The order.
		 */
		$filtered = (bool) apply_filters( 'simline_may_text_customer', $allowed, $order );
		return $allowed && $filtered;
	}
}
