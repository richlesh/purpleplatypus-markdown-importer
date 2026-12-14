<?php
/**
 * Keeps a post's imported images in a folder named after the post's slug, also after the slug
 * changes. Only attachments that belong to the post, were imported from its Markdown and are not
 * also used by another post are moved. A shared image stays where it is, because the other post's
 * stored HTML points at it.
 *
 * @package PPMD
 */

declare(strict_types=1);

namespace PPMD;

final class ImageMover {

	/**
	 * Move the post's images into uploads/<slug>/ when they are somewhere else.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $slug    The post's slug as it is about to be saved. Empty for drafts without one.
	 * @param string $status  The post status as it is about to be saved.
	 */
	public static function sync( int $post_id, string $slug, string $status ): void {
		$folder = sanitize_title( $slug );
		if ( '' === $folder || in_array( $status, array( 'trash', 'auto-draft' ), true ) || str_ends_with( $folder, '__trashed' ) ) {
			return;
		}
		$ids = array();
		foreach ( ImageImporter::map( $post_id ) as $entry ) {
			$id = (int) ( $entry['id'] ?? 0 );
			if ( $id > 0 && 'attachment' === get_post_type( $id ) && (int) wp_get_post_parent_id( $id ) === $post_id && ImageImporter::used_only_by( $id, $post_id ) ) {
				$ids[ $id ] = $id;
			}
		}
		foreach ( $ids as $id ) {
			self::move( $id, $folder );
		}
	}

	/**
	 * Move one attachment's files (the original and any resized copies) into a folder under uploads
	 * and update WordPress's records. Nothing changes if any file cannot be moved.
	 */
	public static function move( int $attachment_id, string $folder ): bool {
		$relative = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		if ( '' === $relative || dirname( $relative ) === $folder ) {
			return '' !== $relative;
		}
		$uploads = wp_get_upload_dir();
		$base    = $uploads['basedir'];
		$from    = $base . '/' . dirname( $relative );
		$to      = $base . '/' . $folder;
		if ( ! is_file( $base . '/' . $relative ) || ! wp_mkdir_p( $to ) ) {
			return false;
		}

		$meta = wp_get_attachment_metadata( $attachment_id );
		$meta = is_array( $meta ) ? $meta : array();

		// File names to move, with the name each will have in the new folder.
		$main  = self::unique_name( $to, basename( $relative ) );
		$names = array( basename( $relative ) => $main );
		foreach ( (array) ( $meta['sizes'] ?? array() ) as $size ) {
			if ( ! empty( $size['file'] ) && ! isset( $names[ $size['file'] ] ) ) {
				$names[ $size['file'] ] = self::unique_name( $to, $size['file'] );
			}
		}
		if ( ! empty( $meta['original_image'] ) && ! isset( $names[ $meta['original_image'] ] ) ) {
			$names[ $meta['original_image'] ] = self::unique_name( $to, $meta['original_image'] );
		}

		$moved = array();
		foreach ( $names as $old => $new ) {
			if ( ! is_file( $from . '/' . $old ) ) {
				continue;
			}
			if ( ! rename( $from . '/' . $old, $to . '/' . $new ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
				foreach ( $moved as $o => $n ) {
					rename( $to . '/' . $n, $from . '/' . $o ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
				}
				return false;
			}
			$moved[ $old ] = $new;
		}

		update_attached_file( $attachment_id, $folder . '/' . $main );
		if ( $meta ) {
			$meta['file'] = $folder . '/' . $main;
			foreach ( $meta['sizes'] ?? array() as $key => $size ) {
				if ( ! empty( $size['file'] ) && isset( $names[ $size['file'] ] ) ) {
					$meta['sizes'][ $key ]['file'] = $names[ $size['file'] ];
				}
			}
			if ( ! empty( $meta['original_image'] ) && isset( $names[ $meta['original_image'] ] ) ) {
				$meta['original_image'] = $names[ $meta['original_image'] ];
			}
			wp_update_attachment_metadata( $attachment_id, $meta );
		}
		clean_post_cache( $attachment_id );

		// Remove the old folder when this was the last file in it. rmdir() refuses otherwise.
		if ( $from !== $base ) {
			@rmdir( $from ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
		return true;
	}

	/**
	 * A file name that does not exist in the folder yet. Not wp_unique_filename(), which also renames
	 * files whose names end in -150x150, as the resized copies do.
	 */
	private static function unique_name( string $dir, string $name ): string {
		if ( ! file_exists( $dir . '/' . $name ) ) {
			return $name;
		}
		$info = pathinfo( $name );
		$ext  = isset( $info['extension'] ) ? '.' . $info['extension'] : '';
		$i    = 1;
		while ( file_exists( $dir . '/' . $info['filename'] . '-' . $i . $ext ) ) {
			++$i;
		}
		return $info['filename'] . '-' . $i . $ext;
	}
}
