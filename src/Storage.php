<?php
/**
 * Save pipeline: the Markdown in post meta is the source of truth, post_content holds the HTML
 * generated from it. The HTML is produced when the post is saved and served as is.
 *
 * @package PPMD
 */

declare(strict_types=1);

namespace PPMD;

use PPMD\Markdown\RenderResult;
use PPMD\Markdown\Renderer;
use PPMD\Support\Kses;

final class Storage {

	/** @var array<int,string> Markdown waiting to be rendered, by post ID (0 = a post not inserted yet). */
	private static array $pending = array();

	/** @var array<int,bool> Hide-the-repeated-title setting sent with a REST save, by post ID. */
	private static array $pending_drop = array();

	/** @var array<int,string> Path of the Markdown file sent with a REST save, by post ID. */
	private static array $pending_path = array();

	/** @var array<int,array<string,int>> Link choices sent with a REST save, by post ID. */
	private static array $pending_links = array();

	/** @var array{id:int,hash:string,result:RenderResult,path:?string,links:?array<string,int>}|null */
	private static ?array $rendered = null;

	public static function hooks(): void {
		add_action(
			'init',
			static function (): void {
				foreach ( Meta::post_types() as $type ) {
					add_filter( "rest_pre_insert_{$type}", array( self::class, 'rest_pre_insert' ), 10, 2 );
				}
			},
			20
		);
		add_filter( 'wp_insert_post_data', array( self::class, 'filter_post_data' ), 20, 4 );
		add_action( 'wp_after_insert_post', array( self::class, 'after_insert' ), 10, 4 );
	}

	/**
	 * Validate the Markdown in a REST save and remember it for filter_post_data().
	 *
	 * @param \stdClass        $prepared Prepared post.
	 * @param \WP_REST_Request $request  Request.
	 * @return \stdClass|\WP_Error
	 */
	public static function rest_pre_insert( $prepared, $request ) {
		$meta = $request->get_param( 'meta' );
		if ( is_array( $meta ) && array_key_exists( Meta::DROP_TITLE, $meta ) ) {
			self::$pending_drop[ (int) ( $prepared->ID ?? 0 ) ] = (bool) $meta[ Meta::DROP_TITLE ];
		}
		if ( is_array( $meta ) && array_key_exists( Meta::PATH, $meta ) && is_string( $meta[ Meta::PATH ] ) ) {
			self::$pending_path[ (int) ( $prepared->ID ?? 0 ) ] = Meta::sanitize_path( $meta[ Meta::PATH ] );
		}
		if ( is_array( $meta ) && array_key_exists( Meta::LINKS, $meta ) && is_array( $meta[ Meta::LINKS ] ) ) {
			self::$pending_links[ (int) ( $prepared->ID ?? 0 ) ] = Meta::sanitize_links( $meta[ Meta::LINKS ] );
		}
		if ( ! is_array( $meta ) || ! array_key_exists( Meta::SOURCE, $meta ) || ! is_string( $meta[ Meta::SOURCE ] ) ) {
			return $prepared;
		}
		if ( ! current_user_can( 'upload_files' ) ) {
			return new \WP_Error( 'ppmd_forbidden', __( 'You are not allowed to import Markdown.', 'purpleplatypus-markdown-importer' ), array( 'status' => rest_authorization_required_code() ) );
		}
		$error = self::validate( $meta[ Meta::SOURCE ] );
		if ( $error ) {
			return $error;
		}
		self::$pending[ (int) ( $prepared->ID ?? 0 ) ] = $meta[ Meta::SOURCE ];
		return $prepared;
	}

	/**
	 * Render the Markdown into post_content. Runs for every save of a post that has Markdown.
	 *
	 * @param array<string,mixed> $data    Slashed post data about to be written.
	 * @param array<string,mixed> $postarr Slashed post array.
	 * @return array<string,mixed>
	 */
	public static function filter_post_data( $data, $postarr ) {
		if ( ! in_array( $data['post_type'] ?? '', Meta::post_types(), true ) || 'auto-draft' === ( $data['post_status'] ?? '' ) ) {
			return $data;
		}
		$id     = (int) ( $postarr['ID'] ?? 0 );
		$source = self::$pending[ $id ] ?? null;
		$path   = self::$pending_path[ $id ] ?? null;
		$links  = self::$pending_links[ $id ] ?? null;
		unset( self::$pending[ $id ], self::$pending_path[ $id ], self::$pending_links[ $id ] );
		if ( null === $source && $id > 0 ) {
			$stored = (string) get_post_meta( $id, Meta::SOURCE, true );
			$source = '' === $stored ? null : $stored;
		}
		if ( null === $source ) {
			return $data;
		}

		// Images follow the slug: move them into a folder with the post's final slug first, so the
		// HTML below is generated with their new URLs.
		if ( $id > 0 ) {
			ImageMover::sync( $id, (string) wp_unslash( $data['post_name'] ?? '' ), (string) ( $data['post_status'] ?? '' ) );
		}

		$drop = self::$pending_drop[ $id ] ?? self::stored_drop( $id );
		unset( self::$pending_drop[ $id ] );
		$title = html_entity_decode( wp_strip_all_tags( (string) wp_unslash( $data['post_title'] ?? '' ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		$result = self::render( $source, $id, $drop ? $title : '', $path, $links );

		$data['post_content'] = wp_slash( self::wrap( $result->html ) );
		self::$rendered       = array(
			'id'     => $id,
			'hash'   => hash( 'sha256', $source ),
			'result' => $result,
			'path'   => $path,
			'links'  => $links,
		);
		return $data;
	}

	/** Store the details of the render once the post has an ID. */
	public static function after_insert( int $post_id, ?\WP_Post $post = null, bool $update = false, ?\WP_Post $before = null ): void {
		$r = self::$rendered;
		if ( null === $r ) {
			return;
		}
		// Saving a post saves a revision first, and that save ends before the post's own does.
		// The render belongs to the post: leave it for the post's save.
		if ( ( $post instanceof \WP_Post && ! in_array( $post->post_type, Meta::post_types(), true ) ) || ( $r['id'] > 0 && $r['id'] !== $post_id ) ) {
			return;
		}
		self::$rendered = null;
		if ( null !== $r['path'] ) {
			update_post_meta( $post_id, Meta::PATH, wp_slash( $r['path'] ) );
		}
		if ( null !== $r['links'] ) {
			update_post_meta( $post_id, Meta::LINKS, $r['links'] );
		}
		update_post_meta( $post_id, Meta::HASH, $r['hash'] );
		update_post_meta( $post_id, Meta::VERSION, Renderer::VERSION );
		update_post_meta( $post_id, Meta::FEATURES, $r['result']->features );
		update_post_meta( $post_id, Meta::FRONT, wp_slash( $r['result']->front_matter ) );
		LinkIndex::store( $post_id, $r['result']->links );
		if ( $post instanceof \WP_Post ) {
			LinkIndex::after_save( $post_id, $post, $update, $before );
		}
	}

	/**
	 * Store new Markdown for a post and regenerate its HTML.
	 *
	 * @return int|\WP_Error The post ID.
	 */
	public static function save_source( int $post_id, string $markdown ) {
		$error = self::validate( $markdown );
		if ( $error ) {
			return $error;
		}
		update_post_meta( $post_id, Meta::SOURCE, wp_slash( $markdown ) );
		self::$pending[ $post_id ] = $markdown;
		$result                    = wp_update_post( wp_slash( array( 'ID' => $post_id ) ), true );
		unset( self::$pending[ $post_id ] );
		return $result;
	}

	/** Regenerate the HTML of a post from its stored Markdown. */
	public static function rerender( int $post_id ) {
		if ( ! Meta::is_managed( $post_id ) ) {
			return new \WP_Error( 'ppmd_not_managed', __( 'This post has no imported Markdown.', 'purpleplatypus-markdown-importer' ) );
		}
		return wp_update_post( wp_slash( array( 'ID' => $post_id ) ), true );
	}

	/** Whether a leading heading that repeats the post title is left out. On unless switched off. */
	public static function stored_drop( int $post_id ): bool {
		if ( $post_id <= 0 || ! metadata_exists( 'post', $post_id, Meta::DROP_TITLE ) ) {
			return true;
		}
		return (bool) get_post_meta( $post_id, Meta::DROP_TITLE, true );
	}

	/**
	 * Render Markdown for a post, as the current user would save it.
	 *
	 * @param string                 $markdown   Markdown source.
	 * @param int                    $post_id    Post ID, or 0 for a post without one yet.
	 * @param string                 $drop_title The post title when a repeated leading heading should be left out, else ''.
	 * @param string|null            $path  Path of the Markdown file, when not the stored one.
	 * @param array<string,int>|null $links Choices for links that match no file, when not the stored ones.
	 */
	public static function render( string $markdown, int $post_id, string $drop_title = '', ?string $path = null, ?array $links = null ): RenderResult {
		$allow_html = current_user_can( 'unfiltered_html' );
		$result     = ( new Renderer() )->render(
			$markdown,
			array(
				'allow_html'      => $allow_html,
				'resolver'        => ImageResolver::for_post( $post_id ),
				'link_resolver'   => LinkResolver::for_post( $post_id, $path, $links )->callback(),
				'footnote_prefix' => $post_id > 0 ? 'ppmd' . $post_id . '-' : '',
				'drop_title'      => $drop_title,
			)
		);
		if ( $allow_html ) {
			return $result;
		}
		return new RenderResult( Kses::filter( $result->html ), $result->features, $result->front_matter, $result->image_refs, $result->title, $result->title_dropped, $result->links );
	}

	/** The block wrapper stored in post_content. */
	public static function wrap( string $html ): string {
		return "<!-- wp:ppmd/markdown -->\n<div class=\"wp-block-ppmd-markdown ppmd-markdown\">" . $html . "</div>\n<!-- /wp:ppmd/markdown -->";
	}

	public static function validate( string $markdown ): ?\WP_Error {
		if ( strlen( $markdown ) > Meta::max_source_bytes() ) {
			return new \WP_Error(
				'ppmd_too_large',
				sprintf(
					/* translators: %s: size limit, e.g. "5 MB". */
					__( 'The Markdown is larger than the limit of %s.', 'purpleplatypus-markdown-importer' ),
					size_format( Meta::max_source_bytes() )
				),
				array( 'status' => 413 )
			);
		}
		if ( ! mb_check_encoding( $markdown, 'UTF-8' ) ) {
			return new \WP_Error( 'ppmd_encoding', __( 'The Markdown is not valid UTF-8.', 'purpleplatypus-markdown-importer' ), array( 'status' => 400 ) );
		}
		return null;
	}
}
