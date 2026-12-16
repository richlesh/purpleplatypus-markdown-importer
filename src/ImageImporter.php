<?php
/**
 * Puts the images a post's Markdown refers to into the Media Library, in a folder named after the
 * post slug, and remembers which attachment belongs to which path in the Markdown.
 *
 * The Markdown itself is never rewritten. ImageResolver swaps the URLs when HTML is generated.
 *
 * @package PPMD
 */

declare(strict_types=1);

namespace PPMD;

use PPMD\Support\ImageRefs;
use PPMD\Support\SvgEntities;
use PPMD\Vendor\enshrined\svgSanitize\Sanitizer;

final class ImageImporter {

	/**
	 * Image already in the Media Library for a path, from this or an earlier import.
	 *
	 * @return array<string,array{id:int,sha256:string,width?:int,height?:int}>
	 */
	public static function map( int $post_id ): array {
		$map = get_post_meta( $post_id, Meta::IMAGES, true );
		return is_array( $map ) ? $map : array();
	}

	/** Admin-only WordPress functions (wp_tempnam, media_handle_sideload) are not loaded in REST requests. */
	private static function load_admin(): void {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
	}

	/** Whether an attachment still exists and its file is on disk. */
	private static function usable( int $attachment_id ): bool {
		if ( 'attachment' !== get_post_type( $attachment_id ) ) {
			return false;
		}
		$file = get_attached_file( $attachment_id );
		return is_string( $file ) && is_file( $file );
	}

	/**
	 * An attachment that already holds exactly these bytes, from an earlier import into any post.
	 *
	 * @param string $sha256 Hash of the stored file (of the cleaned file, for SVG).
	 * @param string $mime   Expected MIME type.
	 * @return int Attachment ID, or 0.
	 */
	private static function find_existing( string $sha256, string $mime ): int {
		$ids = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'any',
				'posts_per_page' => 5,
				'fields'         => 'ids',
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'no_found_rows'  => true,
				'meta_key'       => Meta::ATTACHMENT_SHA, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'     => $sha256, // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		foreach ( $ids as $id ) {
			if ( self::usable( (int) $id ) && get_post_mime_type( (int) $id ) === $mime ) {
				return (int) $id;
			}
		}

		// Images imported before the hash was kept on the attachment are known from the posts' lists.
		global $wpdb;
		$rows = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s ORDER BY meta_id ASC LIMIT 50",
				Meta::IMAGES,
				'%' . $wpdb->esc_like( $sha256 ) . '%'
			)
		);
		foreach ( $rows as $row ) {
			$list = maybe_unserialize( $row );
			foreach ( is_array( $list ) ? $list : array() as $entry ) {
				$id = (int) ( $entry['id'] ?? 0 );
				if ( ( $entry['sha256'] ?? '' ) === $sha256 && self::usable( $id ) && get_post_mime_type( $id ) === $mime ) {
					update_post_meta( $id, Meta::ATTACHMENT_SHA, $sha256 );
					return $id;
				}
			}
		}
		return 0;
	}

	/** Record that a post uses an attachment. The post that first imported it counts as a user too. */
	private static function track( int $attachment_id, int $post_id ): void {
		$users = array_map( 'intval', get_post_meta( $attachment_id, Meta::ATTACHMENT_USERS, false ) );
		if ( ! $users ) {
			$parent = (int) wp_get_post_parent_id( $attachment_id );
			if ( $parent > 0 && $parent !== $post_id ) {
				add_post_meta( $attachment_id, Meta::ATTACHMENT_USERS, $parent );
			}
		}
		if ( ! in_array( $post_id, $users, true ) ) {
			add_post_meta( $attachment_id, Meta::ATTACHMENT_USERS, $post_id );
		}
	}

	/**
	 * Whether no post other than this one uses the attachment, so it can move with this post.
	 * Posts that no longer exist do not count.
	 */
	public static function used_only_by( int $attachment_id, int $post_id ): bool {
		foreach ( array_map( 'intval', get_post_meta( $attachment_id, Meta::ATTACHMENT_USERS, false ) ) as $user ) {
			if ( $user !== $post_id && null !== get_post( $user ) ) {
				return false;
			}
		}
		return true;
	}

	/** Max image size in bytes. Filter: ppmd_max_image_bytes. */
	public static function max_bytes(): int {
		return max( 1024, (int) apply_filters( 'ppmd_max_image_bytes', min( 20 * MB_IN_BYTES, wp_max_upload_size() ) ) );
	}

	/**
	 * Import an image that was uploaded with the request.
	 *
	 * @param int    $post_id  Post the Markdown belongs to.
	 * @param string $ref      The path as written in the Markdown.
	 * @param string $tmp_path Uploaded file.
	 * @param string $name     Original file name.
	 * @param string $slug     Folder name. Default: the post's slug.
	 * @return array{ref:string,status:string,id:int,url:string,width:int,height:int,file:string}|\WP_Error
	 */
	public static function import_file( int $post_id, string $ref, string $tmp_path, string $name, string $slug = '' ) {
		self::load_admin();
		$key = ImageRefs::normalize( $ref );
		if ( '' === $key ) {
			return new \WP_Error( 'ppmd_bad_path', __( 'The image path is empty.', 'purpleplatypus-markdown-importer' ), array( 'status' => 400 ) );
		}
		if ( ! is_file( $tmp_path ) || filesize( $tmp_path ) > self::max_bytes() ) {
			return new \WP_Error( 'ppmd_image_too_large', __( 'The image is missing or larger than the limit.', 'purpleplatypus-markdown-importer' ), array( 'status' => 413 ) );
		}

		$prepared = self::prepare( $tmp_path );
		if ( is_wp_error( $prepared ) ) {
			return $prepared;
		}

		$map = self::map( $post_id );

		// Same path and same bytes as last time, or the same bytes under another path: reuse.
		$existing = null;
		if ( isset( $map[ $key ] ) && ( $map[ $key ]['sha256'] ?? '' ) === $prepared['sha256'] ) {
			$existing = $map[ $key ];
		} else {
			foreach ( $map as $entry ) {
				if ( ( $entry['sha256'] ?? '' ) === $prepared['sha256'] ) {
					$existing = $entry;
					break;
				}
			}
		}
		if ( $existing && ! self::usable( (int) $existing['id'] ) ) {
			$existing = null;
		}
		// Another post already has this exact file in the Media Library: use that one.
		if ( ! $existing ) {
			$found = self::find_existing( $prepared['sha256'], $prepared['mime'] );
			if ( $found ) {
				$existing = array(
					'id'     => $found,
					'sha256' => $prepared['sha256'],
				);
				if ( $prepared['width'] > 0 && $prepared['height'] > 0 ) {
					$existing['width']  = $prepared['width'];
					$existing['height'] = $prepared['height'];
				}
			}
		}
		if ( $existing ) {
			wp_delete_file( $prepared['path'] );
			self::track( (int) $existing['id'], $post_id );
			$map[ $key ] = $existing;
			update_post_meta( $post_id, Meta::IMAGES, $map );
			return self::result( $key, 'reused', $existing );
		}

		$id = self::sideload( $post_id, $prepared, $name, self::folder( $post_id, $slug ) );
		if ( is_wp_error( $id ) ) {
			return $id;
		}

		update_post_meta( $id, Meta::ATTACHMENT_SHA, $prepared['sha256'] );
		self::track( $id, $post_id );

		$entry = array(
			'id'     => $id,
			'sha256' => $prepared['sha256'],
		);
		if ( $prepared['width'] > 0 && $prepared['height'] > 0 ) {
			$entry['width']  = $prepared['width'];
			$entry['height'] = $prepared['height'];
		}
		$map[ $key ] = $entry;
		update_post_meta( $post_id, Meta::IMAGES, $map );
		return self::result( $key, 'uploaded', $entry );
	}

	/**
	 * Download an http(s) image and import it.
	 *
	 * @return array{ref:string,status:string,id:int,url:string,width:int,height:int,file:string}|\WP_Error
	 */
	public static function import_remote( int $post_id, string $url, string $slug = '' ) {
		self::load_admin();
		if ( ! ImageRefs::is_remote( $url ) || ! apply_filters( 'ppmd_allow_remote_images', true ) || ! wp_http_validate_url( $url ) ) {
			return new \WP_Error( 'ppmd_remote_blocked', __( 'This image URL cannot be downloaded.', 'purpleplatypus-markdown-importer' ), array( 'status' => 400 ) );
		}
		$tmp = wp_tempnam( 'ppmd' );
		$res = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 30,
				'redirection'         => 3,
				'stream'              => true,
				'filename'            => $tmp,
				'limit_response_size' => self::max_bytes() + 1,
			)
		);
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			wp_delete_file( $tmp );
			return new \WP_Error( 'ppmd_download_failed', __( 'The image could not be downloaded.', 'purpleplatypus-markdown-importer' ), array( 'status' => 502 ) );
		}
		$name   = basename( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		$result = self::import_file( $post_id, $url, $tmp, $name, $slug );
		wp_delete_file( $tmp );
		return $result;
	}

	/**
	 * Check that the file is a PNG, JPEG, GIF, WebP or SVG (by content, not by name) and, for SVG,
	 * sanitise it. GIF and WebP files are stored unchanged, so animations keep working.
	 *
	 * @return array{path:string,ext:string,mime:string,sha256:string,width:int,height:int}|\WP_Error
	 */
	private static function prepare( string $path ) {
		$unsupported = new \WP_Error( 'ppmd_image_type', __( 'Only PNG, JPG, GIF, WebP and SVG images can be imported.', 'purpleplatypus-markdown-importer' ), array( 'status' => 415 ) );

		$info   = wp_getimagesize( $path );
		$raster = array(
			'image/png'  => 'png',
			'image/jpeg' => 'jpg',
			'image/gif'  => 'gif',
			'image/webp' => 'webp',
		);
		if ( is_array( $info ) && isset( $raster[ $info['mime'] ?? '' ] ) ) {
			$mime = $info['mime'];
			return array(
				'path'   => $path,
				'ext'    => $raster[ $mime ],
				'mime'   => $mime,
				'sha256' => hash_file( 'sha256', $path ),
				'width'  => (int) $info[0],
				'height' => (int) $info[1],
			);
		}

		$head = (string) file_get_contents( $path, false, null, 0, 65536 ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( 1 !== preg_match( '/<svg[\s>]/i', $head ) ) {
			return $unsupported;
		}
		$sanitizer = new Sanitizer();
		$sanitizer->removeRemoteReferences( true );
		$sanitizer->removeXMLTag( true );
		// Entities that name the namespaces, as Adobe Illustrator writes them, are expanded first.
		$clean = $sanitizer->sanitize( SvgEntities::expand( (string) file_get_contents( $path ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! is_string( $clean ) || '' === $clean ) {
			return new \WP_Error( 'ppmd_svg_invalid', __( 'The SVG could not be read safely.', 'purpleplatypus-markdown-importer' ), array( 'status' => 415 ) );
		}
		$out = wp_tempnam( 'ppmd-svg' );
		file_put_contents( $out, $clean ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$size = self::svg_size( $clean );
		return array(
			'path'   => $out,
			'ext'    => 'svg',
			'mime'   => 'image/svg+xml',
			'sha256' => hash( 'sha256', $clean ),
			'width'  => $size[0],
			'height' => $size[1],
		);
	}

	/**
	 * Natural size of an SVG in CSS px from width/height or the viewBox. 0,0 when unknown.
	 *
	 * @return array{0:int,1:int}
	 */
	public static function svg_size( string $svg ): array {
		if ( 1 !== preg_match( '/<svg\b[^>]*>/i', $svg, $tag ) ) {
			return array( 0, 0 );
		}
		$attr = static function ( string $name ) use ( $tag ): ?string {
			return 1 === preg_match( '/\s' . $name . '\s*=\s*(["\'])(.*?)\1/i', $tag[0], $m ) ? trim( $m[2] ) : null;
		};
		$px   = static function ( ?string $v ): float {
			if ( null === $v || '' === $v || str_ends_with( $v, '%' ) ) {
				return 0.0;
			}
			$mult = array(
				'px' => 1.0,
				'pt' => 96 / 72,
				'pc' => 16.0,
				'mm' => 96 / 25.4,
				'cm' => 96 / 2.54,
				'in' => 96.0,
			);
			$unit = strtolower( substr( $v, -2 ) );
			$num  = isset( $mult[ $unit ] ) ? substr( $v, 0, -2 ) : $v;
			return is_numeric( trim( $num ) ) ? (float) $num * ( $mult[ $unit ] ?? 1.0 ) : 0.0;
		};
		$w    = $px( $attr( 'width' ) );
		$h    = $px( $attr( 'height' ) );
		$vb   = ( $w <= 0 || $h <= 0 ) ? $attr( 'viewBox' ) : null;
		if ( null !== $vb ) {
			$parts = preg_split( '/[\s,]+/', $vb );
			if ( is_array( $parts ) && 4 === count( $parts ) && (float) $parts[2] > 0 && (float) $parts[3] > 0 ) {
				$vw = (float) $parts[2];
				$vh = (float) $parts[3];
				if ( $w > 0 ) {
					$h = $w * $vh / $vw;
				} elseif ( $h > 0 ) {
					$w = $h * $vw / $vh;
				} else {
					$w = $vw;
					$h = $vh;
				}
			}
		}
		return ( $w > 0 && $h > 0 ) ? array( (int) round( $w ), (int) round( $h ) ) : array( 0, 0 );
	}

	/** Folder under uploads for a post's images: the slug. */
	public static function folder( int $post_id, string $slug = '' ): string {
		$folder = sanitize_title( $slug );
		if ( '' === $folder ) {
			$post = get_post( $post_id );
			if ( $post ) {
				$folder = sanitize_title( $post->post_name );
				if ( '' === $folder && ! ( 'auto-draft' === $post->post_status && 'Auto Draft' === $post->post_title ) ) {
					$folder = sanitize_title( $post->post_title );
				}
			}
		}
		return '' === $folder ? 'post-' . $post_id : $folder;
	}

	/**
	 * @param array{path:string,ext:string,mime:string,sha256:string,width:int,height:int} $prepared Checked file.
	 * @return int|\WP_Error Attachment ID.
	 */
	private static function sideload( int $post_id, array $prepared, string $name, string $folder ) {
		self::load_admin();

		$base     = sanitize_file_name( pathinfo( $name, PATHINFO_FILENAME ) );
		$base     = '' === $base ? 'image' : $base;
		$filename = $base . '.' . $prepared['ext'];

		$dir   = static function ( array $u ) use ( $folder ): array {
			$u['subdir'] = '/' . $folder;
			$u['path']   = $u['basedir'] . $u['subdir'];
			$u['url']    = $u['baseurl'] . $u['subdir'];
			return $u;
		};
		$mimes = static function ( array $m ): array {
			$m['svg'] = 'image/svg+xml';
			return $m;
		};
		$check = static function ( $data, $file, $fname ) use ( $filename, $prepared ) {
			if ( 'svg' === $prepared['ext'] && $fname === $filename ) {
				return array(
					'ext'             => 'svg',
					'type'            => 'image/svg+xml',
					'proper_filename' => false,
				);
			}
			return $data;
		};
		// One file per image. WordPress would otherwise write 150, 300 and 768 pixel copies of every
		// PNG, JPG, GIF and WebP, and a scaled copy of large ones, none of which the generated HTML
		// uses. For an animated GIF the copies would also be single frames.
		$no_sizes = ! apply_filters( 'ppmd_generate_image_sizes', false );
		if ( $no_sizes ) {
			add_filter( 'intermediate_image_sizes_advanced', '__return_empty_array', 99 );
			add_filter( 'big_image_size_threshold', '__return_false', 99 );
		}
		// WordPress remembers folders it has created. Make sure this one still exists.
		wp_mkdir_p( wp_get_upload_dir()['basedir'] . '/' . $folder );
		add_filter( 'upload_dir', $dir, 99 );
		add_filter( 'upload_mimes', $mimes );
		add_filter( 'wp_check_filetype_and_ext', $check, 10, 3 );
		$id = media_handle_sideload(
			array(
				'name'     => $filename,
				'tmp_name' => $prepared['path'],
			),
			$post_id,
			null,
			array( 'post_title' => $base )
		);
		if ( $no_sizes ) {
			remove_filter( 'intermediate_image_sizes_advanced', '__return_empty_array', 99 );
			remove_filter( 'big_image_size_threshold', '__return_false', 99 );
		}
		remove_filter( 'upload_dir', $dir, 99 );
		remove_filter( 'upload_mimes', $mimes );
		remove_filter( 'wp_check_filetype_and_ext', $check, 10 );

		if ( is_wp_error( $id ) ) {
			wp_delete_file( $prepared['path'] );
			return $id;
		}
		return (int) $id;
	}

	/**
	 * @param array{id:int,width?:int,height?:int} $entry Map entry.
	 * @return array{ref:string,status:string,id:int,url:string,width:int,height:int,file:string}
	 */
	private static function result( string $key, string $status, array $entry ): array {
		$id   = (int) $entry['id'];
		$file = (string) get_post_meta( $id, '_wp_attached_file', true );
		return array(
			'ref'    => $key,
			'status' => $status,
			'id'     => $id,
			'url'    => (string) wp_get_attachment_url( $id ),
			'width'  => (int) ( $entry['width'] ?? 0 ),
			'height' => (int) ( $entry['height'] ?? 0 ),
			'file'   => $file,
		);
	}
}
