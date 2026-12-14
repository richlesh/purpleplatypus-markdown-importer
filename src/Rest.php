<?php
/**
 * REST routes used by the editor. Saving the Markdown itself goes through the normal post
 * endpoints (see Storage); these cover preview rendering, image upload and status.
 *
 * @package PPMD
 */

declare(strict_types=1);

namespace PPMD;

use PPMD\Support\ImageRefs;

final class Rest {

	public const NS = 'ppmd/v1';

	public static function hooks(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	public static function routes(): void {
		register_rest_route(
			self::NS,
			'/render',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'render' ),
				'permission_callback' => array( self::class, 'can_render' ),
				'args'                => array(
					'markdown'   => array(
						'type'     => 'string',
						'required' => true,
					),
					'post_id'    => array(
						'type'    => 'integer',
						'default' => 0,
					),
					'title'      => array(
						'type'    => 'string',
						'default' => '',
					),
					'drop_title' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/posts/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'info' ),
				'permission_callback' => array( self::class, 'can_edit' ),
			)
		);
		register_rest_route(
			self::NS,
			'/posts/(?P<id>\d+)/images',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'upload_image' ),
				'permission_callback' => array( self::class, 'can_edit' ),
				'args'                => array(
					'path'   => array(
						'type'     => 'string',
						'required' => true,
					),
					'remote' => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'slug'   => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			)
		);
	}

	/** @return true|\WP_Error */
	public static function can_edit( \WP_REST_Request $request ) {
		$id = (int) $request['id'];
		if ( ! in_array( get_post_type( $id ), Meta::post_types(), true ) || ! current_user_can( 'edit_post', $id ) || ! current_user_can( 'upload_files' ) ) {
			return self::forbidden();
		}
		return true;
	}

	/** @return true|\WP_Error */
	public static function can_render( \WP_REST_Request $request ) {
		$id = (int) $request['post_id'];
		if ( $id > 0 ) {
			if ( ! in_array( get_post_type( $id ), Meta::post_types(), true ) || ! current_user_can( 'edit_post', $id ) ) {
				return self::forbidden();
			}
		} elseif ( ! current_user_can( 'edit_posts' ) ) {
			return self::forbidden();
		}
		return current_user_can( 'upload_files' ) ? true : self::forbidden();
	}

	private static function forbidden(): \WP_Error {
		return new \WP_Error( 'rest_forbidden', __( 'You are not allowed to do that.', 'purpleplatypus-markdown-importer' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/** Render Markdown for the preview, exactly as saving would. */
	public static function render( \WP_REST_Request $request ) {
		$markdown = (string) $request['markdown'];
		$post_id  = (int) $request['post_id'];
		$error    = Storage::validate( $markdown );
		if ( $error ) {
			return $error;
		}
		$title    = $request['drop_title'] ? wp_strip_all_tags( (string) $request['title'] ) : '';
		$result   = Storage::render( $markdown, $post_id, html_entity_decode( $title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		$resolver = ImageResolver::for_post( $post_id );

		$images = array();
		foreach ( $result->image_refs as $ref ) {
			$hit      = $resolver( $ref );
			$images[] = array(
				'ref'      => $ref,
				'key'      => ImageRefs::normalize( $ref ),
				'remote'   => ImageRefs::is_remote( $ref ),
				'resolved' => null !== $hit,
				'url'      => $hit['url'] ?? '',
			);
		}
		return array(
			'html'          => $result->html,
			'features'      => $result->features,
			'title'         => $result->title,
			'title_dropped' => $result->title_dropped,
			'front_matter'  => $result->front_matter,
			'suggested'     => FrontMatter::suggest( $result->front_matter, $result->title ),
			'images'        => $images,
		);
	}

	/** Status of a post's Markdown and images. */
	public static function info( \WP_REST_Request $request ): array {
		$id     = (int) $request['id'];
		$images = array();
		foreach ( ImageImporter::map( $id ) as $key => $entry ) {
			$images[] = array(
				'ref'    => $key,
				'id'     => (int) $entry['id'],
				'url'    => (string) wp_get_attachment_url( (int) $entry['id'] ),
				'width'  => (int) ( $entry['width'] ?? 0 ),
				'height' => (int) ( $entry['height'] ?? 0 ),
			);
		}
		$features = get_post_meta( $id, Meta::FEATURES, true );
		return array(
			'managed'    => Meta::is_managed( $id ),
			'drop_title' => Storage::stored_drop( $id ),
			'file'       => (string) get_post_meta( $id, Meta::FILE, true ),
			'imported'   => (int) get_post_meta( $id, Meta::IMPORTED, true ),
			'features'   => is_array( $features ) ? $features : array(),
			'outdated'   => (int) get_post_meta( $id, Meta::VERSION, true ) < Markdown\Renderer::VERSION,
			'images'     => $images,
			'max_bytes'  => Meta::max_source_bytes(),
		);
	}

	/** Import one image for a post, from an uploaded file or a remote URL. */
	public static function upload_image( \WP_REST_Request $request ) {
		$id   = (int) $request['id'];
		$path = (string) $request['path'];
		$slug = (string) $request['slug'];

		if ( $request['remote'] ) {
			$result = ImageImporter::import_remote( $id, $path, $slug );
		} else {
			$files = $request->get_file_params();
			$file  = $files['file'] ?? null;
			if ( ! is_array( $file ) || UPLOAD_ERR_OK !== (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) || ! is_uploaded_file( (string) $file['tmp_name'] ) ) {
				return new \WP_Error( 'ppmd_no_file', __( 'No file was uploaded.', 'purpleplatypus-markdown-importer' ), array( 'status' => 400 ) );
			}
			$result = ImageImporter::import_file( $id, $path, (string) $file['tmp_name'], (string) ( $file['name'] ?? 'image' ), $slug );
		}
		return $result;
	}
}
