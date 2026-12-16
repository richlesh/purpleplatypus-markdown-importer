<?php
/**
 * Maps relative links to other Markdown files, as written in a post's Markdown, to the posts made
 * from those files.
 *
 * A link is resolved against the post's own path (Meta::PATH). The user's choice for a link that
 * matches nothing (Meta::LINKS) wins over the path.
 *
 * @package PPMD
 */

declare(strict_types=1);

namespace PPMD;

use PPMD\Support\LinkRefs;

final class LinkResolver {

	/**
	 * @param string            $from      Path of the post's own Markdown file, or ''.
	 * @param array<string,int> $overrides Link key => target post ID.
	 */
	public function __construct( private readonly string $from, private readonly array $overrides = array() ) {}

	/**
	 * @param int                    $post_id   Post ID, or 0 for a post without one yet.
	 * @param string|null            $path      Path to use instead of the stored one.
	 * @param array<string,int>|null $overrides Choices to use instead of the stored ones.
	 */
	public static function for_post( int $post_id, ?string $path = null, ?array $overrides = null ): self {
		if ( null === $path ) {
			$path = $post_id > 0 ? (string) get_post_meta( $post_id, Meta::PATH, true ) : '';
		}
		if ( null === $overrides ) {
			$stored    = $post_id > 0 ? get_post_meta( $post_id, Meta::LINKS, true ) : array();
			$overrides = is_array( $stored ) ? Meta::sanitize_links( $stored ) : array();
		}
		return new self( $path, $overrides );
	}

	/** @return callable(string):?array{url:string,id:int} */
	public function callback(): callable {
		return fn( string $href ): ?array => $this->resolve( $href );
	}

	/** @return array{url:string,id:int}|null */
	public function resolve( string $href ): ?array {
		$id = (int) ( $this->overrides[ LinkRefs::key( $href ) ] ?? 0 );
		if ( $id > 0 && ! self::is_target( $id ) ) {
			$id = 0;
		}
		if ( 0 === $id ) {
			$path = LinkRefs::resolve( $this->from, $href );
			$id   = '' === $path ? 0 : self::find_by_path( $path );
		}
		if ( 0 === $id ) {
			return null;
		}
		$url = (string) get_permalink( $id );
		if ( '' === $url ) {
			return null;
		}
		$suffix = LinkRefs::suffix( $href );
		if ( str_starts_with( $suffix, '?' ) && str_contains( $url, '?' ) ) {
			$suffix = '&' . substr( $suffix, 1 );
		}
		return array(
			'url' => $url . $suffix,
			'id'  => $id,
		);
	}

	/** Whether a post can be the target of a link: it exists, is of a supported type and is not in the trash. */
	public static function is_target( int $id ): bool {
		$post = get_post( $id );
		return $post instanceof \WP_Post
			&& in_array( $post->post_type, Meta::post_types(), true )
			&& ! in_array( $post->post_status, array( 'trash', 'auto-draft' ), true );
	}

	/** The post made from the Markdown file at a path, or 0. With several, the oldest. */
	public static function find_by_path( string $path ): int {
		if ( '' === $path ) {
			return 0;
		}
		$ids = get_posts(
			array(
				'post_type'        => Meta::post_types(),
				'post_status'      => array( 'publish', 'future', 'draft', 'pending', 'private' ),
				'meta_key'         => Meta::PATH, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'       => $path, // phpcs:ignore WordPress.DB.SlowDBQuery
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'posts_per_page'   => 1,
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => true,
			)
		);
		return $ids ? (int) $ids[0] : 0;
	}
}
