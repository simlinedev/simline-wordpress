<?php
/**
 * Admin screens.
 *
 * @package Simline
 */

defined( 'ABSPATH' ) || exit;

/**
 * Simline menu: Overview, Order texts (WooCommerce), Alerts, Settings. Every form posts to
 * admin-post.php with a nonce and a capability check; the API key needs `manage_options`,
 * the texts and alerts `manage_woocommerce` (shop managers) when WooCommerce is active.
 */
class Simline_Admin {

	const ADMIN_TEAM = '__team';

	/**
	 * Registers hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( SIMLINE_FILE ), array( __CLASS__, 'action_links' ) );
		foreach ( array( 'save_settings', 'remove_key', 'test_connection', 'save_template', 'send_test', 'save_alerts', 'toggle' ) as $action ) {
			add_action( 'admin_post_simline_' . $action, array( __CLASS__, 'handle_' . $action ) );
		}
	}

	/**
	 * Capability for texts and alerts.
	 *
	 * @return string
	 */
	public static function texts_cap() {
		return class_exists( 'WooCommerce' ) ? 'manage_woocommerce' : 'manage_options';
	}

	/**
	 * Menu.
	 *
	 * @return void
	 */
	public static function menu() {
		$cap = self::texts_cap();
		add_menu_page( __( 'Simline', 'simline' ), __( 'Simline', 'simline' ), $cap, 'simline', array( __CLASS__, 'page_overview' ), 'dashicons-smartphone', 56 );
		add_submenu_page( 'simline', __( 'Simline overview', 'simline' ), __( 'Overview', 'simline' ), $cap, 'simline', array( __CLASS__, 'page_overview' ) );
		if ( class_exists( 'WooCommerce' ) ) {
			add_submenu_page( 'simline', __( 'Order texts', 'simline' ), __( 'Order texts', 'simline' ), $cap, 'simline-orders', array( __CLASS__, 'page_orders' ) );
		}
		add_submenu_page( 'simline', __( 'Alerts', 'simline' ), __( 'Alerts', 'simline' ), $cap, 'simline-alerts', array( __CLASS__, 'page_alerts' ) );
		add_submenu_page( 'simline', __( 'Simline settings', 'simline' ), __( 'Settings', 'simline' ), 'manage_options', 'simline-settings', array( __CLASS__, 'page_settings' ) );
	}

	/**
	 * "Settings" link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=simline-settings' ) ) . '">' . esc_html__( 'Settings', 'simline' ) . '</a>' );
		return $links;
	}

	/**
	 * Styles and scripts on the plugin's screens and the order screen.
	 *
	 * @param string $hook Screen hook.
	 * @return void
	 */
	public static function assets( $hook ) {
		$screen   = get_current_screen();
		$is_order = $screen && in_array( $screen->id, array( 'shop_order', 'woocommerce_page_wc-orders' ), true );
		if ( false === strpos( (string) $hook, 'simline' ) && ! $is_order ) {
			return;
		}
		wp_enqueue_style( 'simline-admin', SIMLINE_URL . 'assets/admin.css', array(), SIMLINE_VERSION );
		wp_enqueue_script( 'simline-admin', SIMLINE_URL . 'assets/admin.js', array(), SIMLINE_VERSION, true );
		wp_localize_script(
			'simline-admin',
			'simlineAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'simline_order_text' ),
				'sample'  => class_exists( 'Simline_WooCommerce' ) ? Simline_WooCommerce::sample_vars() : array( 'shop_name' => Simline_Settings::shop_name() ),
				'i18n'    => array(
					/* translators: 1: number of characters, 2: number of SMS. */
					'counter'  => __( '%1$d characters · %2$d SMS', 'simline' ),
					'unicode'  => __( 'Unicode (emoji or non-Latin characters)', 'simline' ),
					'sending'  => __( 'Sending…', 'simline' ),
					'failed'   => __( 'The text could not be sent.', 'simline' ),
					'gsmTip'   => __( 'Tip: without emoji and special characters, a text fits in fewer SMS.', 'simline' ),
					'emptyMsg' => __( 'Write a message first.', 'simline' ),
				),
			)
		);
	}

	// Shared bits.

	/**
	 * Redirects back with a one-time notice.
	 *
	 * @param string $page    Admin page slug (with optional query).
	 * @param string $type    `success`, `error`, `warning` or `info`.
	 * @param string $message Message.
	 * @return void
	 */
	private static function back( $page, $type, $message ) {
		set_transient(
			'simline_notice_' . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
			),
			MINUTE_IN_SECONDS * 5
		);
		wp_safe_redirect( admin_url( 'admin.php?page=' . $page ) );
		exit;
	}

	/**
	 * Prints and clears the pending notice.
	 *
	 * @return void
	 */
	private static function notice() {
		$key    = 'simline_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( ! is_array( $notice ) ) {
			return;
		}
		delete_transient( $key );
		$type = in_array( $notice['type'], array( 'success', 'error', 'warning', 'info' ), true ) ? $notice['type'] : 'info';
		printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $type ), esc_html( $notice['message'] ) );
	}

	/**
	 * Verifies nonce and capability for an admin-post action.
	 *
	 * @param string $action Action.
	 * @param string $cap    Capability.
	 * @return void
	 */
	private static function guard( $action, $cap ) {
		if ( ! current_user_can( $cap ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'simline' ), 403 );
		}
		check_admin_referer( 'simline_' . $action );
	}

	/**
	 * A posted text field.
	 *
	 * @param string $name Field.
	 * @return string
	 */
	private static function posted( $name ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Callers run guard() first.
		return isset( $_POST[ $name ] ) ? sanitize_text_field( wp_unslash( $_POST[ $name ] ) ) : '';
	}

	/**
	 * A posted textarea (message template).
	 *
	 * @param string $name Field.
	 * @return string
	 */
	private static function posted_textarea( $name ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Callers run guard() first.
		$value = isset( $_POST[ $name ] ) ? sanitize_textarea_field( wp_unslash( $_POST[ $name ] ) ) : '';
		return Simline_Template::tidy( $value );
	}

	/**
	 * Page header: icon, title, subtitle, connection pill.
	 *
	 * @param string $title    Title.
	 * @param string $subtitle Subtitle.
	 * @return void
	 */
	private static function header( $title, $subtitle ) {
		?>
		<div class="simline-header">
			<span class="simline-logo dashicons dashicons-smartphone" aria-hidden="true"></span>
			<div class="simline-header-text">
				<h1><?php echo esc_html( $title ); ?></h1>
				<p class="description"><?php echo esc_html( $subtitle ); ?></p>
			</div>
			<?php self::connection_pill(); ?>
		</div>
		<hr class="wp-header-end" />
		<?php
		self::notice();
	}

	/**
	 * "Connected · key" or "Not connected".
	 *
	 * @return void
	 */
	private static function connection_pill() {
		$connected = Simline_Settings::has_api_key();
		$online    = array_filter(
			Simline_Settings::devices(),
			static function ( $device ) {
				return 'online' === $device['status'];
			}
		);
		?>
		<div class="simline-pill <?php echo $connected ? 'is-connected' : 'is-disconnected'; ?>">
			<span class="simline-dot" aria-hidden="true"></span>
			<span>
				<?php
				if ( ! $connected ) {
					esc_html_e( 'Not connected', 'simline' );
				} elseif ( ! empty( $online ) ) {
					$first = reset( $online );
					/* translators: %s: phone name. */
					echo esc_html( sprintf( __( 'Connected · %s online', 'simline' ), $first['name'] ) );
				} else {
					esc_html_e( 'Connected to Simline', 'simline' );
				}
				?>
			</span>
			<?php if ( current_user_can( 'manage_options' ) ) : ?>
				<a class="button button-small" href="<?php echo esc_url( admin_url( 'admin.php?page=simline-settings' ) ); ?>"><?php $connected ? esc_html_e( 'Manage', 'simline' ) : esc_html_e( 'Connect', 'simline' ); ?></a>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * A form's hidden fields.
	 *
	 * @param string $action Action without the `simline_` prefix.
	 * @return void
	 */
	private static function form_fields( $action ) {
		echo '<input type="hidden" name="action" value="' . esc_attr( 'simline_' . $action ) . '" />';
		wp_nonce_field( 'simline_' . $action );
	}

	/**
	 * A toggle switch (a real checkbox, styled).
	 *
	 * @param string $name    Field name.
	 * @param bool   $checked Checked.
	 * @param string $label   Accessible label.
	 * @param bool   $submit  Submit the form on change.
	 * @return void
	 */
	private static function toggle( $name, $checked, $label, $submit = false ) {
		printf(
			'<label class="simline-switch"><input type="checkbox" name="%1$s" value="1" %2$s %3$s /><span class="simline-switch-track" aria-hidden="true"></span><span class="screen-reader-text">%4$s</span></label>',
			esc_attr( $name ),
			checked( $checked, true, false ),
			$submit ? 'data-simline-autosubmit="1"' : '',
			esc_html( $label )
		);
	}

	// Overview.

	/**
	 * Overview page.
	 *
	 * @return void
	 */
	public static function page_overview() {
		$stats     = Simline_Log::stats( 30 );
		$recent    = Simline_Log::recent( 8 );
		$delivered = $stats['total'] > 0 ? round( 100 * $stats['delivered'] / $stats['total'], 1 ) : 0;
		$sources   = $stats['sources'];
		$count     = static function ( $key ) use ( $sources ) {
			return isset( $sources[ $key ] ) ? (int) $sources[ $key ] : 0;
		};
		$has_wc    = class_exists( 'WooCommerce' );
		?>
		<div class="wrap simline-wrap">
			<?php
			/* translators: %s: plugin version. */
			$subtitle = sprintf( __( 'Text your customers from your own phone. v%s', 'simline' ), SIMLINE_VERSION );
			self::header( __( 'Simline SMS', 'simline' ), $subtitle );
			?>
			<?php if ( ! Simline_Settings::has_api_key() ) : ?>
				<div class="simline-card simline-setup">
					<h2><?php esc_html_e( 'Connect your phone in three steps', 'simline' ); ?></h2>
					<ol>
						<li><?php esc_html_e( 'Install the Simline app on the Android phone whose number you want to text from, and pair it at app.simline.dev.', 'simline' ); ?></li>
						<li><?php esc_html_e( 'In the Simline dashboard, open Developers and create an API key with the "send" and "read" scopes.', 'simline' ); ?></li>
						<li><?php esc_html_e( 'Paste the key in Simline settings here.', 'simline' ); ?></li>
					</ol>
					<?php if ( current_user_can( 'manage_options' ) ) : ?>
						<p><a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=simline-settings' ) ); ?>"><?php esc_html_e( 'Add your API key', 'simline' ); ?></a></p>
					<?php endif; ?>
				</div>
			<?php endif; ?>

			<div class="simline-stats">
				<div class="simline-stat is-accent">
					<span class="simline-stat-label"><?php esc_html_e( 'Texts sent from this site, last 30 days', 'simline' ); ?></span>
					<span class="simline-stat-value"><?php echo esc_html( number_format_i18n( $stats['total'] ) ); ?></span>
					<span class="simline-stat-meta">
						<?php
						/* translators: %s: percentage of texts delivered. */
						echo esc_html( sprintf( __( '%s%% delivered', 'simline' ), number_format_i18n( $delivered, 1 ) ) );
						?>
					</span>
				</div>
				<?php if ( $has_wc ) : ?>
					<div class="simline-stat">
						<span class="simline-stat-label"><?php esc_html_e( 'Order updates', 'simline' ); ?></span>
						<span class="simline-stat-value"><?php echo esc_html( number_format_i18n( $count( 'order_status' ) ) ); ?></span>
						<span class="simline-stat-meta"><?php esc_html_e( 'To customers who opted in', 'simline' ); ?></span>
					</div>
					<div class="simline-stat">
						<span class="simline-stat-label"><?php esc_html_e( 'New order alerts', 'simline' ); ?></span>
						<span class="simline-stat-value"><?php echo esc_html( number_format_i18n( $count( 'admin_alert' ) ) ); ?></span>
						<span class="simline-stat-meta"><?php esc_html_e( 'To your team', 'simline' ); ?></span>
					</div>
				<?php endif; ?>
				<div class="simline-stat">
					<span class="simline-stat-label"><?php esc_html_e( 'Form alerts', 'simline' ); ?></span>
					<span class="simline-stat-value"><?php echo esc_html( number_format_i18n( $count( 'form' ) ) ); ?></span>
					<span class="simline-stat-meta"><?php echo esc_html( implode( ' · ', Simline_Forms::detected() ) ); ?></span>
				</div>
			</div>

			<h2><?php esc_html_e( 'Features', 'simline' ); ?></h2>
			<div class="simline-features">
				<?php
				if ( $has_wc ) {
					self::feature_card(
						'orders_enabled',
						'dashicons-cart',
						__( 'WooCommerce order texts', 'simline' ),
						__( 'Text customers who opted in at checkout when their order is paid, shipped or completed.', 'simline' ),
						admin_url( 'admin.php?page=simline-orders' ),
						__( 'Edit templates', 'simline' )
					);
					self::feature_card(
						'admin_alerts_enabled',
						'dashicons-bell',
						__( 'New order alerts', 'simline' ),
						__( 'Get a text on your own phone for every new order.', 'simline' ),
						admin_url( 'admin.php?page=simline-alerts' ),
						__( 'Choose numbers', 'simline' )
					);
				}
				$forms = Simline_Forms::detected();
				self::feature_card(
					'forms_enabled',
					'dashicons-feedback',
					__( 'Form alerts', 'simline' ),
					empty( $forms ) ? __( 'Contact Form 7 or WPForms: get a text when someone submits a form. Neither is active on this site.', 'simline' ) : __( 'Get a text when someone submits a form.', 'simline' ) . ' ' . implode( ', ', $forms ),
					admin_url( 'admin.php?page=simline-alerts' ),
					__( 'Configure', 'simline' )
				);
				?>
			</div>

			<div class="simline-section-head">
				<h2><?php esc_html_e( 'Recent texts from this site', 'simline' ); ?></h2>
				<a href="https://app.simline.dev/" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open in Simline', 'simline' ); ?> <span aria-hidden="true"><?php echo is_rtl() ? '&larr;' : '&rarr;'; ?></span></a>
			</div>
			<table class="widefat striped simline-table">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Trigger', 'simline' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Message', 'simline' ); ?></th>
						<th scope="col"><?php esc_html_e( 'To', 'simline' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Status', 'simline' ); ?></th>
						<th scope="col"><?php esc_html_e( 'When', 'simline' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $recent ) ) : ?>
						<tr><td colspan="5"><?php esc_html_e( 'No texts yet.', 'simline' ); ?></td></tr>
					<?php endif; ?>
					<?php foreach ( $recent as $row ) : ?>
						<tr>
							<td>
								<?php
								echo esc_html( Simline_Plugin::source_label( $row['source'], $row['context'] ) );
								if ( ! empty( $row['order_id'] ) && $has_wc ) {
									$order = wc_get_order( (int) $row['order_id'] );
									if ( $order ) {
										/* translators: %s: order number. */
										echo '<br /><a href="' . esc_url( $order->get_edit_order_url() ) . '">' . esc_html( sprintf( __( 'Order #%s', 'simline' ), $order->get_order_number() ) ) . '</a>';
									}
								}
								?>
							</td>
							<td class="simline-body-cell" dir="auto"><?php echo esc_html( $row['body'] ); ?></td>
							<td><code dir="ltr"><?php echo esc_html( $row['to_number'] ); ?></code></td>
							<td>
								<span class="simline-status simline-status-<?php echo esc_attr( $row['status'] ); ?>"><?php echo esc_html( Simline_Plugin::status_label( $row['status'] ) ); ?></span>
								<?php if ( '' !== $row['error_code'] && 'failed' === $row['status'] ) : ?>
									<br /><small><?php echo esc_html( $row['error_code'] ); ?></small>
								<?php endif; ?>
							</td>
							<td>
								<?php
								/* translators: %s: time difference, e.g. 5 mins. */
								echo esc_html( sprintf( __( '%s ago', 'simline' ), human_time_diff( (int) strtotime( $row['created_at'] . ' UTC' ) ) ) );
								?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * A feature card with an on/off switch.
	 *
	 * @param string $setting Setting toggled.
	 * @param string $icon    Dashicon class.
	 * @param string $title   Title.
	 * @param string $text    Description.
	 * @param string $url     Link.
	 * @param string $link    Link text.
	 * @return void
	 */
	private static function feature_card( $setting, $icon, $title, $text, $url, $link ) {
		?>
		<form class="simline-card simline-feature" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php self::form_fields( 'toggle' ); ?>
			<input type="hidden" name="feature" value="<?php echo esc_attr( $setting ); ?>" />
			<span class="simline-feature-icon dashicons <?php echo esc_attr( $icon ); ?>" aria-hidden="true"></span>
			<div class="simline-feature-text">
				<h3><?php echo esc_html( $title ); ?></h3>
				<p><?php echo esc_html( $text ); ?></p>
				<a href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( $link ); ?> <span aria-hidden="true"><?php echo is_rtl() ? '&larr;' : '&rarr;'; ?></span></a>
			</div>
			<?php self::toggle( 'enabled', (bool) Simline_Settings::get( $setting ), $title, true ); ?>
			<noscript><button type="submit" class="button"><?php esc_html_e( 'Save', 'simline' ); ?></button></noscript>
		</form>
		<?php
	}

	/**
	 * Overview switches.
	 *
	 * @return void
	 */
	public static function handle_toggle() {
		self::guard( 'toggle', self::texts_cap() );
		$feature = self::posted( 'feature' );
		if ( in_array( $feature, array( 'orders_enabled', 'admin_alerts_enabled', 'forms_enabled' ), true ) ) {
			Simline_Settings::update( array( $feature => '1' === self::posted( 'enabled' ) ) );
		}
		self::back( 'simline', 'success', __( 'Saved.', 'simline' ) );
	}

	// Order texts.

	/**
	 * Order texts page.
	 *
	 * @return void
	 */
	public static function page_orders() {
		$statuses = wc_get_order_statuses();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only.
		$current = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : 'processing';
		if ( ! isset( $statuses[ 'wc-' . $current ] ) ) {
			$current = 'processing';
		}
		$config = Simline_Settings::status_config( $current );
		?>
		<div class="wrap simline-wrap">
			<?php self::header( __( 'Order texts', 'simline' ), __( 'WooCommerce · text customers as their orders move, and alert your team.', 'simline' ) ); ?>
			<?php if ( ! Simline_Settings::get( 'orders_enabled' ) ) : ?>
				<div class="notice notice-warning inline"><p><?php esc_html_e( 'Order texts are turned off. Turn them on in the Overview.', 'simline' ); ?></p></div>
			<?php endif; ?>
			<div class="simline-editor-layout">
				<nav class="simline-card simline-list" aria-label="<?php esc_attr_e( 'Order statuses', 'simline' ); ?>">
					<h2 class="simline-list-head"><?php esc_html_e( 'To customer', 'simline' ); ?></h2>
					<ul>
						<?php foreach ( $statuses as $key => $label ) : ?>
							<?php
							$slug = Simline_WooCommerce::slug( $key );
							if ( 'checkout-draft' === $slug ) {
								continue;
							}
							$on = Simline_Settings::status_config( $slug );
							?>
							<li class="<?php echo $slug === $current ? 'is-current' : ''; ?>">
								<a href="<?php echo esc_url( admin_url( 'admin.php?page=simline-orders&status=' . $slug ) ); ?>" <?php echo $slug === $current ? 'aria-current="page"' : ''; ?>>
									<span><?php echo esc_html( $label ); ?></span>
									<span class="simline-onoff <?php echo $on['enabled'] ? 'is-on' : ''; ?>"><?php $on['enabled'] ? esc_html_e( 'On', 'simline' ) : esc_html_e( 'Off', 'simline' ); ?></span>
								</a>
							</li>
						<?php endforeach; ?>
					</ul>
					<h2 class="simline-list-head"><?php esc_html_e( 'To your team', 'simline' ); ?></h2>
					<ul>
						<li>
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=simline-alerts' ) ); ?>">
								<span><?php esc_html_e( 'New order', 'simline' ); ?></span>
								<span class="simline-onoff <?php echo Simline_Settings::get( 'admin_alerts_enabled' ) ? 'is-on' : ''; ?>"><?php Simline_Settings::get( 'admin_alerts_enabled' ) ? esc_html_e( 'On', 'simline' ) : esc_html_e( 'Off', 'simline' ); ?></span>
							</a>
						</li>
					</ul>
				</nav>

				<form class="simline-card simline-editor" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php self::form_fields( 'save_template' ); ?>
					<input type="hidden" name="status" value="<?php echo esc_attr( $current ); ?>" />
					<div class="simline-editor-head">
						<div>
							<h2><?php echo esc_html( $statuses[ 'wc-' . $current ] ); ?></h2>
							<p class="description">
								<?php
								/* translators: %s: order status name. */
								echo esc_html( sprintf( __( 'Sent when an order\'s status changes to %s.', 'simline' ), $statuses[ 'wc-' . $current ] ) );
								?>
							</p>
						</div>
						<?php self::toggle( 'enabled', $config['enabled'], __( 'Send this text', 'simline' ) ); ?>
					</div>
					<?php self::template_field( 'template', $config['template'], array( 'first_name', 'last_name', 'order_number', 'order_total', 'order_status', 'tracking_url', 'shop_name' ) ); ?>
					<div class="simline-fields-row">
						<div>
							<span class="simline-field-label"><?php esc_html_e( 'Send from', 'simline' ); ?></span>
							<p>
								<?php
								$sender = Simline_Settings::sender();
								echo 'auto' === $sender ? esc_html__( 'Any online phone (automatic)', 'simline' ) : '<code dir="ltr">' . esc_html( $sender ) . '</code>';
								if ( current_user_can( 'manage_options' ) ) {
									echo ' · <a href="' . esc_url( admin_url( 'admin.php?page=simline-settings' ) ) . '">' . esc_html__( 'Change', 'simline' ) . '</a>';
								}
								?>
							</p>
						</div>
						<div>
							<span class="simline-field-label"><?php esc_html_e( 'Only if the customer', 'simline' ); ?></span>
							<p><?php esc_html_e( 'Ticked "Text me updates" at checkout. Customers who reply STOP are never texted again.', 'simline' ); ?></p>
						</div>
					</div>
					<p class="simline-actions">
						<button type="submit" name="simline_send_test" value="1" class="button"><?php esc_html_e( 'Send test to me', 'simline' ); ?></button>
						<?php submit_button( __( 'Save changes', 'simline' ), 'primary', 'submit', false ); ?>
					</p>
				</form>

				<?php self::preview(); ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Template textarea with placeholder chips and counter.
	 *
	 * @param string   $name         Field name.
	 * @param string   $value        Template.
	 * @param string[] $placeholders Placeholders offered.
	 * @return void
	 */
	private static function template_field( $name, $value, array $placeholders ) {
		?>
		<label class="simline-field-label" for="simline-template"><?php esc_html_e( 'Message', 'simline' ); ?></label>
		<textarea id="simline-template" class="large-text simline-template" dir="auto" name="<?php echo esc_attr( $name ); ?>" rows="4" maxlength="1600"><?php echo esc_textarea( $value ); ?></textarea>
		<div class="simline-chips-row">
			<div class="simline-chips">
				<?php foreach ( $placeholders as $placeholder ) : ?>
					<button type="button" class="button button-small simline-chip" data-insert="<?php echo esc_attr( '{' . $placeholder . '}' ); ?>"><code><?php echo esc_html( '{' . $placeholder . '}' ); ?></code></button>
				<?php endforeach; ?>
			</div>
			<span class="description simline-counter" aria-live="polite"></span>
		</div>
		<p class="description simline-tip" hidden></p>
		<?php
	}

	/**
	 * Phone preview (filled by admin.js).
	 *
	 * @return void
	 */
	private static function preview() {
		$shop     = Simline_Settings::shop_name();
		$initials = function_exists( 'mb_substr' ) ? mb_strtoupper( mb_substr( $shop, 0, 2, 'UTF-8' ), 'UTF-8' ) : strtoupper( substr( $shop, 0, 2 ) );
		?>
		<aside class="simline-preview" aria-label="<?php esc_attr_e( 'Preview', 'simline' ); ?>">
			<h2 class="simline-list-head"><?php esc_html_e( 'Preview · order #1042', 'simline' ); ?></h2>
			<div class="simline-phone">
				<div class="simline-phone-head">
					<span class="simline-avatar"><?php echo esc_html( $initials ); ?></span>
					<span><?php echo esc_html( $shop ); ?></span>
				</div>
				<div class="simline-phone-body"><p class="simline-bubble" dir="auto"></p></div>
			</div>
		</aside>
		<?php
	}

	/**
	 * Saves one status template (or sends it as a test).
	 *
	 * @return void
	 */
	public static function handle_save_template() {
		self::guard( 'save_template', self::texts_cap() );
		$status   = sanitize_key( self::posted( 'status' ) );
		$template = self::posted_textarea( 'template' );
		$statuses = (array) Simline_Settings::get( 'statuses' );
		$default  = Simline_Settings::default_status_template( $status );

		$statuses[ $status ] = array(
			'enabled'  => '1' === self::posted( 'enabled' ),
			'template' => $template === $default ? '' : $template,
		);
		Simline_Settings::update( array( 'statuses' => $statuses ) );
		$page = 'simline-orders&status=' . $status;

		if ( '1' === self::posted( 'simline_send_test' ) ) {
			$body = Simline_Template::render( $template, Simline_WooCommerce::sample_vars() );
			self::send_test_text( $page, $body );
		}
		self::back( $page, 'success', __( 'Template saved.', 'simline' ) );
	}

	/**
	 * Sends a test text to the test number and redirects with the result.
	 *
	 * @param string $page Page to return to.
	 * @param string $body Text.
	 * @return void
	 */
	private static function send_test_text( $page, $body ) {
		$code = class_exists( 'Simline_WooCommerce' ) ? Simline_WooCommerce::calling_code() : '';
		$to   = Simline_Phone::to_e164( (string) Simline_Settings::get( 'test_phone' ), $code );
		if ( null === $to ) {
			$admins = Simline_Plugin::admin_numbers();
			$to     = empty( $admins ) ? null : $admins[0];
		}
		if ( null === $to ) {
			self::back( $page, 'error', __( 'Add your own number in Simline settings ("Your number for tests") first.', 'simline' ) );
		}
		if ( '' === $body ) {
			self::back( $page, 'error', __( 'Write a message first.', 'simline' ) );
		}
		$id  = Simline_Queue::enqueue(
			array(
				'source' => 'test',
				'to'     => $to,
				'body'   => $body,
			),
			false
		);
		$row = Simline_Queue::process( $id );
		if ( null === $row || 'failed' === $row['status'] || 'pending' === $row['status'] ) {
			$error = new Simline_Api_Error( 0, null === $row ? 'network' : (string) $row['error_code'], null === $row ? '' : (string) $row['error_message'] );
			self::back( $page, 'error', $error->user_message() );
		}
		/* translators: %s: phone number. */
		self::back( $page, 'success', sprintf( __( 'Test text sent to %s. Check your phone.', 'simline' ), $to ) );
	}

	/**
	 * Test from the settings page.
	 *
	 * @return void
	 */
	public static function handle_send_test() {
		self::guard( 'send_test', 'manage_options' );
		/* translators: %s: shop name. */
		self::send_test_text( 'simline-settings', sprintf( __( 'Test from %s: Simline is connected and texts go out from this phone.', 'simline' ), Simline_Settings::shop_name() ) );
	}

	// Alerts.

	/**
	 * Alerts page: new-order and form alerts to the shop's own numbers.
	 *
	 * @return void
	 */
	public static function page_alerts() {
		$forms = Simline_Forms::detected();
		?>
		<div class="wrap simline-wrap">
			<?php self::header( __( 'Alerts', 'simline' ), __( 'Texts to you and your team: new orders and form submissions.', 'simline' ) ); ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php self::form_fields( 'save_alerts' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="simline-admin-phones"><?php esc_html_e( 'Your numbers', 'simline' ); ?></label></th>
						<td>
							<textarea id="simline-admin-phones" name="admin_phones" rows="2" class="regular-text" dir="ltr" placeholder="+33612345678"><?php echo esc_textarea( (string) Simline_Settings::get( 'admin_phones' ) ); ?></textarea>
							<p class="description"><?php esc_html_e( 'One or more numbers in international format, separated by commas. Alerts go to all of them.', 'simline' ); ?></p>
						</td>
					</tr>
					<?php if ( class_exists( 'WooCommerce' ) ) : ?>
						<tr>
							<th scope="row"><?php esc_html_e( 'New orders', 'simline' ); ?></th>
							<td>
								<label><input type="checkbox" name="admin_alerts_enabled" value="1" <?php checked( (bool) Simline_Settings::get( 'admin_alerts_enabled' ) ); ?> /> <?php esc_html_e( 'Text me when a new order is placed', 'simline' ); ?></label>
								<p>
									<label for="simline-min-total"><?php esc_html_e( 'Only for orders of at least', 'simline' ); ?></label>
									<input type="number" id="simline-min-total" name="admin_min_total" min="0" step="0.01" class="small-text" value="<?php echo esc_attr( (string) (float) Simline_Settings::get( 'admin_min_total' ) ); ?>" />
									<?php echo esc_html( get_woocommerce_currency_symbol() ); ?>
								</p>
								<label class="screen-reader-text" for="simline-admin-template"><?php esc_html_e( 'New order alert text', 'simline' ); ?></label>
								<textarea id="simline-admin-template" name="admin_template" rows="2" class="large-text"><?php echo esc_textarea( Simline_Settings::admin_template() ); ?></textarea>
								<p class="description">
									<?php
									/* translators: %s: list of placeholders. */
									echo esc_html( sprintf( __( 'Placeholders: %s', 'simline' ), '{first_name} {last_name} {order_number} {order_total} {order_status} {shop_name}' ) );
									?>
								</p>
							</td>
						</tr>
					<?php endif; ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Form submissions', 'simline' ); ?></th>
						<td>
							<label><input type="checkbox" name="forms_enabled" value="1" <?php checked( (bool) Simline_Settings::get( 'forms_enabled' ) ); ?> /> <?php esc_html_e( 'Text me when someone submits a form', 'simline' ); ?></label>
							<p class="description">
								<?php
								if ( empty( $forms ) ) {
									esc_html_e( 'Works with Contact Form 7 and WPForms. Neither is active on this site.', 'simline' );
								} else {
									/* translators: %s: form plugins, e.g. Contact Form 7, WPForms. */
									echo esc_html( sprintf( __( 'Active on this site: %s. Every form sends an alert.', 'simline' ), implode( ', ', $forms ) ) );
								}
								?>
							</p>
							<label class="screen-reader-text" for="simline-forms-template"><?php esc_html_e( 'Form alert text', 'simline' ); ?></label>
							<textarea id="simline-forms-template" name="forms_template" rows="2" class="large-text"><?php echo esc_textarea( Simline_Settings::forms_template() ); ?></textarea>
							<p class="description">
								<?php
								/* translators: %s: list of placeholders. */
								echo esc_html( sprintf( __( 'Placeholders: %s', 'simline' ), '{form_name} {fields} {shop_name}' ) );
								?>
							</p>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save changes', 'simline' ) ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Saves the alerts page.
	 *
	 * @return void
	 */
	public static function handle_save_alerts() {
		self::guard( 'save_alerts', self::texts_cap() );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() verified the nonce.
		$phones_raw = isset( $_POST['admin_phones'] ) ? sanitize_textarea_field( wp_unslash( $_POST['admin_phones'] ) ) : '';
		$code       = class_exists( 'Simline_WooCommerce' ) ? Simline_WooCommerce::calling_code() : '';
		$phones     = Simline_Phone::parse_list( $phones_raw, $code );
		$admin_tpl  = self::posted_textarea( 'admin_template' );
		$forms_tpl  = self::posted_textarea( 'forms_template' );
		Simline_Settings::update(
			array(
				'admin_phones'         => implode( ', ', $phones ),
				'admin_alerts_enabled' => '1' === self::posted( 'admin_alerts_enabled' ),
				'admin_min_total'      => max( 0, (float) self::posted( 'admin_min_total' ) ),
				'admin_template'       => $admin_tpl,
				'forms_enabled'        => '1' === self::posted( 'forms_enabled' ),
				'forms_template'       => $forms_tpl,
			)
		);
		if ( '' !== trim( $phones_raw ) && empty( $phones ) ) {
			self::back( 'simline-alerts', 'warning', __( 'Saved, but none of the numbers is valid. Use international format, like +33612345678.', 'simline' ) );
		}
		self::back( 'simline-alerts', 'success', __( 'Alerts saved.', 'simline' ) );
	}

	// Settings.

	/**
	 * Settings page.
	 *
	 * @return void
	 */
	public static function page_settings() {
		$has_key  = Simline_Settings::has_api_key();
		$constant = Simline_Settings::key_from_constant();
		$sender   = Simline_Settings::sender();
		$check    = get_transient( 'simline_check_' . get_current_user_id() );
		$devices  = Simline_Settings::devices();
		?>
		<div class="wrap simline-wrap">
			<?php self::header( __( 'Simline settings', 'simline' ), __( 'Connect this site to your Simline workspace.', 'simline' ) ); ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" autocomplete="off">
				<?php self::form_fields( 'save_settings' ); ?>
				<h2><?php esc_html_e( 'Connection', 'simline' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="simline-api-key"><?php esc_html_e( 'API key', 'simline' ); ?></label></th>
						<td>
							<?php if ( $constant ) : ?>
								<code dir="ltr"><?php echo esc_html( Simline_Settings::api_key_hint() ); ?></code>
								<p class="description"><?php esc_html_e( 'Set by SIMLINE_API_KEY in wp-config.php.', 'simline' ); ?></p>
							<?php else : ?>
								<input type="password" id="simline-api-key" name="api_key" class="regular-text" dir="ltr" value="" placeholder="<?php echo esc_attr( $has_key ? Simline_Settings::api_key_hint() : 'sl_live_…' ); ?>" spellcheck="false" autocomplete="new-password" />
								<p class="description">
									<?php
									if ( $has_key ) {
										esc_html_e( 'A key is saved (encrypted). Paste a new one to replace it.', 'simline' );
									} else {
										esc_html_e( 'Create a key with the "send" and "read" scopes in the Simline dashboard, under Developers.', 'simline' );
									}
									?>
									<a href="https://app.simline.dev/developers" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open the dashboard', 'simline' ); ?></a>
								</p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="simline-sender"><?php esc_html_e( 'Send from', 'simline' ); ?></label></th>
						<td>
							<input type="text" id="simline-sender" name="sender" class="regular-text" dir="ltr" value="<?php echo esc_attr( 'auto' === $sender ? '' : $sender ); ?>" placeholder="<?php esc_attr_e( 'Any online phone (automatic)', 'simline' ); ?>" />
							<p class="description"><?php esc_html_e( 'Leave empty to use any online phone and its default SIM. To always use one SIM, enter its number as saved in the Simline dashboard (Devices), or its SIM id (sim_…). A phone id (dev_…) uses that phone\'s default SIM.', 'simline' ); ?></p>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Texts', 'simline' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="simline-shop-name"><?php esc_html_e( 'Shop name in texts', 'simline' ); ?></label></th>
						<td><input type="text" id="simline-shop-name" name="shop_name" class="regular-text" value="<?php echo esc_attr( (string) Simline_Settings::get( 'shop_name' ) ); ?>" placeholder="<?php echo esc_attr( wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="simline-test-phone"><?php esc_html_e( 'Your number for tests', 'simline' ); ?></label></th>
						<td><input type="tel" id="simline-test-phone" name="test_phone" class="regular-text" dir="ltr" value="<?php echo esc_attr( (string) Simline_Settings::get( 'test_phone' ) ); ?>" placeholder="+33612345678" /></td>
					</tr>
					<?php if ( class_exists( 'WooCommerce' ) ) : ?>
						<tr>
							<th scope="row"><label for="simline-consent-label"><?php esc_html_e( 'Checkout opt-in text', 'simline' ); ?></label></th>
							<td>
								<textarea id="simline-consent-label" name="consent_label" rows="2" class="large-text" placeholder="<?php echo esc_attr( Simline_Settings::consent_label() ); ?>"><?php echo esc_textarea( (string) Simline_Settings::get( 'consent_label' ) ); ?></textarea>
								<p class="description"><?php esc_html_e( 'Shown next to an unticked checkbox at checkout. Only customers who tick it get order texts. Say who will text them and that they can reply STOP: Simline stops texting anyone who does.', 'simline' ); ?></p>
							</td>
						</tr>
					<?php endif; ?>
				</table>
				<?php submit_button( __( 'Save settings', 'simline' ) ); ?>
			</form>

			<?php if ( $has_key ) : ?>
				<h2><?php esc_html_e( 'Connection test', 'simline' ); ?></h2>
				<div class="simline-card simline-check">
					<?php if ( is_array( $check ) ) : ?>
						<ul class="simline-check-list">
							<?php foreach ( $check as $item ) : ?>
								<li class="<?php echo $item['ok'] ? 'is-ok' : 'is-bad'; ?>">
									<span class="dashicons <?php echo $item['ok'] ? 'dashicons-yes-alt' : 'dashicons-warning'; ?>" aria-hidden="true"></span>
									<strong><?php echo esc_html( $item['label'] ); ?></strong>
									<span><?php echo esc_html( $item['detail'] ); ?></span>
								</li>
							<?php endforeach; ?>
						</ul>
					<?php else : ?>
						<p><?php esc_html_e( 'Check the key, delivery updates and which phones have been sending.', 'simline' ); ?></p>
					<?php endif; ?>
					<?php if ( ! empty( $devices ) ) : ?>
						<h3><?php esc_html_e( 'Phones', 'simline' ); ?></h3>
						<ul class="simline-devices">
							<?php foreach ( array_reverse( $devices, true ) as $device_id => $device ) : ?>
								<li>
									<span class="simline-dot <?php echo 'online' === $device['status'] ? 'is-online' : ''; ?>" aria-hidden="true"></span>
									<?php echo esc_html( '' !== $device['name'] ? $device['name'] : $device_id ); ?>
									<code dir="ltr"><?php echo esc_html( $device_id ); ?></code>
									<span class="description"><?php echo 'online' === $device['status'] ? esc_html__( 'online', 'simline' ) : esc_html__( 'offline', 'simline' ); ?></span>
								</li>
							<?php endforeach; ?>
						</ul>
					<?php endif; ?>
					<p class="description"><?php esc_html_e( 'Phones and SIMs are paired and named in the Simline dashboard. The API key cannot list them, so this page shows the phones it has heard from.', 'simline' ); ?></p>
					<div class="simline-actions">
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<?php self::form_fields( 'test_connection' ); ?>
							<?php submit_button( __( 'Test connection', 'simline' ), 'secondary', 'submit', false ); ?>
						</form>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<?php self::form_fields( 'send_test' ); ?>
							<?php submit_button( __( 'Send test to me', 'simline' ), 'secondary', 'submit', false ); ?>
						</form>
						<?php if ( ! $constant ) : ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<?php self::form_fields( 'remove_key' ); ?>
								<?php submit_button( __( 'Disconnect', 'simline' ), 'delete', 'submit', false ); ?>
							</form>
						<?php endif; ?>
					</div>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Saves settings. A new key is checked against the API before it is stored, and the
	 * delivery-status webhook is created with it.
	 *
	 * @return void
	 */
	public static function handle_save_settings() {
		self::guard( 'save_settings', 'manage_options' );
		$code = class_exists( 'Simline_WooCommerce' ) ? Simline_WooCommerce::calling_code() : '';
		$test = self::posted( 'test_phone' );
		Simline_Settings::update(
			array(
				'sender'        => preg_replace( '/[^A-Za-z0-9_+ ()\-.]/', '', self::posted( 'sender' ) ),
				'shop_name'     => self::posted( 'shop_name' ),
				'test_phone'    => '' === $test ? '' : (string) Simline_Phone::to_e164( $test, $code ),
				'consent_label' => self::posted_textarea( 'consent_label' ),
			)
		);

		$key = trim( self::posted( 'api_key' ) );
		if ( '' === $key || Simline_Settings::key_from_constant() ) {
			self::back( 'simline-settings', 'success', __( 'Settings saved.', 'simline' ) );
		}
		if ( ! preg_match( '/^sl_live_[A-Za-z0-9_-]{8,}$/', $key ) ) {
			self::back( 'simline-settings', 'error', __( 'That does not look like a Simline API key. Keys start with sl_live_.', 'simline' ) );
		}
		try {
			( new Simline_Api_Client( $key, Simline_Settings::api_base() ) )->list_messages( 1 );
		} catch ( Simline_Api_Error $error ) {
			self::back( 'simline-settings', 'error', $error->user_message() );
		}

		Simline_Webhook::unregister_remote();
		Simline_Settings::set_api_key( $key );
		$webhook = Simline_Webhook::register_remote();
		self::store_check( self::run_checks() );
		if ( true !== $webhook ) {
			self::back( 'simline-settings', 'warning', __( 'Key saved. Delivery updates by webhook could not be set up, so this site will check each text\'s status instead.', 'simline' ) . ' ' . $webhook->getMessage() );
		}
		self::back( 'simline-settings', 'success', __( 'Key saved and delivery updates turned on.', 'simline' ) );
	}

	/**
	 * Removes the key and this site's webhook.
	 *
	 * @return void
	 */
	public static function handle_remove_key() {
		self::guard( 'remove_key', 'manage_options' );
		Simline_Webhook::unregister_remote();
		Simline_Settings::set_api_key( '' );
		delete_transient( 'simline_check_' . get_current_user_id() );
		self::back( 'simline-settings', 'success', __( 'Disconnected. The API key was deleted from this site.', 'simline' ) );
	}

	/**
	 * Runs the connection test.
	 *
	 * @return void
	 */
	public static function handle_test_connection() {
		self::guard( 'test_connection', 'manage_options' );
		self::store_check( self::run_checks() );
		self::back( 'simline-settings', 'info', __( 'Connection tested.', 'simline' ) );
	}

	/**
	 * Keeps the last connection test for this user.
	 *
	 * @param array $check Results.
	 * @return void
	 */
	private static function store_check( array $check ) {
		set_transient( 'simline_check_' . get_current_user_id(), $check, HOUR_IN_SECONDS );
	}

	/**
	 * Checks the key, the webhook and the phones that sent recently.
	 *
	 * @return array[] Each `{ok, label, detail}`.
	 */
	public static function run_checks() {
		$client  = Simline_Settings::client();
		$results = array();
		try {
			$page     = $client->list_messages( 20 );
			$messages = isset( $page['messages'] ) && is_array( $page['messages'] ) ? $page['messages'] : array();
		} catch ( Simline_Api_Error $error ) {
			return array(
				array(
					'ok'     => false,
					'label'  => __( 'API key', 'simline' ),
					'detail' => $error->user_message(),
				),
			);
		}
		$results[] = array(
			'ok'     => true,
			'label'  => __( 'API key', 'simline' ),
			/* translators: %s: masked API key. */
			'detail' => sprintf( __( '%s works.', 'simline' ), Simline_Settings::api_key_hint() ),
		);

		$webhook_id = Simline_Settings::get_secret( 'webhook_id' );
		$webhook    = null;
		try {
			foreach ( $client->list_webhooks() as $endpoint ) {
				if ( isset( $endpoint['id'] ) && $endpoint['id'] === $webhook_id ) {
					$webhook = $endpoint;
				}
			}
			if ( null === $webhook ) {
				$created = Simline_Webhook::register_remote();
				if ( true === $created ) {
					$webhook = array( 'enabled' => true );
				} else {
					$results[] = array(
						'ok'     => false,
						'label'  => __( 'Delivery updates', 'simline' ),
						/* translators: %s: reason from the API. */
						'detail' => sprintf( __( 'No webhook (%s). This site will check each text\'s status a few times instead. Webhooks need the site to be reachable over https.', 'simline' ), $created->getMessage() ),
					);
				}
			}
			if ( null !== $webhook ) {
				$enabled   = ! empty( $webhook['enabled'] );
				$results[] = array(
					'ok'     => $enabled,
					'label'  => __( 'Delivery updates', 'simline' ),
					'detail' => $enabled
						? __( 'Webhook active: delivery reports arrive in the order notes.', 'simline' )
						: __( 'The webhook was turned off in Simline (failing deliveries). Turn it back on in the Simline dashboard, under Developers.', 'simline' ),
				);
			}
		} catch ( Simline_Api_Error $error ) {
			$results[] = array(
				'ok'     => false,
				'label'  => __( 'Delivery updates', 'simline' ),
				'detail' => $error->user_message(),
			);
		}

		$senders = array();
		foreach ( $messages as $message ) {
			if ( 'outbound' === ( isset( $message['direction'] ) ? $message['direction'] : '' ) && ! empty( $message['deviceId'] ) ) {
				$label = (string) $message['deviceId'];
				if ( isset( $message['simSlot'] ) && null !== $message['simSlot'] ) {
					/* translators: %d: SIM slot number, starting at 1. */
					$label .= ' · ' . sprintf( __( 'SIM %d', 'simline' ), (int) $message['simSlot'] + 1 );
				}
				$senders[ $label ] = true;
			}
		}
		/* translators: %s: list of phones and SIMs. */
		$went_out  = __( 'Recent texts went out from: %s.', 'simline' );
		$results[] = array(
			'ok'     => ! empty( $senders ),
			'label'  => __( 'Phones', 'simline' ),
			'detail' => empty( $senders )
				? __( 'No text sent with this workspace yet. Use "Send test to me" to check that a phone is online.', 'simline' )
				: sprintf( $went_out, implode( ', ', array_keys( $senders ) ) ),
		);
		return $results;
	}
}
