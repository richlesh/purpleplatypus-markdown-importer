<?php
/**
 * Imports a folder (or a ZIP file or TextPack) of Markdown files on the server, for WP-CLI. Does
 * what the Tools screen does: one post per file, images to the Media Library, links between the
 * files filled in once all of them are in.
 *
 * @package PPMD
 */

declare(strict_types=1);

namespace PPMD;

use PPMD\Support\ImageRefs;
use PPMD\Support\LinkRefs;

final class FolderImporter {

	private const MD_EXT    = '/\.(md|markdown|txt)$/i';
	private const IMAGE_EXT = '/\.(png|jpe?g|gif|webp|svg)$/i';
	private const JUNK      = '#(^|/)(__MACOSX/|\._|\.DS_Store$|\.git/)#';

	/** @var callable(string):void */
	private $log;

	private string $tmp = '';

	/**
	 * @param string                     $source Folder, or .zip / .textpack file.
	 * @param callable(string):void|null $log    Receives progress messages.
	 * @param string|null                $prefix Project folder name to put in front of each path,
	 *                                           instead of the one found (see scan()).
	 */
	public function __construct( private readonly string $source, ?callable $log = null, private readonly ?string $prefix = null ) {
		$this->log = $log ?? static function ( string $message ): void {};
	}

	public function __destruct() {
		if ( '' !== $this->tmp ) {
			self::remove_tree( $this->tmp );
		}
	}

	/**
	 * The Markdown files and images, with paths within the project, and the project folder name
	 * that starts the path stored for each file. Same rule as projectRoot() in src-js/files.js:
	 *
	 * - A folder: its name.
	 * - An archive whose files are all inside one folder: that folder's name.
	 * - An archive with files at its top level: the archive's name without .zip or .textpack.
	 *
	 * @return array{root:string,prefix:string,markdowns:array<string,string>,images:array<string,string>}|\WP_Error
	 *         markdowns: path => file on disk; images: path => file on disk.
	 */
	public function scan() {
		$root    = $this->source;
		$archive = is_file( $root ) && 1 === preg_match( '/\.(zip|textpack)$/i', $root );
		$name    = $archive ? (string) preg_replace( '/\.(zip|textpack)$/i', '', basename( $root ) ) : basename( (string) realpath( $root ) );
		if ( $archive ) {
			$root = $this->extract( $root );
			if ( is_wp_error( $root ) ) {
				return $root;
			}
		}
		$root = rtrim( (string) realpath( $root ), '/' );
		if ( '' === $root || ! is_dir( $root ) ) {
			return new \WP_Error( 'ppmd_no_folder', __( 'The folder or archive was not found.', 'purpleplatypus-markdown-importer' ) );
		}
		$markdowns = array();
		$images    = array();
		$files     = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			if ( ! $file->isFile() ) {
				continue;
			}
			$path = substr( str_replace( '\\', '/', $file->getPathname() ), strlen( $root ) + 1 );
			if ( 1 === preg_match( self::JUNK, $path ) ) {
				continue;
			}
			if ( 1 === preg_match( self::MD_EXT, $path ) ) {
				$markdowns[ $path ] = $file->getPathname();
			} elseif ( 1 === preg_match( self::IMAGE_EXT, $path ) ) {
				$images[ $path ] = $file->getPathname();
			}
		}
		ksort( $markdowns, SORT_NATURAL );
		$scan = array(
			'root'      => $root,
			'prefix'    => $name,
			'markdowns' => $markdowns,
			'images'    => $images,
		);
		if ( $archive ) {
			$scan = self::strip_top_folder( $scan );
		}
		if ( null !== $this->prefix ) {
			$scan['prefix'] = self::clean_prefix( $this->prefix );
		}
		return $scan;
	}

	/** A prefix as typed: forward slashes, no empty, "." or ".." parts. */
	public static function clean_prefix( string $prefix ): string {
		$parts = array_filter(
			array_map( 'trim', explode( '/', str_replace( '\\', '/', $prefix ) ) ),
			static fn( string $part ): bool => '' !== $part && '.' !== $part && '..' !== $part
		);
		return implode( '/', $parts );
	}

	/**
	 * The path stored for a file: the project folder name, then the path within the project.
	 *
	 * @param array{prefix:string} $scan Result of scan().
	 */
	private static function stored( array $scan, string $path ): string {
		return '' === $scan['prefix'] ? $path : $scan['prefix'] . '/' . $path;
	}

	/**
	 * What importing would do, file by file.
	 *
	 * @return list<array<string,mixed>>|\WP_Error
	 */
	public function plan( string $post_type ) {
		$scan = $this->scan();
		if ( is_wp_error( $scan ) ) {
			return $scan;
		}
		$out = array();
		foreach ( $scan['markdowns'] as $path => $file ) {
			$plan  = BulkImporter::plan( self::stored( $scan, $path ), (string) file_get_contents( $file ), $post_type ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			$out[] = is_wp_error( $plan ) ? array(
				'path'  => self::stored( $scan, $path ),
				'error' => $plan->get_error_message(),
			) : $plan;
		}
		return $out;
	}

	/**
	 * Import every Markdown file.
	 *
	 * @param array{post_type?:string,existing?:string,remote?:bool} $options Options.
	 * @return array{files:list<array<string,mixed>>,failed:list<array{path:string,message:string}>,images:array{uploaded:int,reused:int,failed:list<string>,missing:list<string>},posts:list<array<string,mixed>>}|\WP_Error
	 */
	public function run( array $options = array() ) {
		$type     = $options['post_type'] ?? 'post';
		$existing = $options['existing'] ?? BulkImporter::UPDATE;
		$remote   = $options['remote'] ?? true;
		$obj      = get_post_type_object( $type );
		if ( ! $obj || ! in_array( $type, Meta::post_types(), true ) ) {
			return new \WP_Error( 'ppmd_post_type', __( 'This type of post cannot be imported.', 'purpleplatypus-markdown-importer' ) );
		}
		if ( ! current_user_can( $obj->cap->create_posts ) || ! current_user_can( 'upload_files' ) ) {
			return new \WP_Error( 'ppmd_forbidden', __( 'You are not allowed to import Markdown.', 'purpleplatypus-markdown-importer' ) );
		}
		$scan = $this->scan();
		if ( is_wp_error( $scan ) ) {
			return $scan;
		}

		$out = array(
			'files'  => array(),
			'failed' => array(),
			'images' => array(
				'uploaded' => 0,
				'reused'   => 0,
				'failed'   => array(),
				'missing'  => array(),
			),
			'posts'  => array(),
		);
		$ids = array();
		LinkIndex::defer( true );
		try {
			foreach ( $scan['markdowns'] as $path => $file ) {
				$stored = self::stored( $scan, $path );
				( $this->log )( $stored );
				$res = BulkImporter::import( $stored, (string) file_get_contents( $file ), $type, $existing ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				if ( is_wp_error( $res ) ) {
					$out['failed'][] = array(
						'path'    => $stored,
						'message' => $res->get_error_message(),
					);
					continue;
				}
				$out['files'][] = array( 'path' => $stored ) + $res;
				if ( 'skipped' === $res['status'] ) {
					continue;
				}
				$ids[] = $res['id'];
				foreach ( $res['images'] as $image ) {
					$this->import_image( $res['id'], $res['slug'], $path, $stored, $image, $scan['images'], $remote, $out['images'] );
				}
			}
			foreach ( $ids as $id ) {
				$done = BulkImporter::finish( $id );
				if ( is_wp_error( $done ) ) {
					$out['failed'][] = array(
						'path'    => (string) get_post_meta( $id, Meta::PATH, true ),
						'message' => $done->get_error_message(),
					);
				} else {
					$out['posts'][] = $done;
				}
			}
			LinkIndex::refresh_waiting_for( $ids );
		} finally {
			LinkIndex::defer( false );
		}
		return $out;
	}

	/**
	 * @param array<string,mixed>                                                     $image  Entry from BulkImporter::describe_images().
	 * @param array<string,string>                                                    $files  Image path => file on disk.
	 * @param array{uploaded:int,reused:int,failed:list<string>,missing:list<string>} $tally  Counts.
	 */
	private function import_image( int $post_id, string $slug, string $md_path, string $label, array $image, array $files, bool $remote, array &$tally ): void {
		$ref = (string) $image['ref'];
		if ( $image['remote'] ) {
			if ( ! $remote || $image['resolved'] ) {
				return;
			}
			$res = ImageImporter::import_remote( $post_id, $ref, $slug );
		} else {
			if ( 1 === preg_match( '#^(data:|mailto:|\#)#i', $ref ) ) {
				return;
			}
			$file = self::match( $ref, $md_path, $files );
			if ( null === $file ) {
				if ( ! $image['resolved'] ) {
					$tally['missing'][] = "{$label}: {$ref}";
				}
				return;
			}
			// The importer moves the file it is given into the uploads folder: give it a copy.
			require_once ABSPATH . 'wp-admin/includes/file.php';
			$copy = wp_tempnam( basename( $file ) );
			if ( ! copy( $file, $copy ) ) {
				$tally['failed'][] = "{$label}: {$ref}";
				return;
			}
			$res = ImageImporter::import_file( $post_id, ImageRefs::normalize( $ref ), $copy, basename( $file ), $slug );
			if ( is_file( $copy ) ) {
				wp_delete_file( $copy );
			}
		}
		if ( is_wp_error( $res ) ) {
			$tally['failed'][] = "{$label}: {$ref}: " . $res->get_error_message();
		} elseif ( 'reused' === $res['status'] ) {
			++$tally['reused'];
		} else {
			++$tally['uploaded'];
		}
	}

	/**
	 * The file for an image path in the Markdown: relative to the Markdown file, then relative to
	 * the root, then with different letter case. Same order as matchImage() in src-js/paths.js.
	 *
	 * @param array<string,string> $files Image path => file on disk.
	 */
	public static function match( string $ref, string $md_path, array $files ): ?string {
		$key = ImageRefs::normalize( $ref );
		if ( '' === $key ) {
			return null;
		}
		$candidates = array_filter( array( LinkRefs::resolve( $md_path, $key ), $key ) );
		foreach ( $candidates as $candidate ) {
			if ( isset( $files[ $candidate ] ) ) {
				return $files[ $candidate ];
			}
		}
		$lower = array_map( 'strtolower', $candidates );
		foreach ( $files as $path => $file ) {
			if ( in_array( strtolower( $path ), $lower, true ) ) {
				return $file;
			}
		}
		return null;
	}

	/**
	 * An archive whose files are all inside one folder: that folder is the project.
	 *
	 * @param array{root:string,prefix:string,markdowns:array<string,string>,images:array<string,string>} $scan Scan.
	 * @return array{root:string,prefix:string,markdowns:array<string,string>,images:array<string,string>}
	 */
	private static function strip_top_folder( array $scan ): array {
		$all = array_merge( array_keys( $scan['markdowns'] ), array_keys( $scan['images'] ) );
		if ( ! $all || ! str_contains( $all[0], '/' ) ) {
			return $scan;
		}
		$top    = explode( '/', $all[0] )[0];
		$prefix = $top . '/';
		foreach ( $all as $path ) {
			if ( ! str_starts_with( $path, $prefix ) ) {
				return $scan;
			}
		}
		$cut = static function ( array $map ) use ( $prefix ): array {
			$out = array();
			foreach ( $map as $path => $file ) {
				$out[ substr( $path, strlen( $prefix ) ) ] = $file;
			}
			return $out;
		};
		return array(
			'root'      => $scan['root'] . '/' . $top,
			'prefix'    => $top,
			'markdowns' => $cut( $scan['markdowns'] ),
			'images'    => $cut( $scan['images'] ),
		);
	}

	/** @return string|\WP_Error The folder the archive was unpacked into. */
	private function extract( string $archive ) {
		if ( ! class_exists( \ZipArchive::class ) ) {
			return new \WP_Error( 'ppmd_no_zip', __( 'PHP cannot open ZIP files on this server (the zip extension is missing).', 'purpleplatypus-markdown-importer' ) );
		}
		$zip = new \ZipArchive();
		if ( true !== $zip->open( $archive ) ) {
			return new \WP_Error( 'ppmd_bad_zip', __( 'The archive could not be opened.', 'purpleplatypus-markdown-importer' ) );
		}
		$this->tmp = trailingslashit( get_temp_dir() ) . 'ppmd-' . wp_generate_password( 12, false );
		wp_mkdir_p( $this->tmp );
		$count = $zip->count();
		for ( $i = 0; $i < $count; $i++ ) {
			$name = (string) $zip->getNameIndex( $i );
			$name = str_replace( '\\', '/', $name );
			// Only plain relative paths, so nothing is written outside the folder.
			if ( str_ends_with( $name, '/' ) || str_starts_with( $name, '/' ) || in_array( '..', explode( '/', $name ), true )
				|| ( 1 !== preg_match( self::MD_EXT, $name ) && 1 !== preg_match( self::IMAGE_EXT, $name ) ) ) {
				continue;
			}
			$target = $this->tmp . '/' . $name;
			wp_mkdir_p( dirname( $target ) );
			$in = $zip->getStream( $name );
			if ( false === $in ) {
				continue;
			}
			file_put_contents( $target, $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		$zip->close();
		return $this->tmp;
	}

	private static function remove_tree( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$items = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $items as $item ) {
			if ( $item->isDir() ) {
				rmdir( $item->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			} else {
				wp_delete_file( $item->getPathname() );
			}
		}
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}
}
