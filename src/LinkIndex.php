<?php
/**
 * Remembers which posts link to which, so that a page is generated again when the page it links
 * to appears, changes address or goes away.
 *
 * @package PPMD
 */

declare(strict_types=1);

namespace PPMD;

final class LinkIndex {

	private static bool $defer = false;
	private static bool $busy  = false;

	/** @var array<int,true> Posts whose path changed, waiting until their save is complete. */
	private static array $queued = array();

	public static function hooks(): void {
		add_action( 'deleted_post', array( self::class, 'on_deleted' ) );
		add_action( 'added_post_meta', array( self::class, 'on_meta' ), 10, 3 );
		add_action( 'updated_post_meta', array( self::class, 'on_meta' ), 10, 3 );
		add_action( 'shutdown', array( self::class, 'flush' ) );
	}

	/**
	 * While on, saving a post does not generate the posts that link to it again. A bulk import
	 * switches it on and calls refresh_pending() once at the end.
	 */
	public static function defer( bool $on ): void {
		self::$defer = $on;
	}

	/**
	 * Store what a render found.
	 *
	 * @param list<array{ref:string,resolved:bool,id:int,url:string}> $links Links to other Markdown files.
	 */
	public static function store( int $post_id, array $links ): void {
		delete_post_meta( $post_id, Meta::LINKS_TO );
		$targets = array();
		$broken  = false;
		foreach ( $links as $link ) {
			if ( $link['resolved'] && $link['id'] > 0 ) {
				$targets[ $link['id'] ] = true;
			} else {
				$broken = true;
			}
		}
		foreach ( array_keys( $targets ) as $id ) {
			add_post_meta( $post_id, Meta::LINKS_TO, $id );
		}
		if ( $broken ) {
			update_post_meta( $post_id, Meta::BROKEN, 1 );
		} else {
			delete_post_meta( $post_id, Meta::BROKEN );
		}
		if ( $links ) {
			update_post_meta( $post_id, Meta::LINK_STATE, wp_slash( $links ) );
		} else {
			delete_post_meta( $post_id, Meta::LINK_STATE );
		}
	}

	/** @return list<array{ref:string,resolved:bool,id:int,url:string}> */
	public static function state( int $post_id ): array {
		$state = get_post_meta( $post_id, Meta::LINK_STATE, true );
		return is_array( $state ) ? array_values( $state ) : array();
	}

	/**
	 * After a post was saved: generate the posts that link to it again when it is new, or its
	 * address changed.
	 */
	public static function after_save( int $post_id, \WP_Post $post, bool $update, ?\WP_Post $before ): void {
		if ( self::$defer || self::$busy ) {
			return;
		}
		if ( isset( self::$queued[ $post_id ] ) ) {
			unset( self::$queued[ $post_id ] );
			self::refresh( $post_id );
			self::flush();
			return;
		}
		$changed = ! $update
			|| null === $before
			|| $before->post_name !== $post->post_name
			|| $before->post_status !== $post->post_status;
		if ( $changed ) {
			self::refresh( $post_id );
		}
	}

	/**
	 * A post got a path (or a new one): posts that link to that path may resolve now. That waits
	 * until the post's own save is complete, because generating other posts in the middle of it
	 * would mix up what is stored for which post.
	 */
	public static function on_meta( int|string $meta_id, int|string $post_id, string $key ): void {
		if ( Meta::PATH === $key && ! self::$defer && ! self::$busy ) {
			self::$queued[ (int) $post_id ] = true;
		}
	}

	/** Generate the posts waiting on a changed path. */
	public static function flush(): void {
		$ids          = array_keys( self::$queued );
		self::$queued = array();
		foreach ( $ids as $id ) {
			self::refresh( $id );
		}
	}

	public static function on_deleted( int $post_id ): void {
		if ( ! self::$defer && ! self::$busy ) {
			self::refresh( $post_id );
		}
	}

	/**
	 * Generate again the posts that link to a post, and the posts that have links that could not
	 * be resolved (the post may be what they were waiting for).
	 *
	 * @return int Number of posts generated again.
	 */
	public static function refresh( int $target_id ): int {
		return self::rerender(
			self::query(
				array(
					'relation' => 'OR',
					array(
						'key'   => Meta::LINKS_TO,
						'value' => $target_id,
					),
					array(
						'key'     => Meta::BROKEN,
						'compare' => 'EXISTS',
					),
				)
			),
			$target_id
		);
	}

	/**
	 * Generate again every post that has links that could not be resolved.
	 *
	 * @param list<int> $skip Posts to leave out, because they were just generated.
	 */
	public static function refresh_pending( array $skip = array() ): int {
		return self::rerender(
			array_values(
				array_diff(
					self::query(
						array(
							array(
								'key'     => Meta::BROKEN,
								'compare' => 'EXISTS',
							),
						)
					),
					$skip
				)
			),
			0
		);
	}

	/**
	 * @param array<int|string,mixed> $meta_query Meta query.
	 * @return list<int>
	 */
	private static function query( array $meta_query ): array {
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'        => Meta::post_types(),
					'post_status'      => 'any',
					'posts_per_page'   => -1,
					'fields'           => 'ids',
					'no_found_rows'    => true,
					'suppress_filters' => true,
					'meta_query'       => $meta_query, // phpcs:ignore WordPress.DB.SlowDBQuery
				)
			)
		);
	}

	/**
	 * @param list<int> $ids    Post IDs.
	 * @param int       $except A post to leave out, or 0.
	 */
	private static function rerender( array $ids, int $except ): int {
		$done       = 0;
		self::$busy = true;
		try {
			foreach ( $ids as $id ) {
				if ( $id !== $except && Meta::is_managed( $id ) && ! is_wp_error( Storage::rerender( $id ) ) ) {
					++$done;
				}
			}
		} finally {
			self::$busy = false;
		}
		return $done;
	}
}
