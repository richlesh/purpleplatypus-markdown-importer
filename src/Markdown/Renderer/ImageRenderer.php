<?php
/**
 * Image renderer: swaps in the resolved (uploaded) URL and size, and builds the alt attribute the
 * way PurplePlatypus does (text only, with <br> becoming a space).
 *
 * @package PPMD
 */

declare(strict_types=1);

namespace PPMD\Markdown\Renderer;

use PPMD\Markdown\RenderContext;
use PPMD\Vendor\League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use PPMD\Vendor\League\CommonMark\Node\Inline\Text;
use PPMD\Vendor\League\CommonMark\Node\Node;
use PPMD\Vendor\League\CommonMark\Node\NodeIterator;
use PPMD\Vendor\League\CommonMark\Extension\CommonMark\Node\Inline\HtmlInline;
use PPMD\Vendor\League\CommonMark\Renderer\ChildNodeRendererInterface;
use PPMD\Vendor\League\CommonMark\Renderer\NodeRendererInterface;
use PPMD\Vendor\League\CommonMark\Util\HtmlElement;
use PPMD\Vendor\League\CommonMark\Util\RegexHelper;

final class ImageRenderer implements NodeRendererInterface {

	public function __construct( private readonly RenderContext $ctx ) {}

	public function render( Node $node, ChildNodeRendererInterface $childRenderer ) {
		Image::assertInstanceOf( $node );

		$attrs = $node->data->get( 'attributes' );
		$url   = $node->getUrl();
		// A height the author set, such as {height=14}, and no width.
		$height_only = isset( $attrs['height'] ) && ! isset( $attrs['width'] );

		if ( RegexHelper::isLinkPotentiallyUnsafe( $url ) ) {
			$attrs['src'] = '';
		} else {
			$res          = $this->ctx->resolve( $url );
			$attrs['src'] = $res['url'] ?? $url;
			if ( $res && ! isset( $attrs['width'] ) && ! isset( $attrs['height'] ) ) {
				if ( isset( $res['width'], $res['height'] ) ) {
					$attrs['width']  = (string) $res['width'];
					$attrs['height'] = (string) $res['height'];
				}
				if ( ! empty( $res['srcset'] ) ) {
					$attrs['srcset'] = $res['srcset'];
					$attrs['sizes']  = $res['sizes'] ?? '(max-width: ' . ( $res['width'] ?? 1024 ) . 'px) 100vw, ' . ( $res['width'] ?? 1024 ) . 'px';
				}
			}
		}
		$attrs['alt'] = self::altText( $node );
		$title        = $node->getTitle();
		if ( null !== $title ) {
			$attrs['title'] = $title;
		}
		// HTML width/height attributes take whole pixels only; other units go into style.
		$style = array();
		foreach ( array( 'width', 'height' ) as $dim ) {
			if ( isset( $attrs[ $dim ] ) && 1 !== preg_match( '/^\d+$/', (string) $attrs[ $dim ] ) ) {
				$value = (string) $attrs[ $dim ];
				if ( 1 === preg_match( '/^\d+(\.\d+)?$/', $value ) ) {
					$value .= 'px';
				}
				$style[] = $dim . ': ' . $value;
				unset( $attrs[ $dim ] );
			}
		}
		// The stylesheet's "height: auto" (which keeps images in shape when they shrink) wins over
		// the height attribute, so a height without a width is set in the style as well. The
		// width then follows from the image's shape.
		if ( $height_only && isset( $attrs['height'] ) ) {
			$style[] = 'height: ' . $attrs['height'] . 'px';
		}
		if ( $style ) {
			$attrs['style'] = implode( '; ', $style );
		}
		$attrs['loading']  = 'lazy';
		$attrs['decoding'] = 'async';

		return new HtmlElement( 'img', $attrs, '', true );
	}

	/** Plain alt text of an image: text and code literals, with <br> as a space. */
	public static function altText( Image $image ): string {
		$out = '';
		foreach ( new NodeIterator( $image ) as $n ) {
			if ( $n === $image ) {
				continue;
			}
			if ( $n instanceof Text ) {
				$out .= $n->getLiteral();
			} elseif ( $n instanceof HtmlInline && self::isBreak( $n ) ) {
				$out .= ' ';
			} elseif ( $n instanceof \PPMD\Vendor\League\CommonMark\Node\Inline\Newline ) {
				$out .= ' ';
			} elseif ( $n instanceof \PPMD\Vendor\League\CommonMark\Extension\CommonMark\Node\Inline\Code ) {
				$out .= $n->getLiteral();
			}
		}
		return trim( (string) preg_replace( '/\s+/u', ' ', $out ) );
	}

	public static function isBreak( Node $n ): bool {
		return $n instanceof HtmlInline && 1 === preg_match( '#^<br\s*/?>$#i', trim( $n->getLiteral() ) );
	}
}
