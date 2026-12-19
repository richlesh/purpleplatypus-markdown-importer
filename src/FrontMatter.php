<?php
/**
 * Turns parsed front matter into the post fields it can fill.
 *
 * @package PPMD
 */

declare(strict_types=1);

namespace PPMD;

final class FrontMatter {

	/**
	 * @param array<string,mixed> $front Front matter from the Markdown.
	 * @param string              $h1    Text of the first level-1 heading, used as the title fallback.
	 * @return array{title?:string,slug?:string,excerpt?:string,date?:string,tags?:list<string>,categories?:list<string>,featured_image?:string,author?:string}
	 */
	public static function suggest( array $front, string $h1 = '' ): array {
		$out = array();

		$title = self::text( $front['title'] ?? '' );
		if ( '' === $title ) {
			$title = $h1;
		}
		if ( '' !== $title ) {
			$out['title'] = $title;
		}

		$slug = sanitize_title( self::text( $front['slug'] ?? '' ) );
		if ( '' === $slug && '' !== $title ) {
			$slug = sanitize_title( $title );
		}
		if ( '' !== $slug ) {
			$out['slug'] = $slug;
		}

		$excerpt = self::text( $front['description'] ?? ( $front['excerpt'] ?? '' ) );
		if ( '' !== $excerpt ) {
			$out['excerpt'] = $excerpt;
		}

		$date = self::date( $front['date'] ?? null );
		if ( null !== $date ) {
			$out['date'] = $date;
		}

		$tags = self::terms( $front['tags'] ?? ( $front['tag'] ?? array() ) );
		if ( $tags ) {
			$out['tags'] = $tags;
		}
		$cats = self::terms( $front['categories'] ?? ( $front['category'] ?? array() ) );
		if ( $cats ) {
			$out['categories'] = $cats;
		}
		$author = self::text( $front['author'] ?? '' );
		if ( '' !== $author ) {
			$out['author'] = $author;
		}
		$featured = Markdown\Renderer::featured_ref( $front );
		if ( '' !== $featured ) {
			$out['featured_image'] = $featured;
		}
		return $out;
	}

	private static function text( mixed $value ): string {
		return is_scalar( $value ) ? trim( sanitize_text_field( (string) $value ) ) : '';
	}

	/** Dates come back from YAML as timestamps (UTC) or strings. Returns an ISO local-time string. */
	private static function date( mixed $value ): ?string {
		if ( is_int( $value ) ) {
			return gmdate( 'Y-m-d\TH:i:s', $value );
		}
		if ( is_string( $value ) && '' !== trim( $value ) ) {
			$ts = strtotime( $value . ' UTC' );
			return false === $ts ? null : gmdate( 'Y-m-d\TH:i:s', $ts );
		}
		return null;
	}

	/** @return list<string> */
	private static function terms( mixed $value ): array {
		if ( is_string( $value ) ) {
			$value = explode( ',', $value );
		}
		if ( ! is_array( $value ) ) {
			return array();
		}
		$out = array();
		foreach ( $value as $v ) {
			$t = self::text( $v );
			if ( '' !== $t && ! in_array( $t, $out, true ) ) {
				$out[] = $t;
			}
		}
		return $out;
	}
}
