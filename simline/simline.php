<?php
/**
 * Plugin Name:       Simline – SMS from your own phone
 * Plugin URI:        https://simline.dev/
 * Description:       Text your customers from your own number through your Android phone: WooCommerce order texts, new-order alerts, form alerts and delivery status in the order notes.
 * Version:           1.0.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            Simline
 * Author URI:        https://simline.dev/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       simline
 * Domain Path:       /languages
 * WC requires at least: 8.2
 * WC tested up to:   11.3
 *
 * @package Simline
 */

defined( 'ABSPATH' ) || exit;

define( 'SIMLINE_VERSION', '1.0.0' );
define( 'SIMLINE_FILE', __FILE__ );
define( 'SIMLINE_DIR', plugin_dir_path( __FILE__ ) );
define( 'SIMLINE_URL', plugin_dir_url( __FILE__ ) );

require_once SIMLINE_DIR . 'includes/class-simline-api-error.php';
require_once SIMLINE_DIR . 'includes/class-simline-api-client.php';
require_once SIMLINE_DIR . 'includes/class-simline-settings.php';
require_once SIMLINE_DIR . 'includes/class-simline-template.php';
require_once SIMLINE_DIR . 'includes/class-simline-phone.php';
require_once SIMLINE_DIR . 'includes/class-simline-consent.php';
require_once SIMLINE_DIR . 'includes/class-simline-signature.php';
require_once SIMLINE_DIR . 'includes/class-simline-log.php';
require_once SIMLINE_DIR . 'includes/class-simline-queue.php';
require_once SIMLINE_DIR . 'includes/class-simline-webhook.php';
require_once SIMLINE_DIR . 'includes/class-simline-woocommerce.php';
require_once SIMLINE_DIR . 'includes/class-simline-forms.php';
require_once SIMLINE_DIR . 'includes/class-simline-plugin.php';

if ( is_admin() ) {
	require_once SIMLINE_DIR . 'admin/class-simline-admin.php';
}

register_activation_hook( __FILE__, array( 'Simline_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Simline_Plugin', 'deactivate' ) );

add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

add_action( 'plugins_loaded', array( 'Simline_Plugin', 'boot' ) );
