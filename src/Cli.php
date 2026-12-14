<?php
/**
 * WP-CLI commands.
 *
 * @package PPMD
 */

declare(strict_types=1);

namespace PPMD;

final class Cli {

	/**
	 * Regenerate the stored HTML of posts that have imported Markdown.
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : Post IDs. Default: every post with Markdown.
	 *
	 * [--outdated]
	 * : Only posts rendered by an older version of the renderer.
	 *
	 * @param list<string>         $args  Positional arguments.
	 * @param array<string,string> $assoc Named arguments.
	 */
	public function rerender( array $args, array $assoc ): void {
		$ids = array_map( 'intval', $args );
		if ( ! $ids ) {
			$ids = get_posts(
				array(
					'post_type'      => Meta::post_types(),
					'post_status'    => 'any',
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'meta_key'       => Meta::SOURCE, // phpcs:ignore WordPress.DB.SlowDBQuery
					'meta_compare'   => 'EXISTS',
				)
			);
		}
		$done = 0;
		foreach ( $ids as $id ) {
			if ( isset( $assoc['outdated'] ) && (int) get_post_meta( $id, Meta::VERSION, true ) >= Markdown\Renderer::VERSION ) {
				continue;
			}
			$result = Storage::rerender( $id );
			if ( is_wp_error( $result ) ) {
				\WP_CLI::warning( "#{$id}: " . $result->get_error_message() );
				continue;
			}
			++$done;
		}
		\WP_CLI::success( "Re-rendered {$done} post(s)." );
	}
}
