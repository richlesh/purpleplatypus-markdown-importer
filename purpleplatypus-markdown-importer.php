<?php
/**
 * Plugin Name:       PurplePlatypus Markdown Importer
 * Description:       Import PurplePlatypus-flavored Markdown files into posts. The Markdown is stored as written, converted to HTML on save, and served from the stored HTML.
 * Version:           1.0.8
 * Requires at least: 7.2
 * Requires PHP:      8.3
 * Author:            Glowing Cat Software
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       purpleplatypus-markdown-importer
 * Domain Path:       /languages
 *
 * @package PPMD
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

define( 'PPMD_VERSION', '1.0.8' );
define( 'PPMD_FILE', __FILE__ );
define( 'PPMD_DIR', plugin_dir_path( __FILE__ ) );
define( 'PPMD_URL', plugin_dir_url( __FILE__ ) );

if ( version_compare( PHP_VERSION, '8.3', '<' ) || version_compare( $GLOBALS['wp_version'], '7.2', '<' ) ) {
	add_action(
		'admin_notices',
		static function (): void {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'PurplePlatypus Markdown Importer requires WordPress 7.2 and PHP 8.3 or newer.', 'purpleplatypus-markdown-importer' ) . '</p></div>';
		}
	);
	return;
}

require_once PPMD_DIR . 'vendor-prefixed/autoload.php';

spl_autoload_register(
	static function ( string $class_name ): void {
		if ( ! str_starts_with( $class_name, 'PPMD\\' ) || str_starts_with( $class_name, 'PPMD\\Vendor\\' ) ) {
			return;
		}
		$file = PPMD_DIR . 'src/' . str_replace( '\\', '/', substr( $class_name, 5 ) ) . '.php';
		if ( is_file( $file ) ) {
			require_once $file;
		}
	}
);

PPMD\Plugin::boot();
