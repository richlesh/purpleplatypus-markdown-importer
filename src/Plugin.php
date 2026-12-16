<?php
/**
 * Plugin bootstrap.
 *
 * @package PPMD
 */

declare(strict_types=1);

namespace PPMD;

final class Plugin {

	public static function boot(): void {
		add_action( 'init', array( Meta::class, 'register' ) );
		Storage::hooks();
		LinkIndex::hooks();
		Frontend::hooks();
		Rest::hooks();
		Editor::hooks();
		if ( is_admin() ) {
			Admin::hooks();
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'ppmd', Cli::class );
		}
	}
}
