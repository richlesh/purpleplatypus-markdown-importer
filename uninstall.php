<?php
/**
 * Runs when the plugin is deleted from the Plugins screen.
 *
 * By default nothing is removed: posts keep their generated HTML, and the Markdown sources and
 * image lists stay in post meta, so reinstalling the plugin picks up where it left off. To remove
 * the plugin's post meta on deletion, add this to wp-config.php before deleting the plugin:
 *
 *     define( 'PPMD_DELETE_DATA_ON_UNINSTALL', true );
 *
 * Uploaded images stay in the Media Library either way.
 *
 * @package PPMD
 */

declare(strict_types=1);

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( ! defined( 'PPMD_DELETE_DATA_ON_UNINSTALL' ) || true !== PPMD_DELETE_DATA_ON_UNINSTALL ) {
	return;
}

$ppmd_delete_meta = static function (): void {
	foreach ( array( '_ppmd_source', '_ppmd_hash', '_ppmd_version', '_ppmd_features', '_ppmd_front', '_ppmd_file', '_ppmd_imported', '_ppmd_images', '_ppmd_drop_title', '_ppmd_sha256', '_ppmd_used_by', '_ppmd_path', '_ppmd_links', '_ppmd_link_state', '_ppmd_links_to', '_ppmd_links_broken', '_ppmd_links_wanted' ) as $key ) {
		delete_post_meta_by_key( $key );
	}
};

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids' ) ) as $ppmd_site_id ) {
		switch_to_blog( (int) $ppmd_site_id );
		$ppmd_delete_meta();
		restore_current_blog();
	}
} else {
	$ppmd_delete_meta();
}
