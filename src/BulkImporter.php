<?php
/**
 * Creates or updates one post from one Markdown file, for imports of many files at once.
 *
 * The caller is expected to switch LinkIndex::defer() on while it imports, and to call finish()
 * for each imported post when all files are in: only then do all the posts a link may point at
 * exist, and the images have been uploaded.
 *
 * @package PPMD
 */

declare(strict_types=1);

namespace PPMD;

use PPMD\Support\ImageRefs;

final class BulkImporter {

	public const UPDATE = 'update';
	public const SKIP   = 'skip';

	/**
	 * @param string $path      Path of the file within the import, such as "docs/setup.md".
	 * @param string $markdown  The file's text.
	 * @param string $post_type post or page.
	 * @param string $existing  What to do when a post was already imported from that path: update or skip.
	 * @return array{id:int,status:string,title:string,slug:string,edit_url:string,images:list<array<string,mixed>>,notes:list<string>}|\WP_Error
	 */
	public static function import( string $path, string $markdown, string $post_type, string $existing = self::UPDATE ) {
		$path = Meta::sanitize_path( $path );
		if ( '' === $path ) {
			return new \WP_Error( 'ppmd_no_path', __( 'The file has no path.', 'purpleplatypus-markdown-importer' ), array( 'status' => 400 ) );
		}
		if ( ! in_array( $post_type, Meta::post_types(), true ) ) {
			return new \WP_Error( 'ppmd_post_type', __( 'This type of post cannot be imported.', 'purpleplatypus-markdown-importer' ), array( 'status' => 400 ) );
		}
		$error = Storage::validate( $markdown );
		if ( $error ) {
			return $error;
		}

		$parsed    = Storage::render( $markdown, 0, '', $path );
		$suggested = FrontMatter::suggest( $parsed->front_matter, $parsed->title );
		$file      = basename( $path );
		$notes     = array();

		$id = LinkResolver::find_by_path( $path );
		if ( $id > 0 ) {
			if ( ! current_user_can( 'edit_post', $id ) ) {
				return new \WP_Error( 'ppmd_forbidden', __( 'You are not allowed to edit the post made from this file.', 'purpleplatypus-markdown-importer' ), array( 'status' => rest_authorization_required_code() ) );
			}
			if ( self::SKIP === $existing ) {
				return self::result( $id, 'skipped', array(), $notes );
			}
			update_post_meta( $id, Meta::FILE, wp_slash( $file ) );
			update_post_meta( $id, Meta::IMPORTED, time() );
			$saved = Storage::save_source( $id, $markdown );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
			return self::result( $id, 'updated', $parsed->image_refs, $notes );
		}

		$fields = self::fields( $path, $suggested );
		$title  = $fields['title'];
		$slug   = $fields['slug'];
		$args   = array(
			'post_type'    => $post_type,
			'post_status'  => 'draft',
			'post_title'   => $title,
			'post_name'    => $slug,
			'post_excerpt' => $suggested['excerpt'] ?? '',
			'meta_input'   => array(
				Meta::PATH     => $path,
				Meta::FILE     => $file,
				Meta::IMPORTED => time(),
			),
		);
		if ( isset( $suggested['date'] ) ) {
			$local                 = str_replace( 'T', ' ', $suggested['date'] );
			$args['post_date']     = $local;
			$args['post_date_gmt'] = get_gmt_from_date( $local );
		}
		if ( isset( $suggested['author'] ) ) {
			$author = Author::resolve( $suggested['author'], $post_type );
			if ( $author['id'] > 0 ) {
				$args['post_author'] = $author['id'];
			} else {
				$notes[] = $author['note'];
			}
		}
		$id = wp_insert_post( wp_slash( $args ), true );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$saved = Storage::save_source( (int) $id, $markdown );
		if ( is_wp_error( $saved ) ) {
			wp_delete_post( (int) $id, true );
			return $saved;
		}
		if ( 'post' === $post_type ) {
			self::set_terms( (int) $id, $suggested, $notes );
		}
		return self::result( (int) $id, 'created', $parsed->image_refs, $notes );
	}

	/**
	 * What importing a file would do, for the list the user confirms: the slug and title the post
	 * has or will get, and the post already made from that path, if any.
	 *
	 * @return array{path:string,slug:string,title:string,existing:array{id:int,title:string,type:string,status:string,slug:string}|null}|\WP_Error
	 */
	public static function plan( string $path, string $markdown, string $post_type ) {
		$path = Meta::sanitize_path( $path );
		if ( '' === $path ) {
			return new \WP_Error( 'ppmd_no_path', __( 'The file has no path.', 'purpleplatypus-markdown-importer' ), array( 'status' => 400 ) );
		}
		$error = Storage::validate( $markdown );
		if ( $error ) {
			return $error;
		}
		$id = LinkResolver::find_by_path( $path );
		if ( $id > 0 && current_user_can( 'edit_post', $id ) ) {
			return array(
				'path'     => $path,
				'slug'     => (string) get_post_field( 'post_name', $id ),
				'title'    => self::title( $id ),
				'existing' => array(
					'id'     => $id,
					'title'  => self::title( $id ),
					'type'   => (string) get_post_type( $id ),
					'status' => (string) get_post_status( $id ),
					'slug'   => (string) get_post_field( 'post_name', $id ),
				),
			);
		}
		$parsed = Storage::render( $markdown, 0, '', $path );
		$fields = self::fields( $path, FrontMatter::suggest( $parsed->front_matter, $parsed->title ) );
		$slug   = in_array( $post_type, Meta::post_types(), true )
			? wp_unique_post_slug( $fields['slug'], 0, 'draft', $post_type, 0 )
			: $fields['slug'];
		return array(
			'path'     => $path,
			'slug'     => $slug,
			'title'    => $fields['title'],
			'existing' => null,
		);
	}

	/**
	 * Title and slug for a new post: from the front matter, else from the file name.
	 *
	 * @param string              $path      File path.
	 * @param array<string,mixed> $suggested Fields from FrontMatter::suggest().
	 * @return array{title:string,slug:string}
	 */
	private static function fields( string $path, array $suggested ): array {
		$stem = (string) preg_replace( '/\.(md|markdown|txt)$/i', '', basename( $path ) );
		return array(
			'title' => $suggested['title'] ?? trim( ucwords( str_replace( array( '-', '_' ), ' ', $stem ) ) ),
			'slug'  => $suggested['slug'] ?? sanitize_title( $stem ),
		);
	}

	/**
	 * Generate a post again, once the images are uploaded and every file has been imported.
	 *
	 * @return array{id:int,title:string,edit_url:string,links:list<array<string,mixed>>}|\WP_Error
	 */
	public static function finish( int $id ) {
		if ( ! Meta::is_managed( $id ) || ! current_user_can( 'edit_post', $id ) ) {
			return new \WP_Error( 'ppmd_not_managed', __( 'This post has no imported Markdown.', 'purpleplatypus-markdown-importer' ), array( 'status' => 400 ) );
		}
		$done = Storage::rerender( $id );
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		self::set_featured_image( $id );
		return array(
			'id'       => $id,
			'title'    => self::title( $id ),
			'edit_url' => (string) get_edit_post_link( $id, 'raw' ),
			'links'    => Rest::describe_links( LinkIndex::state( $id ) ),
		);
	}

	/**
	 * Use the image named by the front matter as the featured image, unless the post has one.
	 * The image has been imported by now, like the others of the post.
	 */
	private static function set_featured_image( int $id ): void {
		if ( has_post_thumbnail( $id ) ) {
			return;
		}
		$front = get_post_meta( $id, Meta::FRONT, true );
		$ref   = is_array( $front ) ? Markdown\Renderer::featured_ref( $front ) : '';
		if ( '' === $ref ) {
			return;
		}
		$entry = ImageImporter::map( $id )[ ImageRefs::normalize( $ref ) ] ?? null;
		$image = (int) ( $entry['id'] ?? 0 );
		if ( $image > 0 && wp_attachment_is_image( $image ) ) {
			set_post_thumbnail( $id, $image );
		}
	}

	/**
	 * @param list<string> $image_refs Image paths found in the Markdown.
	 * @param list<string> $notes      Messages for the user.
	 * @return array{id:int,status:string,title:string,slug:string,edit_url:string,images:list<array<string,mixed>>,notes:list<string>}
	 */
	private static function result( int $id, string $status, array $image_refs, array $notes ): array {
		return array(
			'id'       => $id,
			'status'   => $status,
			'title'    => self::title( $id ),
			'slug'     => (string) get_post_field( 'post_name', $id ),
			'edit_url' => (string) get_edit_post_link( $id, 'raw' ),
			'images'   => self::describe_images( $image_refs, $id ),
			'notes'    => $notes,
		);
	}

	/**
	 * Image paths with whether a copy is in the Media Library already, as the render route lists them.
	 *
	 * @param list<string> $refs    Image paths as written.
	 * @param int          $post_id Post ID.
	 * @return list<array{ref:string,key:string,remote:bool,resolved:bool,url:string}>
	 */
	public static function describe_images( array $refs, int $post_id ): array {
		$resolver = ImageResolver::for_post( $post_id );
		$images   = array();
		foreach ( $refs as $ref ) {
			$hit      = $resolver( $ref );
			$images[] = array(
				'ref'      => $ref,
				'key'      => ImageRefs::normalize( $ref ),
				'remote'   => ImageRefs::is_remote( $ref ),
				'resolved' => null !== $hit,
				'url'      => $hit['url'] ?? '',
			);
		}
		return $images;
	}

	private static function title( int $id ): string {
		return html_entity_decode( wp_strip_all_tags( get_the_title( $id ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * Tags are created when missing. Categories must exist, as in the editor's import.
	 *
	 * @param array<string,mixed> $suggested Fields from the front matter.
	 * @param list<string>        $notes     Messages for the user.
	 */
	private static function set_terms( int $id, array $suggested, array &$notes ): void {
		if ( ! empty( $suggested['tags'] ) && current_user_can( 'assign_post_tags' ) ) {
			wp_set_post_terms( $id, $suggested['tags'], 'post_tag' );
		}
		if ( ! empty( $suggested['categories'] ) ) {
			$ids = array();
			foreach ( $suggested['categories'] as $name ) {
				$term = get_term_by( 'name', $name, 'category' );
				if ( ! $term ) {
					$term = get_term_by( 'slug', sanitize_title( $name ), 'category' );
				}
				if ( $term ) {
					$ids[] = (int) $term->term_id;
				} else {
					/* translators: %s: category name */
					$notes[] = sprintf( __( 'Category "%s" does not exist and was not added.', 'purpleplatypus-markdown-importer' ), $name );
				}
			}
			if ( $ids ) {
				wp_set_post_terms( $id, $ids, 'category' );
			}
		}
	}
}
