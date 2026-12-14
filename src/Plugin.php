<?php
/**
 * Plugin bootstrap.
 *
 * @package PPMD
 */

declare(strict_types=1);

namespace PPMD;

final class Plugin {

	public static function load_textdomain(): void {
		load_plugin_textdomain( 'purpleplatypus-markdown-importer', false, dirname( plugin_basename( PPMD_FILE ) ) . '/languages' );
	}

	public static function boot(): void {
		add_action( 'init', array( self::class, 'load_textdomain' ), 1 );
		add_action( 'init', array( Meta::class, 'register' ) );
		Storage::hooks();
		Frontend::hooks();
		Rest::hooks();
		Editor::hooks();
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'ppmd', Cli::class );
		}
	}
}
