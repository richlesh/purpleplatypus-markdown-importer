<?php
/**
 * The Tools screen for importing many Markdown files at once.
 *
 * @package PPMD
 */

declare(strict_types=1);

namespace PPMD;

final class Admin {

	private const SLUG = 'ppmd-bulk-import';

	public static function hooks(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	public static function menu(): void {
		add_management_page(
			__( 'Markdown Bulk Import', 'purpleplatypus-markdown-importer' ),
			__( 'Markdown Bulk Import', 'purpleplatypus-markdown-importer' ),
			'upload_files',
			self::SLUG,
			array( self::class, 'render' )
		);
	}

	public static function render(): void {
		if ( ! current_user_can( 'upload_files' ) || ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'You are not allowed to import Markdown.', 'purpleplatypus-markdown-importer' ), 403 );
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Markdown Bulk Import', 'purpleplatypus-markdown-importer' ) . '</h1>';
		echo '<div id="ppmd-bulk-root" class="ppmd-bulk"></div></div>';
	}

	public static function enqueue( string $hook ): void {
		if ( 'tools_page_' . self::SLUG !== $hook ) {
			return;
		}
		$file = PPMD_DIR . 'build/bulk.asset.php';
		if ( ! is_readable( $file ) ) {
			return;
		}
		$asset = require $file;

		wp_enqueue_script( 'ppmd-bulk', PPMD_URL . 'build/bulk.js', $asset['dependencies'], $asset['version'], true );
		wp_enqueue_style( 'ppmd-bulk', PPMD_URL . 'build/bulk.css', array( 'wp-components' ), $asset['version'] );
		wp_set_script_translations( 'ppmd-bulk', 'purpleplatypus-markdown-importer', PPMD_DIR . 'languages' );
		wp_add_inline_script(
			'ppmd-bulk',
			'window.ppmdEditor = ' . wp_json_encode(
				array(
					'assetsUrl' => PPMD_URL . 'assets/',
					'restNs'    => Rest::NS,
					'maxBytes'  => Meta::max_source_bytes(),
					'canImport' => current_user_can( 'upload_files' ),
					'postTypes' => self::post_types(),
				)
			) . ';',
			'before'
		);
	}

	/** @return list<array{value:string,label:string}> Types a file can become, posts first. */
	private static function post_types(): array {
		$out = array();
		foreach ( Meta::post_types() as $type ) {
			$obj = get_post_type_object( $type );
			if ( $obj && current_user_can( $obj->cap->create_posts ) ) {
				$out[] = array(
					'value' => $type,
					'label' => $obj->labels->name,
				);
			}
		}
		usort( $out, static fn( array $a, array $b ): int => ( 'post' === $b['value'] ) <=> ( 'post' === $a['value'] ) );
		return $out;
	}
}
