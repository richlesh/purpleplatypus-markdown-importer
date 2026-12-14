<?php
/**
 * Maps image paths written in a post's Markdown to the Media Library copies made at import.
 *
 * @package PPMD
 */

declare(strict_types=1);

namespace PPMD;

use PPMD\Support\ImageRefs;

final class ImageResolver {

	/**
	 * @param array<string,array{id:int,width?:int,height?:int}> $map Normalised path => image info.
	 * @return callable(string):?array{url:string,width?:int,height?:int,srcset?:string,sizes?:string}
	 */
	public static function from_map( array $map ): callable {
		return static function ( string $src ) use ( $map ): ?array {
			$info = $map[ ImageRefs::normalize( $src ) ] ?? null;
			if ( ! $info || empty( $info['id'] ) ) {
				return null;
			}
			$id  = (int) $info['id'];
			$url = wp_get_attachment_url( $id );
			if ( ! $url ) {
				return null;
			}
			$out = array( 'url' => $url );
			if ( ! empty( $info['width'] ) && ! empty( $info['height'] ) ) {
				$out['width']  = (int) $info['width'];
				$out['height'] = (int) $info['height'];
			}
			if ( 'image/svg+xml' !== get_post_mime_type( $id ) ) {
				$srcset = wp_get_attachment_image_srcset( $id, 'full' );
				if ( $srcset ) {
					$out['srcset'] = $srcset;
				}
			}
			return $out;
		};
	}

	/** @return callable(string):?array{url:string,width?:int,height?:int,srcset?:string,sizes?:string} */
	public static function for_post( int $post_id ): callable {
		$map = $post_id > 0 ? get_post_meta( $post_id, Meta::IMAGES, true ) : array();
		return self::from_map( is_array( $map ) ? $map : array() );
	}
}
