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
		add_action( 'deleted_post', array( self::class, 'on_deleted' ), 10, 2 );
		add_action( 'added_post_meta', array( self::class, 'on_meta' ), 10, 3 );
		add_action( 'updated_post_meta', array( self::class, 'on_meta' ), 10, 3 );
		add_action( 'shutdown', array( self::class, 'flush' ) );
	}

	/**
	 * While on, saving a post does not generate the posts that link to it again. A bulk import
	 * switches it on and calls refresh_waiting_for() once at the end.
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
		delete_post_meta( $post_id, Meta::WANTED );
		$own     = (string) get_post_meta( $post_id, Meta::PATH, true );
		$targets = array();
		$wanted  = array();
		$broken  = false;
		foreach ( $links as $link ) {
			if ( $link['resolved'] && $link['id'] > 0 ) {
				$targets[ $link['id'] ] = true;
			} else {
				$broken = true;
				// The path of the file it points to: a post made from that file resolves it.
				$path = Support\LinkRefs::resolve( $own, $link['ref'] );
				if ( '' !== $path ) {
					$wanted[ $path ] = true;
				}
			}
		}
		foreach ( array_keys( $targets ) as $id ) {
			add_post_meta( $post_id, Meta::LINKS_TO, $id );
		}
		foreach ( array_keys( $wanted ) as $path ) {
			add_post_meta( $post_id, Meta::WANTED, wp_slash( $path ) );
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

	/** Posts that link to a deleted post or page get their link back as written. */
	public static function on_deleted( int $post_id, ?\WP_Post $post = null ): void {
		if ( self::$defer || self::$busy || ! $post instanceof \WP_Post || ! in_array( $post->post_type, Meta::post_types(), true ) ) {
			return;
		}
		self::rerender( self::query( array( self::links_to( $post_id ) ) ), $post_id );
	}

	/**
	 * Generate again the posts that link to a post, and the posts with a link that matched no
	 * file and points at that post's path (the post may be what they were waiting for).
	 *
	 * @return int Number of posts generated again.
	 */
	public static function refresh( int $target_id ): int {
		$query = array( self::links_to( $target_id ) );
		$path  = (string) get_post_meta( $target_id, Meta::PATH, true );
		if ( '' !== $path ) {
			$query[]           = self::wanting( array( $path ) );
			$query['relation'] = 'OR';
		}
		return self::rerender( self::query( $query ), $target_id );
	}

	/**
	 * After an import: generate again the posts imported earlier that have a link to one of the
	 * imported files.
	 *
	 * @param list<int> $ids The imported posts, which are left out themselves.
	 * @return int Number of posts generated again.
	 */
	public static function refresh_waiting_for( array $ids ): int {
		$paths = array();
		foreach ( $ids as $id ) {
			$path = (string) get_post_meta( (int) $id, Meta::PATH, true );
			if ( '' !== $path ) {
				$paths[] = $path;
			}
		}
		if ( ! $paths ) {
			return 0;
		}
		$done = 0;
		foreach ( array_chunk( array_values( array_unique( $paths ) ), 100 ) as $chunk ) {
			$done += self::rerender( array_values( array_diff( self::query( array( self::wanting( $chunk ) ) ), $ids ) ), 0 );
		}
		return $done;
	}

	/** @return array<string,mixed> */
	private static function links_to( int $id ): array {
		return array(
			'key'   => Meta::LINKS_TO,
			'value' => $id,
		);
	}

	/**
	 * @param list<string> $paths File paths.
	 * @return array<string,mixed>
	 */
	private static function wanting( array $paths ): array {
		return array(
			'key'     => Meta::WANTED,
			'value'   => $paths,
			'compare' => 'IN',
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
