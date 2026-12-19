<?php
/**
 * REST routes used by the editor. Saving the Markdown itself goes through the normal post
 * endpoints (see Storage); these cover preview rendering, image upload and status.
 *
 * @package PPMD
 */

declare(strict_types=1);

namespace PPMD;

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
					'path'       => array(
						'type'    => array( 'string', 'null' ),
						'default' => null,
					),
					'links'      => array(
						'type'                 => array( 'object', 'null' ),
						'additionalProperties' => array( 'type' => 'integer' ),
						'default'              => null,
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
		register_rest_route(
			self::NS,
			'/posts/(?P<id>\d+)/links',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'choose_link' ),
				'permission_callback' => array( self::class, 'can_edit' ),
				'args'                => array(
					'ref'    => array(
						'type'     => 'string',
						'required' => true,
					),
					'target' => array(
						'type'     => 'integer',
						'required' => true,
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/import',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'import' ),
				'permission_callback' => array( self::class, 'can_import' ),
				'args'                => array(
					'path'      => array(
						'type'     => 'string',
						'required' => true,
					),
					'markdown'  => array(
						'type'     => 'string',
						'required' => true,
					),
					'post_type' => array(
						'type'    => 'string',
						'default' => 'post',
					),
					'existing'  => array(
						'type'    => 'string',
						'enum'    => array( BulkImporter::UPDATE, BulkImporter::SKIP ),
						'default' => BulkImporter::UPDATE,
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/import/finish',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'finish_import' ),
				'permission_callback' => array( self::class, 'can_import' ),
				'args'                => array(
					'ids'    => array(
						'type'    => 'array',
						'items'   => array( 'type' => 'integer' ),
						'default' => array(),
					),
					'others' => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'skip'   => array(
						'type'    => 'array',
						'items'   => array( 'type' => 'integer' ),
						'default' => array(),
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/import/plan',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'plan_import' ),
				'permission_callback' => array( self::class, 'can_import' ),
				'args'                => array(
					'files'     => array(
						'type'     => 'array',
						'required' => true,
						'items'    => array(
							'type'       => 'object',
							'properties' => array(
								'path'     => array( 'type' => 'string' ),
								'markdown' => array( 'type' => 'string' ),
							),
						),
					),
					'post_type' => array(
						'type'    => 'string',
						'default' => 'post',
					),
				),
			)
		);
	}

	/** @return true|\WP_Error */
	public static function can_import() {
		return current_user_can( 'upload_files' ) && current_user_can( 'edit_posts' ) ? true : self::forbidden();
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
		$title  = $request['drop_title'] ? wp_strip_all_tags( (string) $request['title'] ) : '';
		$path   = $request['path'];
		$links  = $request['links'];
		$result = Storage::render(
			$markdown,
			$post_id,
			html_entity_decode( $title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
			is_string( $path ) ? Meta::sanitize_path( $path ) : null,
			is_array( $links ) ? Meta::sanitize_links( $links ) : null
		);
		$images    = BulkImporter::describe_images( $result->image_refs, $post_id );
		$suggested = FrontMatter::suggest( $result->front_matter, $result->title );
		$author    = isset( $suggested['author'] ) ? Author::resolve( $suggested['author'], $post_id > 0 ? (string) get_post_type( $post_id ) : 'post' ) : null;
		return array(
			'html'          => $result->html,
			'features'      => $result->features,
			'title'         => $result->title,
			'title_dropped' => $result->title_dropped,
			'front_matter'  => $result->front_matter,
			'suggested'     => $suggested,
			'author'        => $author,
			'images'        => $images,
			'links'         => self::describe_links( $result->links ),
		);
	}

	/**
	 * Links to other Markdown files, with what the editor needs to show them.
	 *
	 * @param list<array{ref:string,resolved:bool,id:int,url:string}> $links Links from a render.
	 * @return list<array{ref:string,key:string,resolved:bool,id:int,url:string,title:string}>
	 */
	public static function describe_links( array $links ): array {
		return array_map(
			static fn( array $link ): array => array(
				'ref'      => $link['ref'],
				'key'      => Support\LinkRefs::key( $link['ref'] ),
				'resolved' => $link['resolved'],
				'id'       => $link['id'],
				'url'      => $link['url'],
				'title'    => $link['id'] > 0 ? html_entity_decode( wp_strip_all_tags( get_the_title( $link['id'] ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : '',
			),
			$links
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
			'path'       => (string) get_post_meta( $id, Meta::PATH, true ),
			'links'      => self::describe_links( LinkIndex::state( $id ) ),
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

	/** Import one Markdown file as a post (see BulkImporter). Links are resolved by finish_import(). */
	public static function import( \WP_REST_Request $request ) {
		$type = (string) $request['post_type'];
		$obj  = get_post_type_object( $type );
		if ( ! $obj || ! current_user_can( $obj->cap->create_posts ) ) {
			return self::forbidden();
		}
		LinkIndex::defer( true );
		return BulkImporter::import( (string) $request['path'], (string) $request['markdown'], $type, (string) $request['existing'] );
	}

	/** Generate imported posts again, with their images and links in place. */
	public static function finish_import( \WP_REST_Request $request ) {
		LinkIndex::defer( true );
		$ids  = array_values( array_unique( array_map( 'intval', (array) $request['ids'] ) ) );
		$out  = array();
		$fail = array();
		foreach ( $ids as $id ) {
			$done = BulkImporter::finish( $id );
			if ( is_wp_error( $done ) ) {
				$fail[] = array(
					'id'      => $id,
					'message' => $done->get_error_message(),
				);
			} else {
				$out[] = $done;
			}
		}
		$others = 0;
		if ( $request['others'] ) {
			$others = LinkIndex::refresh_waiting_for( array_map( 'intval', (array) $request['skip'] ) );
		}
		return array(
			'posts'  => $out,
			'failed' => $fail,
			'others' => $others,
		);
	}

	/** For each file: the slug it will use and the post already made from it, if any. */
	public static function plan_import( \WP_REST_Request $request ): array {
		$files = array();
		foreach ( (array) $request['files'] as $file ) {
			$path = (string) ( $file['path'] ?? '' );
			$plan = BulkImporter::plan( $path, (string) ( $file['markdown'] ?? '' ), (string) $request['post_type'] );
			if ( is_wp_error( $plan ) ) {
				$files[] = array(
					'path'  => $path,
					'error' => $plan->get_error_message(),
				);
			} else {
				$files[] = $plan;
			}
		}
		return array( 'files' => $files );
	}

	/** Choose the post a link goes to, for a link that matches no file, and generate the page again. */
	public static function choose_link( \WP_REST_Request $request ) {
		$id     = (int) $request['id'];
		$key    = Support\LinkRefs::key( (string) $request['ref'] );
		$target = (int) $request['target'];
		if ( $target > 0 && ( ! LinkResolver::is_target( $target ) || ! current_user_can( 'read_post', $target ) ) ) {
			return new \WP_Error( 'ppmd_bad_target', __( 'That post cannot be linked to.', 'purpleplatypus-markdown-importer' ), array( 'status' => 400 ) );
		}
		$stored = get_post_meta( $id, Meta::LINKS, true );
		$links  = is_array( $stored ) ? Meta::sanitize_links( $stored ) : array();
		if ( $target > 0 ) {
			$links[ $key ] = $target;
		} else {
			unset( $links[ $key ] );
		}
		update_post_meta( $id, Meta::LINKS, $links );
		$done = Storage::rerender( $id );
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		return array( 'links' => self::describe_links( LinkIndex::state( $id ) ) );
	}
}
