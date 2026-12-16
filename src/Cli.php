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

	/**
	 * Import a folder of Markdown files, or a ZIP file or TextPack, as draft posts or pages.
	 *
	 * Each file becomes one post. Images next to the files go to the Media Library, and links
	 * from one file to another point at the page made from that file. A file that was imported
	 * before (same path within the folder) updates its post.
	 *
	 * Run as a user who may create posts and upload files, with --user.
	 *
	 * ## OPTIONS
	 *
	 * <path>
	 * : Folder, .zip or .textpack file.
	 *
	 * [--post-type=<type>]
	 * : Type of the new posts.
	 * ---
	 * default: post
	 * ---
	 *
	 * [--prefix=<name>]
	 * : Project folder name that starts the path stored for each file, such as project1 in
	 * project1/docs/setup.md. Default: the folder's name; for an archive, the folder inside it
	 * that holds everything, else the archive's name. Use the old name after renaming a folder,
	 * so the files still match the posts imported before.
	 *
	 * [--skip-existing]
	 * : Leave posts made from these files before as they are.
	 *
	 * [--no-remote]
	 * : Do not download images linked from other websites.
	 *
	 * [--dry-run]
	 * : List the files, their slugs and the posts they match, and import nothing.
	 *
	 * ## EXAMPLES
	 *
	 *     wp ppmd import ./notes --user=admin
	 *     wp ppmd import notes.zip --post-type=page --skip-existing --user=admin
	 *
	 * @param list<string>         $args  Positional arguments.
	 * @param array<string,string> $assoc Named arguments.
	 */
	public function import( array $args, array $assoc ): void {
		if ( ! is_user_logged_in() ) {
			\WP_CLI::error( 'Run the import as a user who may create posts and upload files, for example with --user=admin.' );
		}
		$type     = (string) ( $assoc['post-type'] ?? 'post' );
		$importer = new FolderImporter(
			(string) $args[0],
			static function ( string $path ): void {
				\WP_CLI::log( $path );
			},
			isset( $assoc['prefix'] ) ? (string) $assoc['prefix'] : null
		);

		if ( isset( $assoc['dry-run'] ) ) {
			$plan = $importer->plan( $type );
			if ( is_wp_error( $plan ) ) {
				\WP_CLI::error( $plan->get_error_message() );
			}
			$rows = array_map(
				static fn( array $p ): array => array(
					'file'    => $p['path'],
					'slug'    => $p['slug'] ?? '',
					'matches' => isset( $p['error'] ) ? 'error: ' . $p['error'] : ( $p['existing'] ? sprintf( '#%d %s (%s, %s)', $p['existing']['id'], $p['existing']['title'], $p['existing']['type'], $p['existing']['status'] ) : 'new' ),
				),
				$plan
			);
			\WP_CLI\Utils\format_items( 'table', $rows, array( 'file', 'slug', 'matches' ) );
			return;
		}

		$out = $importer->run(
			array(
				'post_type' => $type,
				'existing'  => isset( $assoc['skip-existing'] ) ? BulkImporter::SKIP : BulkImporter::UPDATE,
				'remote'    => (bool) \WP_CLI\Utils\get_flag_value( $assoc, 'remote', true ),
			)
		);
		if ( is_wp_error( $out ) ) {
			\WP_CLI::error( $out->get_error_message() );
		}
		$rows = array_map(
			static fn( array $f ): array => array(
				'file'   => $f['path'],
				'id'     => $f['id'],
				'status' => $f['status'],
				'slug'   => $f['slug'],
			),
			$out['files']
		);
		if ( $rows ) {
			\WP_CLI\Utils\format_items( 'table', $rows, array( 'file', 'id', 'status', 'slug' ) );
		}
		foreach ( $out['files'] as $f ) {
			foreach ( $f['notes'] as $note ) {
				\WP_CLI::warning( "{$f['path']}: {$note}" );
			}
		}
		foreach ( $out['failed'] as $f ) {
			\WP_CLI::warning( "{$f['path']}: {$f['message']}" );
		}
		foreach ( $out['images']['failed'] as $f ) {
			\WP_CLI::warning( "Image could not be imported: {$f}" );
		}
		foreach ( $out['images']['missing'] as $f ) {
			\WP_CLI::warning( "Image not found: {$f}" );
		}
		foreach ( $out['posts'] as $post ) {
			foreach ( $post['links'] as $link ) {
				if ( ! $link['resolved'] ) {
					\WP_CLI::warning( sprintf( '#%d %s: link %s matches no file', $post['id'], $post['title'], $link['ref'] ) );
				}
			}
		}
		\WP_CLI::success(
			sprintf(
				'%d file(s) imported, %d skipped, %d failed. Images: %d uploaded, %d reused.',
				count( array_filter( $out['files'], static fn( array $f ): bool => 'skipped' !== $f['status'] ) ),
				count( array_filter( $out['files'], static fn( array $f ): bool => 'skipped' === $f['status'] ) ),
				count( $out['failed'] ),
				$out['images']['uploaded'],
				$out['images']['reused']
			)
		);
	}

	/**
	 * List links from imported Markdown to other Markdown files, and where each goes.
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : Post IDs. Default: every post with such links.
	 *
	 * [--broken]
	 * : Only links that match no file.
	 *
	 * [--format=<format>]
	 * : table, csv, json or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param list<string>         $args  Positional arguments.
	 * @param array<string,string> $assoc Named arguments.
	 */
	public function links( array $args, array $assoc ): void {
		$ids = array_map( 'intval', $args );
		if ( ! $ids ) {
			$ids = get_posts(
				array(
					'post_type'      => Meta::post_types(),
					'post_status'    => 'any',
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'meta_key'       => isset( $assoc['broken'] ) ? Meta::BROKEN : Meta::LINK_STATE, // phpcs:ignore WordPress.DB.SlowDBQuery
					'meta_compare'   => 'EXISTS',
				)
			);
		}
		$rows = array();
		foreach ( $ids as $id ) {
			foreach ( Rest::describe_links( LinkIndex::state( (int) $id ) ) as $link ) {
				if ( isset( $assoc['broken'] ) && $link['resolved'] ) {
					continue;
				}
				$rows[] = array(
					'post'   => (int) $id,
					'path'   => (string) get_post_meta( (int) $id, Meta::PATH, true ),
					'link'   => $link['ref'],
					'target' => $link['resolved'] ? sprintf( '#%d %s', $link['id'], $link['title'] ) : '-',
					'url'    => $link['url'],
				);
			}
		}
		\WP_CLI\Utils\format_items( (string) ( $assoc['format'] ?? 'table' ), $rows, array( 'post', 'path', 'link', 'target', 'url' ) );
	}
}
