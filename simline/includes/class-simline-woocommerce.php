<?php
/**
 * WooCommerce: order texts, opt-in, new-order alerts, order screen.
 *
 * @package Simline
 */

defined( 'ABSPATH' ) || exit;

/**
 * Hooks into WooCommerce. Customers are texted on the order statuses the shop turned on, only
 * if they ticked the opt-in at checkout; the shop's own numbers get new-order alerts.
 */
class Simline_WooCommerce {

	/**
	 * Statuses that count as a new order for alerts (first time an order reaches one).
	 */
	const NEW_ORDER_STATUSES = array( 'processing', 'on-hold', 'completed' );

	/**
	 * Order meta set once a no-consent note was added.
	 */
	const META_NO_CONSENT_NOTED = '_simline_no_consent_noted';

	/**
	 * Order meta set once the new-order alert was queued.
	 */
	const META_ALERTED = '_simline_admin_alerted';

	/**
	 * Registers hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_status_changed' ), 20, 4 );

		// Classic checkout.
		add_action( 'woocommerce_review_order_before_submit', array( __CLASS__, 'render_checkout_opt_in' ) );
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'save_classic_opt_in' ), 10, 2 );

		// Block checkout.
		add_action( 'woocommerce_init', array( __CLASS__, 'register_block_field' ) );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'save_block_opt_in' ) );

		// Order screen.
		add_action( 'add_meta_boxes', array( __CLASS__, 'add_meta_box' ), 30 );
		add_action( 'woocommerce_admin_order_data_after_billing_address', array( __CLASS__, 'render_consent_line' ) );
		add_action( 'wp_ajax_simline_send_order_text', array( __CLASS__, 'ajax_send_order_text' ) );

		// Delivery updates → order notes.
		add_action( 'simline_text_status', array( __CLASS__, 'note_status' ) );
		add_action( 'simline_text_not_sent', array( __CLASS__, 'note_not_sent' ), 10, 2 );
	}

	/**
	 * Whether texts to customers are set up (the opt-in is only shown then).
	 *
	 * @return bool
	 */
	public static function customer_texts_active() {
		if ( ! Simline_Settings::get( 'orders_enabled' ) || ! Simline_Settings::has_api_key() ) {
			return false;
		}
		foreach ( array_keys( wc_get_order_statuses() ) as $status ) {
			$config = Simline_Settings::status_config( self::slug( $status ) );
			if ( $config['enabled'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * `wc-processing` → `processing`.
	 *
	 * @param string $status Status.
	 * @return string
	 */
	public static function slug( $status ) {
		return 0 === strpos( (string) $status, 'wc-' ) ? substr( (string) $status, 3 ) : (string) $status;
	}

	/**
	 * Idempotency key for a text about an order: the same order and event never text twice,
	 * even if the status flips back and forth or the job is retried.
	 *
	 * @param string $site     Site URL.
	 * @param int    $order_id Order id.
	 * @param string $event    Event, e.g. `status-processing` or `admin-+33…`.
	 * @return string
	 */
	public static function idempotency_key( $site, $order_id, $event ) {
		return 'wp-' . substr( md5( (string) $site ), 0, 10 ) . '-order-' . (int) $order_id . '-' . $event;
	}

	/**
	 * Default country calling code (store base country).
	 *
	 * @param string $country ISO country, empty for the store's.
	 * @return string
	 */
	public static function calling_code( $country = '' ) {
		if ( ! function_exists( 'WC' ) || ! WC()->countries ) {
			return '';
		}
		$country = '' !== $country ? $country : WC()->countries->get_base_country();
		$code    = WC()->countries->get_country_calling_code( $country );
		return is_array( $code ) ? (string) reset( $code ) : (string) $code;
	}

	/**
	 * The customer's mobile number in E.164, or null.
	 *
	 * @param WC_Order $order Order.
	 * @return string|null
	 */
	public static function customer_phone( $order ) {
		$phone = (string) $order->get_billing_phone();
		if ( '' === $phone && method_exists( $order, 'get_shipping_phone' ) ) {
			$phone = (string) $order->get_shipping_phone();
		}
		return Simline_Phone::to_e164( $phone, self::calling_code( (string) $order->get_billing_country() ) );
	}

	/**
	 * Placeholder values for an order.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	public static function order_vars( $order ) {
		$total = wc_price( $order->get_total(), array( 'currency' => $order->get_currency() ) );
		return array(
			'first_name'   => $order->get_billing_first_name(),
			'last_name'    => $order->get_billing_last_name(),
			'order_number' => $order->get_order_number(),
			'order_total'  => html_entity_decode( wp_strip_all_tags( $total ), ENT_QUOTES, 'UTF-8' ),
			'order_status' => wc_get_order_status_name( $order->get_status() ),
			'shop_name'    => Simline_Settings::shop_name(),
			'tracking_url' => self::tracking_url( $order ),
		);
	}

	/**
	 * Sample values for previews and test texts.
	 *
	 * @return array
	 */
	public static function sample_vars() {
		return array(
			'first_name'   => __( 'Alex', 'simline' ),
			'last_name'    => __( 'Martin', 'simline' ),
			'order_number' => '1042',
			'order_total'  => function_exists( 'wc_price' ) ? html_entity_decode( wp_strip_all_tags( wc_price( 49.9 ) ), ENT_QUOTES, 'UTF-8' ) : '49.90',
			'order_status' => __( 'Processing', 'simline' ),
			'shop_name'    => Simline_Settings::shop_name(),
			'tracking_url' => 'https://example.com/t/1042',
		);
	}

	/**
	 * Tracking link from WooCommerce Shipment Tracking or Advanced Shipment Tracking, if any.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function tracking_url( $order ) {
		$url   = '';
		$items = $order->get_meta( '_wc_shipment_tracking_items' );
		if ( is_array( $items ) && ! empty( $items ) ) {
			$item = end( $items );
			if ( class_exists( 'WC_Shipment_Tracking_Actions' ) && method_exists( 'WC_Shipment_Tracking_Actions', 'get_instance' ) ) {
				$formatted = WC_Shipment_Tracking_Actions::get_instance()->get_formatted_tracking_item( $order->get_id(), $item );
				if ( ! empty( $formatted['formatted_tracking_link'] ) ) {
					$url = (string) $formatted['formatted_tracking_link'];
				}
			}
			if ( '' === $url && ! empty( $item['custom_tracking_link'] ) ) {
				$url = (string) $item['custom_tracking_link'];
			}
		}
		/**
		 * Filters the `{tracking_url}` placeholder for an order.
		 *
		 * @param string   $url   Tracking URL, or ''.
		 * @param WC_Order $order Order.
		 */
		$url = (string) apply_filters( 'simline_tracking_url', $url, $order );
		return '' === $url ? '' : esc_url_raw( $url );
	}

	/**
	 * Order status changed: text the customer (if this status is on and they opted in) and,
	 * for a new order, the shop.
	 *
	 * @param int      $order_id Order id.
	 * @param string   $from     Old status.
	 * @param string   $to       New status.
	 * @param WC_Order $order    Order.
	 * @return void
	 */
	public static function on_status_changed( $order_id, $from, $to, $order = null ) {
		if ( ! Simline_Settings::has_api_key() ) {
			return;
		}
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$to = self::slug( $to );
		self::maybe_alert_shop( $order, $to );
		self::maybe_text_customer( $order, $to );
	}

	/**
	 * Queues the customer text for a status.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $to    New status slug.
	 * @return int Log row id, 0 if nothing was queued.
	 */
	public static function maybe_text_customer( $order, $to ) {
		if ( ! Simline_Settings::get( 'orders_enabled' ) ) {
			return 0;
		}
		$config = Simline_Settings::status_config( $to );
		if ( ! $config['enabled'] || '' === trim( $config['template'] ) ) {
			return 0;
		}
		if ( ! Simline_Consent::may_text_customer( $order ) ) {
			if ( ! $order->get_meta( self::META_NO_CONSENT_NOTED ) ) {
				$order->update_meta_data( self::META_NO_CONSENT_NOTED, 1 );
				$order->add_order_note( __( 'Simline: no order texts for this order, the customer did not opt in at checkout.', 'simline' ) );
				$order->save();
			}
			return 0;
		}
		$phone = self::customer_phone( $order );
		if ( null === $phone ) {
			$order->add_order_note( __( 'Simline: the order text was not sent because the billing phone number is missing or not valid.', 'simline' ) );
			return 0;
		}
		$body = Simline_Template::render( $config['template'], self::order_vars( $order ) );
		if ( '' === $body ) {
			return 0;
		}
		return Simline_Queue::enqueue(
			array(
				'source'          => 'order_status',
				'context'         => $to,
				'order_id'        => $order->get_id(),
				'to'              => $phone,
				'body'            => $body,
				'idempotency_key' => self::idempotency_key( home_url(), $order->get_id(), 'status-' . $to ),
			)
		);
	}

	/**
	 * Queues the new-order alert to the shop's numbers, once per order.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $to    New status slug.
	 * @return void
	 */
	public static function maybe_alert_shop( $order, $to ) {
		if ( ! Simline_Settings::get( 'admin_alerts_enabled' ) || ! in_array( $to, self::NEW_ORDER_STATUSES, true ) ) {
			return;
		}
		if ( $order->get_meta( self::META_ALERTED ) ) {
			return;
		}
		if ( (float) $order->get_total() < (float) Simline_Settings::get( 'admin_min_total' ) ) {
			return;
		}
		$numbers = Simline_Plugin::admin_numbers();
		if ( empty( $numbers ) ) {
			return;
		}
		$order->update_meta_data( self::META_ALERTED, 1 );
		$order->save_meta_data();
		$body = Simline_Template::render( Simline_Settings::admin_template(), self::order_vars( $order ) );
		foreach ( $numbers as $number ) {
			Simline_Queue::enqueue(
				array(
					'source'          => 'admin_alert',
					'context'         => $to,
					'order_id'        => $order->get_id(),
					'to'              => $number,
					'body'            => $body,
					'idempotency_key' => self::idempotency_key( home_url(), $order->get_id(), 'admin-' . $number ),
				)
			);
		}
	}

	/**
	 * Classic checkout: the opt-in checkbox above "Place order".
	 *
	 * @return void
	 */
	public static function render_checkout_opt_in() {
		if ( ! self::customer_texts_active() ) {
			return;
		}
		woocommerce_form_field(
			'simline_sms_consent',
			array(
				'type'     => 'checkbox',
				'class'    => array( 'form-row-wide', 'simline-sms-consent' ),
				'label'    => esc_html( Simline_Settings::consent_label() ),
				'required' => false,
			),
			0
		);
	}

	/**
	 * Classic checkout: stores the choice on the order.
	 *
	 * @param WC_Order $order Order being created.
	 * @param array    $data  Posted checkout data.
	 * @return void
	 */
	public static function save_classic_opt_in( $order, $data = array() ) {
		unset( $data );
		if ( ! self::customer_texts_active() ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verified the checkout nonce before this hook.
		$consents = ! empty( $_POST['simline_sms_consent'] );
		Simline_Consent::record( $order, $consents, Simline_Settings::consent_label() );
	}

	/**
	 * Block checkout: registers the opt-in as an additional checkout field (WooCommerce 8.9+).
	 *
	 * @return void
	 */
	public static function register_block_field() {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) || ! self::customer_texts_active() ) {
			return;
		}
		woocommerce_register_additional_checkout_field(
			array(
				'id'       => Simline_Consent::BLOCK_FIELD,
				'label'    => Simline_Settings::consent_label(),
				'location' => 'order',
				'type'     => 'checkbox',
			)
		);
	}

	/**
	 * Block checkout: copies the field into the plugin's consent record.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	public static function save_block_opt_in( $order ) {
		if ( ! self::customer_texts_active() || ! $order instanceof WC_Order ) {
			return;
		}
		$value = $order->get_meta( Simline_Consent::BLOCK_FIELD_META );
		Simline_Consent::record( $order, true === $value || '1' === $value || 1 === $value, Simline_Settings::consent_label() );
		$order->save_meta_data();
	}

	/**
	 * One line under the billing address: did the customer opt in?
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	public static function render_consent_line( $order ) {
		if ( ! $order instanceof WC_Order || '' === (string) $order->get_meta( Simline_Consent::META ) . (string) $order->get_meta( Simline_Consent::BLOCK_FIELD_META ) ) {
			return;
		}
		$text = Simline_Consent::has_consent( $order ) ? __( 'Opted in to order texts', 'simline' ) : __( 'Did not opt in to order texts', 'simline' );
		echo '<p class="simline-consent-line"><strong>' . esc_html__( 'Texts:', 'simline' ) . '</strong> ' . esc_html( $text ) . '</p>';
	}

	/**
	 * Registers the "Send text" box on the order screen (HPOS and legacy).
	 *
	 * @return void
	 */
	public static function add_meta_box() {
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}
		$screen = function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
		add_meta_box( 'simline-send-text', __( 'Send text', 'simline' ), array( __CLASS__, 'render_meta_box' ), $screen, 'side', 'default' );
	}

	/**
	 * The "Send text" box.
	 *
	 * @param WP_Post|WC_Order $post_or_order Post (legacy) or order (HPOS).
	 * @return void
	 */
	public static function render_meta_box( $post_or_order ) {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID );
		if ( ! $order ) {
			return;
		}
		if ( ! Simline_Settings::has_api_key() ) {
			printf(
				'<p>%s <a href="%s">%s</a></p>',
				esc_html__( 'Connect Simline to text customers from your phone.', 'simline' ),
				esc_url( admin_url( 'admin.php?page=simline-settings' ) ),
				esc_html__( 'Settings', 'simline' )
			);
			return;
		}
		$phone   = self::customer_phone( $order );
		$consent = Simline_Consent::has_consent( $order );
		$texts   = Simline_Log::for_order( $order->get_id() );
		?>
		<div class="simline-order-box" data-order-id="<?php echo esc_attr( (string) $order->get_id() ); ?>">
			<p>
				<label for="simline-order-to"><?php esc_html_e( 'To', 'simline' ); ?></label>
				<input type="tel" id="simline-order-to" class="widefat" value="<?php echo esc_attr( (string) $phone ); ?>" placeholder="+33612345678" dir="ltr" />
			</p>
			<?php if ( ! $consent ) : ?>
				<p class="description"><?php esc_html_e( 'This customer did not opt in to order texts. Only send a text they expect, like a reply about this order.', 'simline' ); ?></p>
			<?php endif; ?>
			<p>
				<label for="simline-order-body"><?php esc_html_e( 'Message', 'simline' ); ?></label>
				<textarea id="simline-order-body" class="widefat" dir="auto" rows="4" maxlength="1600"></textarea>
				<span class="description simline-counter" aria-live="polite"></span>
			</p>
			<p>
				<button type="button" class="button button-primary simline-order-send"><?php esc_html_e( 'Send text', 'simline' ); ?></button>
				<span class="spinner"></span>
			</p>
			<p class="simline-order-result" role="status"></p>
			<?php if ( ! empty( $texts ) ) : ?>
				<ul class="simline-order-texts">
					<?php foreach ( $texts as $text ) : ?>
						<li>
							<span class="simline-status simline-status-<?php echo esc_attr( $text['status'] ); ?>"><?php echo esc_html( Simline_Plugin::status_label( $text['status'] ) ); ?></span>
							<?php echo esc_html( Simline_Plugin::source_label( $text['source'], $text['context'] ) ); ?>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * AJAX: sends the text typed in the order box right away.
	 *
	 * @return void
	 */
	public static function ajax_send_order_text() {
		check_ajax_referer( 'simline_order_text', 'nonce' );
		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		if ( ! current_user_can( 'edit_shop_orders' ) || ! current_user_can( 'edit_shop_order', $order_id ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to text this customer.', 'simline' ) ), 403 );
		}
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			wp_send_json_error( array( 'message' => __( 'Order not found.', 'simline' ) ), 404 );
		}
		$raw_to  = isset( $_POST['to'] ) ? sanitize_text_field( wp_unslash( $_POST['to'] ) ) : '';
		$body    = isset( $_POST['body'] ) ? Simline_Template::tidy( sanitize_textarea_field( wp_unslash( $_POST['body'] ) ) ) : '';
		$request = isset( $_POST['request_id'] ) ? preg_replace( '/[^a-z0-9-]/', '', strtolower( sanitize_text_field( wp_unslash( $_POST['request_id'] ) ) ) ) : '';
		$to      = Simline_Phone::to_e164( $raw_to, self::calling_code( (string) $order->get_billing_country() ) );
		if ( null === $to ) {
			wp_send_json_error( array( 'message' => __( 'Enter the number in international format, like +33612345678.', 'simline' ) ), 400 );
		}
		if ( '' === $body ) {
			wp_send_json_error( array( 'message' => __( 'Write a message first.', 'simline' ) ), 400 );
		}
		$id  = Simline_Queue::enqueue(
			array(
				'source'          => 'manual',
				'context'         => '',
				'order_id'        => $order_id,
				'to'              => $to,
				'body'            => $body,
				'idempotency_key' => '' === $request ? '' : self::idempotency_key( home_url(), $order_id, 'manual-' . substr( $request, 0, 40 ) ),
			),
			false
		);
		$row = $id > 0 ? Simline_Queue::process( $id ) : null;
		if ( null === $row ) {
			wp_send_json_error( array( 'message' => __( 'This text was already sent.', 'simline' ) ), 409 );
		}
		if ( 'pending' === $row['status'] ) {
			wp_send_json_success(
				array(
					'message' => __( 'Simline could not be reached right now. The text will be sent automatically in a few minutes.', 'simline' ),
					'status'  => 'pending',
				)
			);
		}
		if ( 'failed' === $row['status'] ) {
			$error = new Simline_Api_Error( 0, (string) $row['error_code'], (string) $row['error_message'] );
			wp_send_json_error( array( 'message' => $error->user_message() ), 502 );
		}
		$user = wp_get_current_user();
		$order->add_order_note(
			/* translators: 1: phone number, 2: staff member's name, 3: the text. */
			sprintf( __( 'Simline: text sent to %1$s by %2$s: "%3$s"', 'simline' ), $to, $user->display_name, $body )
		);
		wp_send_json_success(
			array(
				/* translators: %s: phone number. */
				'message' => sprintf( __( 'Sent to %s. Delivery will show in the order notes.', 'simline' ), $to ),
				'status'  => $row['status'],
			)
		);
	}

	/**
	 * Adds an order note when a text reaches a final status.
	 *
	 * @param array $row Log row.
	 * @return void
	 */
	public static function note_status( $row ) {
		if ( empty( $row['order_id'] ) || ! (int) $row['final'] ) {
			return;
		}
		$order = wc_get_order( (int) $row['order_id'] );
		if ( ! $order ) {
			return;
		}
		$what = Simline_Plugin::source_label( $row['source'], $row['context'] );
		switch ( $row['status'] ) {
			case 'delivered':
				/* translators: 1: which text, e.g. "Order update (Processing)", 2: phone number. */
				$note = sprintf( __( 'Simline: %1$s text delivered to %2$s.', 'simline' ), $what, $row['to_number'] );
				break;
			case 'sent':
				/* translators: 1: which text, 2: phone number. */
				$note = sprintf( __( 'Simline: %1$s text sent to %2$s (this phone does not report delivery).', 'simline' ), $what, $row['to_number'] );
				break;
			case 'failed':
				/* translators: 1: which text, 2: phone number, 3: error code from the phone. */
				$note = sprintf( __( 'Simline: %1$s text to %2$s failed (%3$s).', 'simline' ), $what, $row['to_number'], '' !== $row['error_code'] ? $row['error_code'] : __( 'unknown error', 'simline' ) );
				break;
			default:
				return;
		}
		$order->add_order_note( $note );
	}

	/**
	 * Adds an order note when Simline refused a text (opted out, no phone, plan limit…).
	 *
	 * @param array             $row   Log row.
	 * @param Simline_Api_Error $error Error.
	 * @return void
	 */
	public static function note_not_sent( $row, $error ) {
		if ( empty( $row['order_id'] ) || 'manual' === $row['source'] ) {
			return;
		}
		$order = wc_get_order( (int) $row['order_id'] );
		if ( ! $order ) {
			return;
		}
		$order->add_order_note(
			/* translators: 1: which text, 2: phone number, 3: reason. */
			sprintf( __( 'Simline: %1$s text to %2$s was not sent. %3$s', 'simline' ), Simline_Plugin::source_label( $row['source'], $row['context'] ), $row['to_number'], $error->user_message() )
		);
	}
}
