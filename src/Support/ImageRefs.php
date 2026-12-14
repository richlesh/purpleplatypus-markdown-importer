<?php
/**
 * Image path helpers.
 *
 * @package PPMD
 */

declare(strict_types=1);

namespace PPMD\Support;

final class ImageRefs {

	/**
	 * Key for an image path as written in the Markdown: URL-decoded, forward slashes, no leading
	 * ./ or /, no query or fragment. Remote URLs keep their scheme and host.
	 */
	public static function normalize( string $ref ): string {
		$ref = trim( rawurldecode( $ref ) );
		$ref = str_replace( '\\', '/', $ref );
		if ( ! preg_match( '#^[a-z][a-z0-9+.-]*://#i', $ref ) ) {
			$ref = (string) preg_replace( '/[?#].*$/', '', $ref );
			$ref = (string) preg_replace( '#^(\./)+#', '', $ref );
			$ref = ltrim( $ref, '/' );
		}
		return $ref;
	}

	public static function is_remote( string $ref ): bool {
		return 1 === preg_match( '#^https?://#i', $ref );
	}
}
