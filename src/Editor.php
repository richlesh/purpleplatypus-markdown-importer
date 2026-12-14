<?php
/**
 * Loads the block editor script: the Markdown sidebar, the import and edit dialogs, and the
 * block that shows the generated page.
 *
 * @package PPMD
 */

declare(strict_types=1);

namespace PPMD;

final class Editor {

	public static function hooks(): void {
		add_action( 'enqueue_block_editor_assets', array( self::class, 'enqueue' ) );
	}

	public static function enqueue(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->post_type, Meta::post_types(), true ) || 'post' !== $screen->base ) {
			return;
		}
		$file = PPMD_DIR . 'build/index.asset.php';
		if ( ! is_readable( $file ) ) {
			return;
		}
		$asset = require $file;

		wp_enqueue_script( 'ppmd-editor', PPMD_URL . 'build/index.js', $asset['dependencies'], $asset['version'], true );
		wp_enqueue_style( 'ppmd-editor', PPMD_URL . 'build/index.css', array( 'wp-components' ), $asset['version'] );
		wp_set_script_translations( 'ppmd-editor', 'purpleplatypus-markdown-importer', PPMD_DIR . 'languages' );
		wp_add_inline_script(
			'ppmd-editor',
			'window.ppmdEditor = ' . wp_json_encode(
				array(
					'assetsUrl' => PPMD_URL . 'assets/',
					'restNs'    => Rest::NS,
					'maxBytes'  => Meta::max_source_bytes(),
					'canImport' => current_user_can( 'upload_files' ),
					'lightbox'  => Frontend::lightbox_text(),
				)
			) . ';',
			'before'
		);
	}
}
