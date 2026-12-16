<?php
declare(strict_types=1);

namespace PPMD\Tests\Integration;

use PHPUnit\Framework\TestCase;
use PPMD\Meta;
use PPMD\Storage;

final class UninstallTest extends TestCase {

	private const KEYS = array( '_ppmd_source', '_ppmd_hash', '_ppmd_version', '_ppmd_features', '_ppmd_front', '_ppmd_file', '_ppmd_imported', '_ppmd_images', '_ppmd_drop_title', '_ppmd_sha256', '_ppmd_used_by', '_ppmd_path', '_ppmd_links', '_ppmd_link_state', '_ppmd_links_to', '_ppmd_links_broken', '_ppmd_links_wanted' );

	/** @var list<array<string,mixed>> The plugin's meta rows on the rest of the site, put back after the test. */
	private array $saved = array();

	protected function setUp(): void {
		global $wpdb;
		$in          = implode( ',', array_fill( 0, count( self::KEYS ), '%s' ) );
		$this->saved = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key IN ($in)", self::KEYS ), ARRAY_A ); // phpcs:ignore
	}

	/** Uninstalling deletes the meta of every post, so restore what the rest of the dev site had. */
	protected function tearDown(): void {
		global $wpdb;
		$in = implode( ',', array_fill( 0, count( self::KEYS ), '%s' ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key IN ($in)", self::KEYS ) ); // phpcs:ignore
		foreach ( $this->saved as $row ) {
			$wpdb->insert( $wpdb->postmeta, $row ); // phpcs:ignore
		}
		wp_cache_flush();
	}

	public function test_uninstall_keeps_data_unless_asked_to_delete_it(): void {
		wp_set_current_user( 1 );
		$id = (int) wp_insert_post( array( 'post_title' => 'Uninstall', 'post_status' => 'draft' ) );
		Storage::save_source( $id, '# Keep' );
		update_post_meta( $id, Meta::FILE, 'keep.md' );
		update_post_meta( $id, Meta::DROP_TITLE, false );
		update_post_meta( $id, Meta::IMAGES, array( 'a.png' => array( 'id' => 1, 'sha256' => 'x' ) ) );
		$content = (string) get_post_field( 'post_content', $id, 'raw' );

		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'purpleplatypus-markdown-importer/purpleplatypus-markdown-importer.php' );
		}
		$this->assertFalse( defined( 'PPMD_DELETE_DATA_ON_UNINSTALL' ) );

		include dirname( __DIR__, 2 ) . '/uninstall.php';
		$this->assertSame( '# Keep', get_post_meta( $id, Meta::SOURCE, true ), 'default: nothing is removed' );
		$this->assertNotEmpty( get_post_meta( $id, Meta::IMAGES, true ) );

		define( 'PPMD_DELETE_DATA_ON_UNINSTALL', true );
		include dirname( __DIR__, 2 ) . '/uninstall.php';
		foreach ( array( Meta::SOURCE, Meta::HASH, Meta::VERSION, Meta::FEATURES, Meta::FRONT, Meta::FILE, Meta::IMPORTED, Meta::IMAGES, Meta::DROP_TITLE ) as $key ) {
			$this->assertFalse( metadata_exists( 'post', $id, $key ), "{$key} removed" );
		}
		$this->assertSame( $content, (string) get_post_field( 'post_content', $id, 'raw' ), 'the generated HTML stays in the post' );
		wp_delete_post( $id, true );
	}
}
