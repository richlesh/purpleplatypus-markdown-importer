<?php
/**
 * Boots a real WordPress site (set PPMD_WP_ROOT) for the integration tests. The tests create and
 * delete their own posts and users but run against that site's database, so use a dev site.
 */
$root = getenv( 'PPMD_WP_ROOT' ) ?: '/Users/rich/Development/wordpress';
if ( ! is_file( $root . '/wp-load.php' ) ) {
	fwrite( STDERR, "WordPress not found at $root. Set PPMD_WP_ROOT.\n" );
	exit( 1 );
}
$_SERVER['HTTP_HOST']      = 'localhost:8765';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI']    = '/';
require_once dirname( __DIR__ ) . '/vendor/autoload.php';
require_once $root . '/wp-load.php';
if ( ! class_exists( 'PPMD\\Plugin' ) ) {
	fwrite( STDERR, "Activate the plugin on the test site first.\n" );
	exit( 1 );
}
require_once ABSPATH . 'wp-admin/includes/user.php';
do_action( 'rest_api_init' );
