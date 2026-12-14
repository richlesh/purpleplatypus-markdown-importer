<?php
/**
 * Emoji shortcode data (gemoji aliases plus GitHub's image-only emoji).
 *
 * @package PPMD
 */

declare(strict_types=1);

namespace PPMD\Markdown;

final class Emoji {

	/** @var array<string,string>|null shortcode => emoji character */
	private static ?array $unicode = null;

	/** @var array<string,string>|null shortcode => image URL */
	private static ?array $custom = null;

	/** Unicode emoji for a shortcode (no colons), or null. */
	public static function unicode( string $name ): ?string {
		self::load();
		return self::$unicode[ strtolower( $name ) ] ?? null;
	}

	/** Image URL for a GitHub image-only shortcode, or null. */
	public static function image( string $name ): ?string {
		self::load();
		return self::$custom[ strtolower( $name ) ] ?? null;
	}

	private static function load(): void {
		if ( null !== self::$unicode ) {
			return;
		}
		$dir           = dirname( __DIR__, 2 ) . '/data/';
		self::$unicode = self::read( $dir . 'emoji.json' );
		self::$custom  = self::read( $dir . 'github-emoji.json' );
		// Names that exist as Unicode emoji win over the image version.
		self::$custom = array_diff_key( self::$custom, self::$unicode );
	}

	/** @return array<string,string> */
	private static function read( string $file ): array {
		$json = is_readable( $file ) ? file_get_contents( $file ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- bundled local file, no WordPress needed.
		$data = false === $json ? null : json_decode( $json, true );
		if ( ! is_array( $data ) ) {
			return array();
		}
		$out = array();
		foreach ( $data as $k => $v ) {
			if ( is_string( $v ) ) {
				$out[ strtolower( (string) $k ) ] = $v;
			}
		}
		return $out;
	}
}
