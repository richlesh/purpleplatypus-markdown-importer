<?php
/**
 * Expands the plain-text entities that some SVG editors declare in the DOCTYPE, and removes the
 * DOCTYPE, before the SVG is sanitized.
 *
 * Adobe Illustrator, for one, writes <!ENTITY ns_svg "http://www.w3.org/2000/svg"> and then
 * xmlns="&ns_svg;". The sanitizer does not expand entities (that is how XML entity attacks
 * work), so such a file has no SVG namespace for it and is rejected.
 *
 * Only internal general entities whose value is plain text are expanded: no markup, no other
 * entity references, no parameter or external entities. Because a value cannot refer to another
 * entity, nothing expands more than once. When anything else is declared, the SVG is returned
 * unchanged, and the sanitizer rejects it as before.
 *
 * @package PPMD
 */

declare(strict_types=1);

namespace PPMD\Support;

final class SvgEntities {

	private const MAX_ENTITIES = 100;
	private const MAX_VALUE    = 2048;

	public static function expand( string $svg ): string {
		if ( 1 !== preg_match( '/<!DOCTYPE\s+svg\b[^\[>]*\[(.*?)\]\s*>/is', $svg, $doctype, PREG_OFFSET_CAPTURE ) ) {
			return $svg;
		}
		$subset = $doctype[1][0];

		// Comments in the internal subset are allowed; everything else must be a plain entity.
		$rest = (string) preg_replace( '/<!--.*?-->/s', '', $subset );
		if ( false === preg_match_all( '/<!ENTITY\s+([A-Za-z_][\w.-]*)\s+(?:"([^"]*)"|\'([^\']*)\')\s*>/', $rest, $found, PREG_SET_ORDER ) ) {
			return $svg;
		}
		$left = trim( (string) preg_replace( '/<!ENTITY\s+([A-Za-z_][\w.-]*)\s+(?:"([^"]*)"|\'([^\']*)\')\s*>/', '', $rest ) );
		if ( '' !== $left || ! $found || count( $found ) > self::MAX_ENTITIES ) {
			return $svg;
		}

		$map = array();
		foreach ( $found as $entity ) {
			$value = '' !== ( $entity[2] ?? '' ) ? $entity[2] : ( $entity[3] ?? '' );
			if ( strlen( $value ) > self::MAX_VALUE || 1 === preg_match( '/[<&%]/', $value ) ) {
				return $svg;
			}
			// The first declaration of a name is the one that counts, as in XML.
			if ( ! isset( $map[ $entity[1] ] ) ) {
				$map[ $entity[1] ] = htmlspecialchars( $value, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
			}
		}

		$start = (int) $doctype[0][1];
		$end   = $start + strlen( $doctype[0][0] );
		$body  = substr( $svg, $end );
		$names = implode( '|', array_map( static fn( string $n ): string => preg_quote( $n, '/' ), array_keys( $map ) ) );
		$body  = (string) preg_replace_callback(
			'/&(' . $names . ');/',
			static fn( array $m ): string => $map[ $m[1] ],
			$body
		);

		$out = substr( $svg, 0, $start ) . $body;
		// A file of nothing but short references could still grow a lot.
		return strlen( $out ) > 4 * strlen( $svg ) + 65536 ? $svg : $out;
	}
}
