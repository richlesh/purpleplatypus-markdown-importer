<?php
/**
 * HTML allowlist for generated Markdown output.
 *
 * @package PPMD
 */

declare(strict_types=1);

namespace PPMD\Support;

final class Kses {

	/** @return array<string,array<string,bool>> */
	public static function allowed_html(): array {
		$allowed = wp_kses_allowed_html( 'post' );

		$allowed['input']  = array(
			'type'     => true,
			'checked'  => true,
			'disabled' => true,
		);
		$allowed['figure'] = ( $allowed['figure'] ?? array() ) + array(
			'style' => true,
			'class' => true,
		);
		$allowed['img']    = ( $allowed['img'] ?? array() ) + array(
			'srcset'   => true,
			'sizes'    => true,
			'decoding' => true,
			'loading'  => true,
			'style'    => true,
			'class'    => true,
			'title'    => true,
		);
		foreach ( array( 'td', 'th', 'div', 'p', 'span', 'sup', 'sub', 'ins', 'a', 'ul', 'ol', 'li', 'pre', 'code' ) as $tag ) {
			$allowed[ $tag ] = ( $allowed[ $tag ] ?? array() ) + array(
				'class' => true,
				'id'    => true,
				'style' => true,
				'role'  => true,
			);
		}
		return $allowed;
	}

	public static function filter( string $html ): string {
		return wp_kses( $html, self::allowed_html() );
	}
}
