<?php
/**
 * Settings and secrets.
 *
 * @package Simline
 */

defined( 'ABSPATH' ) || exit;

/**
 * Plugin settings (`simline_settings`) and secrets (`simline_secrets`).
 *
 * Secrets (the API key and the webhook signing secret) are encrypted at rest with libsodium
 * (bundled with WordPress) under a key derived from this site's salts, are never autoloaded
 * and are never printed back: the settings page only shows the key's first and last
 * characters. `SIMLINE_API_KEY` in wp-config.php takes precedence and is never stored.
 */
class Simline_Settings {

	const OPTION         = 'simline_settings';
	const SECRETS_OPTION = 'simline_secrets';
	const DEVICES_OPTION = 'simline_devices';

	/**
	 * Default settings. Templates left empty use the translated defaults.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'sender'               => 'auto',
			'shop_name'            => '',
			'orders_enabled'       => true,
			'statuses'             => array(),
			'consent_label'        => '',
			'admin_alerts_enabled' => false,
			'admin_phones'         => '',
			'admin_min_total'      => 0,
			'admin_template'       => '',
			'forms_enabled'        => false,
			'forms_template'       => '',
			'test_phone'           => '',
		);
	}

	/**
	 * All settings merged over the defaults.
	 *
	 * @return array
	 */
	public static function all() {
		$stored = get_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $stored ) ? $stored : array() );
	}

	/**
	 * One setting.
	 *
	 * @param string $key Name.
	 * @return mixed
	 */
	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * Merges and saves settings.
	 *
	 * @param array $values Name => value.
	 * @return void
	 */
	public static function update( array $values ) {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		update_option( self::OPTION, array_merge( $stored, $values ) );
	}

	/**
	 * Translated default template for an order status slug (without `wc-`), or ''.
	 *
	 * @param string $status Status slug.
	 * @return string
	 */
	public static function default_status_template( $status ) {
		switch ( $status ) {
			case 'pending':
				return __( 'Hi {first_name}, we have your order #{order_number} ({order_total}) and are waiting for payment. {shop_name}', 'simline' );
			case 'processing':
				return __( 'Hi {first_name}, thanks for your order #{order_number} ({order_total})! We are getting it ready. {shop_name}', 'simline' );
			case 'on-hold':
				return __( 'Hi {first_name}, your order #{order_number} is on hold until we confirm payment. {shop_name}', 'simline' );
			case 'completed':
				return __( 'Hi {first_name}, good news: your order #{order_number} is on its way. {tracking_url} {shop_name}', 'simline' );
			case 'cancelled':
				return __( 'Hi {first_name}, your order #{order_number} was cancelled. Reply to this text if you have a question. {shop_name}', 'simline' );
			case 'refunded':
				return __( 'Hi {first_name}, your order #{order_number} was refunded. {shop_name}', 'simline' );
			case 'failed':
				return __( 'Hi {first_name}, the payment for order #{order_number} did not go through. Reply to this text and we will help. {shop_name}', 'simline' );
			default:
				return '';
		}
	}

	/**
	 * Statuses that text the customer out of the box.
	 *
	 * @return string[]
	 */
	public static function default_enabled_statuses() {
		return array( 'processing', 'completed' );
	}

	/**
	 * Configuration for an order status: `enabled` and the effective `template`.
	 *
	 * @param string $status Status slug without `wc-`.
	 * @return array{enabled:bool,template:string}
	 */
	public static function status_config( $status ) {
		$statuses = self::get( 'statuses' );
		$saved    = is_array( $statuses ) && isset( $statuses[ $status ] ) && is_array( $statuses[ $status ] ) ? $statuses[ $status ] : null;
		$enabled  = null === $saved ? in_array( $status, self::default_enabled_statuses(), true ) : ! empty( $saved['enabled'] );
		$template = null !== $saved && isset( $saved['template'] ) ? trim( (string) $saved['template'] ) : '';
		return array(
			'enabled'  => $enabled,
			'template' => '' === $template ? self::default_status_template( $status ) : $template,
		);
	}

	/**
	 * Admin alert template.
	 *
	 * @return string
	 */
	public static function admin_template() {
		$template = trim( (string) self::get( 'admin_template' ) );
		return '' !== $template ? $template : __( 'New order #{order_number} from {first_name} {last_name}: {order_total}.', 'simline' );
	}

	/**
	 * Form alert template.
	 *
	 * @return string
	 */
	public static function forms_template() {
		$template = trim( (string) self::get( 'forms_template' ) );
		return '' !== $template ? $template : __( 'New "{form_name}" submission on {shop_name}: {fields}', 'simline' );
	}

	/**
	 * Checkout opt-in label.
	 *
	 * @return string
	 */
	public static function consent_label() {
		$label = trim( (string) self::get( 'consent_label' ) );
		if ( '' !== $label ) {
			return $label;
		}
		/* translators: %s: shop name. */
		return sprintf( __( 'Text me updates about this order from %s. Reply STOP at any time to opt out.', 'simline' ), self::shop_name() );
	}

	/**
	 * Shop name for `{shop_name}`.
	 *
	 * @return string
	 */
	public static function shop_name() {
		$name = trim( (string) self::get( 'shop_name' ) );
		return '' !== $name ? $name : wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
	}

	/**
	 * Sender for `from`: `auto`, a `dev_…` / `sim_…` id or the SIM's number.
	 *
	 * @return string
	 */
	public static function sender() {
		$sender = trim( (string) self::get( 'sender' ) );
		return '' === $sender ? 'auto' : $sender;
	}

	/**
	 * API base URL. Override with `SIMLINE_API_BASE` (e.g. a local `wrangler dev`).
	 *
	 * @return string
	 */
	public static function api_base() {
		$base = defined( 'SIMLINE_API_BASE' ) ? (string) SIMLINE_API_BASE : Simline_Api_Client::DEFAULT_BASE;
		/**
		 * Filters the Simline API base URL.
		 *
		 * @param string $base Base URL.
		 */
		return (string) apply_filters( 'simline_api_base', $base );
	}

	/**
	 * Client for the configured key.
	 *
	 * @return Simline_Api_Client
	 */
	public static function client() {
		return new Simline_Api_Client( self::api_key(), self::api_base() );
	}

	/**
	 * Whether the API key comes from wp-config.php.
	 *
	 * @return bool
	 */
	public static function key_from_constant() {
		return defined( 'SIMLINE_API_KEY' ) && '' !== (string) SIMLINE_API_KEY;
	}

	/**
	 * The API key, or ''.
	 *
	 * @return string
	 */
	public static function api_key() {
		if ( self::key_from_constant() ) {
			return (string) SIMLINE_API_KEY;
		}
		return self::get_secret( 'api_key' );
	}

	/**
	 * Whether a key is configured.
	 *
	 * @return bool
	 */
	public static function has_api_key() {
		return '' !== self::api_key();
	}

	/**
	 * `sl_live_ab…wxyz`: enough to recognise the key, not enough to use it.
	 *
	 * @return string
	 */
	public static function api_key_hint() {
		$key = self::api_key();
		if ( strlen( $key ) < 16 ) {
			return '' === $key ? '' : '…';
		}
		return substr( $key, 0, 10 ) . '…' . substr( $key, -4 );
	}

	/**
	 * Stores a new API key (and forgets the webhook belonging to the old one).
	 *
	 * @param string $key API key.
	 * @return void
	 */
	public static function set_api_key( $key ) {
		self::set_secret( 'api_key', (string) $key );
	}

	/**
	 * A decrypted secret, or ''.
	 *
	 * @param string $name `api_key`, `webhook_secret` or `webhook_id`.
	 * @return string
	 */
	public static function get_secret( $name ) {
		$secrets = get_option( self::SECRETS_OPTION, array() );
		if ( ! is_array( $secrets ) || empty( $secrets[ $name ] ) ) {
			return '';
		}
		$plain = self::decrypt( (string) $secrets[ $name ] );
		return null === $plain ? '' : $plain;
	}

	/**
	 * Encrypts and stores a secret ('' deletes it).
	 *
	 * @param string $name  Name.
	 * @param string $value Value.
	 * @return void
	 */
	public static function set_secret( $name, $value ) {
		$secrets = get_option( self::SECRETS_OPTION, array() );
		$secrets = is_array( $secrets ) ? $secrets : array();
		if ( '' === (string) $value ) {
			unset( $secrets[ $name ] );
		} else {
			$secrets[ $name ] = self::encrypt( (string) $value );
		}
		if ( false === get_option( self::SECRETS_OPTION, false ) ) {
			add_option( self::SECRETS_OPTION, $secrets, '', false );
		} else {
			update_option( self::SECRETS_OPTION, $secrets, false );
		}
	}

	/**
	 * 32-byte key from the site's salts (wp-config.php), so a database dump alone does not
	 * reveal the API key.
	 *
	 * @return string
	 */
	private static function encryption_key() {
		$material = defined( 'SIMLINE_ENCRYPTION_KEY' ) ? (string) SIMLINE_ENCRYPTION_KEY : wp_salt( 'auth' ) . wp_salt( 'secure_auth' );
		return hash_hmac( 'sha256', 'simline-secrets-v1', $material, true );
	}

	/**
	 * Encrypts with XSalsa20-Poly1305.
	 *
	 * @param string $plain Plain text.
	 * @return string `s1:` + base64(nonce . ciphertext).
	 */
	public static function encrypt( $plain ) {
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		return 's1:' . base64_encode( $nonce . sodium_crypto_secretbox( (string) $plain, $nonce, self::encryption_key() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary ciphertext storage.
	}

	/**
	 * Decrypts; null if the salts changed or the value was tampered with.
	 *
	 * @param string $stored Stored value.
	 * @return string|null
	 */
	public static function decrypt( $stored ) {
		if ( 0 !== strpos( (string) $stored, 's1:' ) ) {
			return null;
		}
		$raw = base64_decode( substr( (string) $stored, 3 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Binary ciphertext storage.
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return null;
		}
		$plain = sodium_crypto_secretbox_open(
			substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			self::encryption_key()
		);
		return false === $plain ? null : $plain;
	}

	/**
	 * Phones seen through `device.online` / `device.offline` webhooks, newest first.
	 *
	 * @return array<string,array{name:string,status:string,presence:string,at:string}>
	 */
	public static function devices() {
		$devices = get_option( self::DEVICES_OPTION, array() );
		return is_array( $devices ) ? $devices : array();
	}
}
