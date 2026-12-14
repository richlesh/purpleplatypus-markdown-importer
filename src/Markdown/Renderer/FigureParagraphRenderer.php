<?php
/**
 * Paragraph renderer. A paragraph holding only a captioned image becomes <figure>/<figcaption>;
 * two or more images side by side become <div class="figure-row"> with one figure each.
 * Everything else is rendered by CommonMark's own paragraph renderer.
 *
 * Mirrors FigureNodeRenderer and ImageCaptions in PurplePlatypus.
 *
 * @package PPMD
 */

declare(strict_types=1);

namespace PPMD\Markdown\Renderer;

use PPMD\Markdown\RenderContext;
use PPMD\Vendor\League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use PPMD\Vendor\League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use PPMD\Vendor\League\CommonMark\Extension\Footnote\Node\FootnoteRef;
use PPMD\Vendor\League\CommonMark\Node\Block\Paragraph;
use PPMD\Vendor\League\CommonMark\Node\Inline\Newline;
use PPMD\Vendor\League\CommonMark\Node\Inline\Text;
use PPMD\Vendor\League\CommonMark\Node\Node;
use PPMD\Vendor\League\CommonMark\Renderer\Block\ParagraphRenderer;
use PPMD\Vendor\League\CommonMark\Renderer\ChildNodeRendererInterface;
use PPMD\Vendor\League\CommonMark\Renderer\NodeRendererInterface;
use PPMD\Vendor\League\CommonMark\Util\HtmlElement;

final class FigureParagraphRenderer implements NodeRendererInterface {

	private ParagraphRenderer $fallback;

	public function __construct( private readonly RenderContext $ctx ) {
		$this->fallback = new ParagraphRenderer();
	}

	public function render( Node $node, ChildNodeRendererInterface $childRenderer ) {
		Paragraph::assertInstanceOf( $node );

		$row = $this->rowItems( $node );
		if ( null !== $row ) {
			$figures = '';
			foreach ( $row as $item ) {
				$image   = $this->imageOf( $item );
				$width   = trim( (string) ( $image->data->get( 'attributes/width', '' ) ) );
				$caption = $this->showCaption( $image );
				$attrs   = array();
				if ( 1 === preg_match( '/^\d{1,3}(\.\d+)?%$/', $width ) ) {
					// The percentage sizes the figure within the row, and the image fills its figure.
					// Putting it on both would make a 40% image 40% of 40%.
					$attrs = array( 'style' => 'flex-basis: ' . $width );
					$image->data->set( 'attributes/width', '100%' );
				}
				$inner = $childRenderer->renderNodes( array( $item ) );
				if ( $caption ) {
					$inner .= $this->caption( $image, $childRenderer );
				}
				$figures .= new HtmlElement( 'figure', $attrs, $inner );
			}
			return new HtmlElement( 'div', array( 'class' => 'figure-row' ), "\n" . $figures . "\n" );
		}

		$image = $this->soleImage( $node );
		if ( null !== $image && $this->showCaption( $image ) ) {
			$inner = $childRenderer->renderNodes( $node->children() ) . $this->caption( $image, $childRenderer );
			return new HtmlElement( 'figure', array(), $inner );
		}

		return $this->fallback->render( $node, $childRenderer );
	}

	private function imageOf( Node $n ): ?Image {
		if ( $n instanceof Image ) {
			return $n;
		}
		if ( $n instanceof Link && $n->firstChild() instanceof Image && null === $n->firstChild()->next() ) {
			return $n->firstChild();
		}
		return null;
	}

	private function soleImage( Paragraph $p ): ?Image {
		$first = $p->firstChild();
		return ( null !== $first && null === $first->next() ) ? $this->imageOf( $first ) : null;
	}

	/** @return list<Node>|null */
	private function rowItems( Paragraph $p ): ?array {
		$items   = array();
		$caption = false;
		foreach ( $p->children() as $c ) {
			if ( $c instanceof Newline || ( $c instanceof Text && '' === trim( $c->getLiteral() ) ) ) {
				continue;
			}
			$image = $this->imageOf( $c );
			if ( null === $image ) {
				return null;
			}
			$items[] = $c;
			$caption = $caption || $this->showCaption( $image );
		}
		return ( count( $items ) >= 2 && $caption ) ? $items : null;
	}

	private function showCaption( Image $image ): bool {
		if ( '' === ImageRenderer::altText( $image ) ) {
			return false;
		}
		$w = $this->widthPx( $image );
		return $w < 0 || $w > RenderContext::CAPTION_MIN_WIDTH;
	}

	/** Display width in CSS px; -1 when unknown. A percentage counts as wide. */
	private function widthPx( Image $image ): float {
		$w = (string) $image->data->get( 'attributes/width', '' );
		if ( '' !== $w ) {
			if ( str_ends_with( trim( $w ), '%' ) ) {
				return PHP_FLOAT_MAX;
			}
			$px = self::lengthPx( $w );
			if ( $px > 0 ) {
				return $px;
			}
		}
		$res = $this->ctx->resolve( $image->getUrl() );
		$nw  = (float) ( $res['width'] ?? 0 );
		$nh  = (float) ( $res['height'] ?? 0 );
		$h   = (string) $image->data->get( 'attributes/height', '' );
		if ( '' !== $h && $nw > 0 && $nh > 0 ) {
			$hpx = self::lengthPx( $h );
			if ( $hpx > 0 ) {
				return $hpx * $nw / $nh;
			}
		}
		return $nw > 0 ? $nw : -1;
	}

	/** "200", "200px", "2in", "5cm", "100pt" to CSS px; -1 if unparseable. */
	public static function lengthPx( string $value ): float {
		$v    = strtolower( trim( $value ) );
		$mult = 1.0;
		foreach ( array(
			'px' => 1.0,
			'in' => 96.0,
			'cm' => 96 / 2.54,
			'mm' => 96 / 25.4,
			'pt' => 96 / 72,
		) as $unit => $m ) {
			if ( str_ends_with( $v, $unit ) ) {
				$v    = substr( $v, 0, -2 );
				$mult = $m;
				break;
			}
		}
		$v = trim( $v );
		return ( is_numeric( $v ) && (float) $v > 0 ) ? (float) $v * $mult : -1;
	}

	/** <figcaption> from the alt text: <br> starts a new line, [^1] becomes a footnote link. */
	private function caption( Image $image, ChildNodeRendererInterface $childRenderer ): HtmlElement {
		$lines = array();
		$line  = array();
		foreach ( $image->children() as $c ) {
			if ( ImageRenderer::isBreak( $c ) ) {
				$lines[] = $line;
				$line    = array();
			} elseif ( $c instanceof Text || $c instanceof FootnoteRef ) {
				$line[] = $c;
			}
		}
		$lines[] = $line;

		$html = array();
		foreach ( $lines as $nodes ) {
			$blank = true;
			foreach ( $nodes as $n ) {
				$blank = $blank && $n instanceof Text && '' === trim( $n->getLiteral() );
			}
			if ( $blank ) {
				continue;
			}
			$s    = '';
			$last = count( $nodes ) - 1;
			foreach ( $nodes as $i => $n ) {
				if ( $n instanceof Text ) {
					$t  = $n->getLiteral();
					$t  = 0 === $i ? ltrim( $t ) : $t;
					$t  = $i === $last ? rtrim( $t ) : $t;
					$s .= htmlspecialchars( $t, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8' );
				} else {
					$s .= $childRenderer->renderNodes( array( $n ) );
				}
			}
			$html[] = $s;
		}
		return new HtmlElement( 'figcaption', array(), implode( '<br />', $html ) );
	}
}
