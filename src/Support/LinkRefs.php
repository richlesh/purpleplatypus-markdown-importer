<?php
/**
 * Helpers for links from one Markdown document to another. Must stay in step with src-js/paths.js.
 *
 * @package PPMD
 */

declare(strict_types=1);

namespace PPMD\Support;

final class LinkRefs {

	/**
	 * Whether a link as written in the Markdown points at another Markdown file by a relative
	 * path, such as other.md, ../docs/other.md#part or sub/other.markdown?x=1.
	 */
	public static function is_doc_link( string $href ): bool {
		$href = trim( $href );
		if ( '' === $href || '#' === $href[0] || '/' === $href[0] || '\\' === $href[0] ) {
			return false;
		}
		if ( 1 === preg_match( '#^[a-z][a-z0-9+.-]*:#i', $href ) ) {
			return false;
		}
		$path = (string) preg_replace( '/[?#].*$/', '', $href );
		return 1 === preg_match( '/\.(md|markdown|txt)$/i', rawurldecode( $path ) );
	}

	/**
	 * The part of a link that follows the path: "?query#fragment", or ''.
	 */
	public static function suffix( string $href ): string {
		return 1 === preg_match( '/[?#].*$/s', $href, $m ) ? $m[0] : '';
	}

	/**
	 * Key for a link, used to store the user's choice for it: the path as written, URL-decoded,
	 * with forward slashes and without query or fragment.
	 */
	public static function key( string $href ): string {
		$path = (string) preg_replace( '/[?#].*$/s', '', trim( $href ) );
		return str_replace( '\\', '/', rawurldecode( $path ) );
	}

	/**
	 * Path of the document a link points at, relative to the root of the import.
	 *
	 * @param string $from Path of the document that holds the link, such as "docs/a.md".
	 * @param string $href Link as written.
	 * @return string The path, or '' when the link climbs out of the root.
	 */
	public static function resolve( string $from, string $href ): string {
		$from = str_replace( '\\', '/', $from );
		$out  = '' === $from || ! str_contains( $from, '/' ) ? array() : explode( '/', substr( $from, 0, (int) strrpos( $from, '/' ) ) );
		foreach ( explode( '/', self::key( $href ) ) as $part ) {
			if ( '' === $part || '.' === $part ) {
				continue;
			}
			if ( '..' === $part ) {
				if ( ! $out ) {
					return '';
				}
				array_pop( $out );
			} else {
				$out[] = $part;
			}
		}
		return implode( '/', $out );
	}
}
