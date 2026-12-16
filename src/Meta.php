<?php
/**
 * Post meta used by the plugin.
 *
 * _ppmd_source    The Markdown exactly as imported or edited. Editable through the REST API.
 * _ppmd_hash      sha256 of the source at the last render.
 * _ppmd_version   Markdown\Renderer::VERSION used for the stored HTML.
 * _ppmd_features  array{math:bool,mermaid:bool,code:bool}: which front-end libraries the HTML needs.
 * _ppmd_front     Front matter found in the source (array).
 * _ppmd_file      Name of the imported file.
 * _ppmd_imported  Unix time of the last import.
 * _ppmd_drop_title  Whether a leading # heading that repeats the post title is left out (default true).
 * _ppmd_images    array<string,array{id:int,width?:int,height?:int,sha256:string}> keyed by the
 *                 normalised image path as written in the Markdown.
 * _ppmd_path      Path of the Markdown file within the import (docs/setup.md). Links between
 *                 Markdown files are resolved against it.
 * _ppmd_links     array<string,int> The user's choice of target post for a link that could not be
 *                 resolved, keyed by the link path as written (see Support\LinkRefs::key()).
 * _ppmd_link_state  array of the links found at the last render: ref, resolved, id, url.
 * _ppmd_links_to  One row per post this post links to (the post IDs).
 * _ppmd_links_broken  1 when the last render had a link that could not be resolved.
 * _ppmd_links_wanted  One row per path that such a link points to, so the post is generated
 *                 again when a post with that path appears.
 *
 * @package PPMD
 */

declare(strict_types=1);

namespace PPMD;

final class Meta {

	public const SOURCE     = '_ppmd_source';
	public const HASH       = '_ppmd_hash';
	public const VERSION    = '_ppmd_version';
	public const FEATURES   = '_ppmd_features';
	public const FRONT      = '_ppmd_front';
	public const FILE       = '_ppmd_file';
	public const IMPORTED   = '_ppmd_imported';
	public const IMAGES     = '_ppmd_images';
	public const DROP_TITLE = '_ppmd_drop_title';
	public const PATH       = '_ppmd_path';
	public const LINKS      = '_ppmd_links';
	public const LINK_STATE = '_ppmd_link_state';
	public const LINKS_TO   = '_ppmd_links_to';
	public const BROKEN     = '_ppmd_links_broken';
	public const WANTED     = '_ppmd_links_wanted';

	/** On attachments: sha256 of the stored file, so identical files are only stored once. */
	public const ATTACHMENT_SHA = '_ppmd_sha256';

	/** On attachments: IDs of the posts whose Markdown uses the image (one meta row per post). */
	public const ATTACHMENT_USERS = '_ppmd_used_by';

	/** Largest Markdown source accepted, in bytes. Filter: ppmd_max_source_bytes. */
	public static function max_source_bytes(): int {
		return max( 1024, (int) apply_filters( 'ppmd_max_source_bytes', 5 * MB_IN_BYTES ) );
	}

	/** @return list<string> */
	public static function post_types(): array {
		$types = apply_filters( 'ppmd_post_types', array( 'post', 'page' ) );
		return array_values( array_filter( (array) $types, 'post_type_exists' ) );
	}

	public static function register(): void {
		$auth = static function ( $allowed, $meta_key, $post_id ): bool {
			return current_user_can( 'edit_post', (int) $post_id ) && current_user_can( 'upload_files' );
		};
		foreach ( self::post_types() as $type ) {
			register_post_meta(
				$type,
				self::FILE,
				array(
					'type'              => 'string',
					'single'            => true,
					'show_in_rest'      => true,
					'default'           => '',
					'auth_callback'     => $auth,
					'sanitize_callback' => 'sanitize_text_field',
				)
			);
			register_post_meta(
				$type,
				self::PATH,
				array(
					'type'              => 'string',
					'single'            => true,
					'show_in_rest'      => true,
					'default'           => '',
					'auth_callback'     => $auth,
					'sanitize_callback' => array( self::class, 'sanitize_path' ),
				)
			);
			register_post_meta(
				$type,
				self::LINKS,
				array(
					'type'              => 'object',
					'single'            => true,
					'show_in_rest'      => array(
						'schema' => array(
							'type'                 => 'object',
							'additionalProperties' => array( 'type' => 'integer' ),
						),
					),
					'default'           => array(),
					'auth_callback'     => $auth,
					'sanitize_callback' => array( self::class, 'sanitize_links' ),
				)
			);
			register_post_meta(
				$type,
				self::DROP_TITLE,
				array(
					'type'          => 'boolean',
					'single'        => true,
					'show_in_rest'  => true,
					'default'       => true,
					'auth_callback' => $auth,
				)
			);
			register_post_meta(
				$type,
				self::IMPORTED,
				array(
					'type'              => 'integer',
					'single'            => true,
					'show_in_rest'      => true,
					'default'           => 0,
					'auth_callback'     => $auth,
					'sanitize_callback' => 'absint',
				)
			);
			register_post_meta(
				$type,
				self::SOURCE,
				array(
					'type'              => 'string',
					'single'            => true,
					'show_in_rest'      => true,
					'revisions_enabled' => true,
					'default'           => '',
					'auth_callback'     => static function ( $allowed, $meta_key, $post_id ): bool {
						return current_user_can( 'edit_post', (int) $post_id ) && current_user_can( 'upload_files' );
					},
					// Stored as is. Do not filter, trim or normalise.
					'sanitize_callback' => static fn( $value ) => is_string( $value ) ? $value : '',
				)
			);
		}
	}

	/** A path inside an import: forward slashes, no leading ./ or /. */
	public static function sanitize_path( mixed $value ): string {
		$path = str_replace( '\\', '/', is_string( $value ) ? $value : '' );
		$path = (string) preg_replace( '#^(\./)+#', '', $path );
		return (string) preg_replace( '/[\x00-\x1F\x7F]/', '', wp_strip_all_tags( ltrim( $path, '/' ) ) );
	}

	/** @return array<string,int> */
	public static function sanitize_links( mixed $value ): array {
		$out = array();
		foreach ( is_array( $value ) ? $value : array() as $key => $id ) {
			if ( is_string( $key ) && '' !== $key && (int) $id > 0 ) {
				$out[ $key ] = (int) $id;
			}
		}
		return $out;
	}

	public static function is_managed( int $post_id ): bool {
		return '' !== (string) get_post_meta( $post_id, self::SOURCE, true );
	}
}
