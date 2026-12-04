<?php
/**
 * Unit test bootstrap: Brain Monkey stubs WordPress functions; the plugin's classes are loaded
 * without WordPress.
 *
 * @package Simline
 */

require_once dirname( __DIR__ ) . '/vendor/autoload.php';

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
	define( 'HOUR_IN_SECONDS', 3600 );
	define( 'DAY_IN_SECONDS', 86400 );
}
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}
define( 'SIMLINE_VERSION', 'test' );

require_once __DIR__ . '/stubs.php';

$simline_dir = dirname( __DIR__ ) . '/simline/includes/';
foreach ( array( 'api-error', 'api-client', 'settings', 'template', 'phone', 'consent', 'signature', 'log', 'queue', 'webhook', 'woocommerce', 'forms', 'plugin' ) as $simline_file ) {
	require_once $simline_dir . 'class-simline-' . $simline_file . '.php';
}
require_once __DIR__ . '/TestCase.php';
