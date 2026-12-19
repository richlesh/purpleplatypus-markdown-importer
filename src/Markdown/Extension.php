<?php
/**
 * CommonMark extension that adds the PurplePlatypus syntax on top of GFM.
 *
 * @package PPMD
 */

declare(strict_types=1);

namespace PPMD\Markdown;

use PPMD\Markdown\Delimiter\PairProcessor;
use PPMD\Markdown\Node\Callout;
use PPMD\Markdown\Node\EmojiImage;
use PPMD\Markdown\Node\Insert;
use PPMD\Markdown\Node\Subscript;
use PPMD\Markdown\Node\Superscript;
use PPMD\Markdown\Parser\EmojiParser;
use PPMD\Markdown\Renderer\CalloutRenderer;
use PPMD\Markdown\Renderer\EmojiImageRenderer;
use PPMD\Markdown\Renderer\FigureParagraphRenderer;
use PPMD\Markdown\Renderer\ImageRenderer;
use PPMD\Markdown\Renderer\TagRenderer;
use PPMD\Vendor\League\CommonMark\Environment\EnvironmentBuilderInterface;
use PPMD\Vendor\League\CommonMark\Event\DocumentParsedEvent;
use PPMD\Vendor\League\CommonMark\Extension\CommonMark\Node\Block\BlockQuote;
use PPMD\Vendor\League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use PPMD\Vendor\League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use PPMD\Vendor\League\CommonMark\Extension\CommonMark\Node\Block\HtmlBlock;
use PPMD\Vendor\League\CommonMark\Extension\CommonMark\Node\Inline\HtmlInline;
use PPMD\Vendor\League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use PPMD\Support\LinkRefs;
use PPMD\Vendor\League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use PPMD\Vendor\League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use PPMD\Vendor\League\CommonMark\Extension\ExtensionInterface;
use PPMD\Vendor\League\CommonMark\Extension\Strikethrough\StrikethroughRenderer;
use PPMD\Vendor\League\CommonMark\Extension\Strikethrough\Strikethrough;
use PPMD\Vendor\League\CommonMark\Node\Block\Document;
use PPMD\Vendor\League\CommonMark\Node\Block\Paragraph;
use PPMD\Vendor\League\CommonMark\Node\Inline\Newline;
use PPMD\Vendor\League\CommonMark\Node\Inline\Text;

final class Extension implements ExtensionInterface {

	private const ALERTS = 'NOTE|TIP|IMPORTANT|WARNING|CAUTION';

	public function __construct( private readonly RenderContext $ctx ) {}

	public function register( EnvironmentBuilderInterface $environment ): void {
		$environment
			->addDelimiterProcessor( new PairProcessor( '~' ) )
			->addDelimiterProcessor( new PairProcessor( '^' ) )
			->addDelimiterProcessor( new PairProcessor( '+' ) )
			->addInlineParser( new EmojiParser(), 100 )
			->addRenderer( Strikethrough::class, new StrikethroughRenderer() )
			->addRenderer( Subscript::class, new TagRenderer( 'sub' ) )
			->addRenderer( Superscript::class, new TagRenderer( 'sup' ) )
			->addRenderer( Insert::class, new TagRenderer( 'ins' ) )
			->addRenderer( EmojiImage::class, new EmojiImageRenderer() )
			->addRenderer( Callout::class, new CalloutRenderer() )
			->addRenderer( Paragraph::class, new FigureParagraphRenderer( $this->ctx ), 10 )
			->addRenderer( Image::class, new ImageRenderer( $this->ctx ), 10 )
			->addEventListener( DocumentParsedEvent::class, array( $this, 'onDocumentParsed' ) );
	}

	public function onDocumentParsed( DocumentParsedEvent $event ): void {
		$document = $event->getDocument();
		$images   = array();
		$headings = array();
		$quotes   = array();
		$links    = array();
		$raw      = array();

		foreach ( $document->iterator() as $node ) {
			if ( $node instanceof Image ) {
				$images[] = $node;
			} elseif ( $node instanceof Link ) {
				$links[] = $node;
			} elseif ( $node instanceof HtmlBlock || $node instanceof HtmlInline ) {
				$raw[] = $node;
			} elseif ( $node instanceof Heading ) {
				$headings[] = $node;
			} elseif ( $node instanceof BlockQuote ) {
				$quotes[] = $node;
			} elseif ( $node instanceof FencedCode ) {
				$lang = strtolower( $node->getInfoWords()[0] ?? '' );
				if ( 'mermaid' === $lang ) {
					$this->ctx->mermaid = true;
				} elseif ( '' !== $lang ) {
					$this->ctx->code = true;
				}
			}
		}

		foreach ( $images as $image ) {
			$this->applyImageAttributes( $image );
			$url = $image->getUrl();
			if ( '' !== $url && ! in_array( $url, $this->ctx->image_refs, true ) ) {
				$this->ctx->image_refs[] = $url;
			}
		}
		foreach ( $links as $link ) {
			$this->resolveLink( $link );
		}
		if ( $this->ctx->allow_html ) {
			foreach ( $raw as $node ) {
				$node->setLiteral( $this->rewriteRawHtml( $node->getLiteral() ) );
			}
		}
		foreach ( $quotes as $quote ) {
			$this->convertAlert( $quote );
		}
		$this->assignHeadingIds( $headings );
		$this->dropRepeatedTitle( $document );
	}

	/**
	 * A relative link to another Markdown file points at the page made from that file, when there
	 * is one. Otherwise it stays as written and is listed as unresolved.
	 */
	private function resolveLink( Link $link ): void {
		$url = $this->linkTarget( $link->getUrl() );
		if ( null !== $url ) {
			$link->setUrl( $url );
		}
	}

	/** The address a document link points at, or null when it is not one or matches no post. */
	private function linkTarget( string $href ): ?string {
		if ( ! LinkRefs::is_doc_link( $href ) ) {
			return null;
		}
		if ( ! isset( $this->ctx->links[ $href ] ) ) {
			$hit                       = $this->ctx->resolve_link( $href );
			$this->ctx->links[ $href ] = array(
				'ref'      => $href,
				'resolved' => null !== $hit,
				'id'       => (int) ( $hit['id'] ?? 0 ),
				'url'      => (string) ( $hit['url'] ?? '' ),
			);
		}
		return $this->ctx->links[ $href ]['resolved'] ? $this->ctx->links[ $href ]['url'] : null;
	}

	/**
	 * In raw HTML, the href of an <a> that points at another Markdown file and the src of an <img>
	 * are mapped the same way as Markdown links and images. Values that match nothing stay as written.
	 */
	private function rewriteRawHtml( string $html ): string {
		if ( ! str_contains( $html, '<' ) ) {
			return $html;
		}
		return (string) preg_replace_callback(
			'/<(a|img)(\s[^<>]*)?>/i',
			function ( array $m ): string {
				$is_link = 'a' === strtolower( $m[1] );
				$attr    = $is_link ? 'href' : 'src';
				$pattern = '/(\s' . $attr . '\s*=\s*)(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/i';
				return (string) preg_replace_callback(
					$pattern,
					function ( array $a ) use ( $is_link ): string {
						$raw   = $a[2] ?? '';
						$raw   = '' !== $raw ? $raw : ( $a[3] ?? '' );
						$raw   = '' !== $raw ? $raw : ( $a[4] ?? '' );
						$value = html_entity_decode( $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
						$url   = $is_link ? $this->linkTarget( $value ) : $this->imageTarget( $value );
						if ( null === $url ) {
							return $a[0];
						}
						return $a[1] . '"' . htmlspecialchars( $url, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) . '"';
					},
					$m[0],
					1
				);
			},
			$html
		);
	}

	/** The address of the uploaded copy of a relative image, or null. The image is also listed for upload. */
	private function imageTarget( string $src ): ?string {
		$src = trim( $src );
		if ( '' === $src || '/' === $src[0] || '\\' === $src[0] || 1 === preg_match( '#^[a-z][a-z0-9+.-]*:#i', $src ) ) {
			return null;
		}
		if ( ! in_array( $src, $this->ctx->image_refs, true ) ) {
			$this->ctx->image_refs[] = $src;
		}
		$res = $this->ctx->resolve( $src );
		return $res['url'] ?? null;
	}

	/** Text of a heading as commonmark-java reads it for ids: text and code literals joined. */
	private static function headingText( Heading $heading ): string {
		$text = '';
		foreach ( $heading->iterator() as $n ) {
			if ( $n instanceof Text || $n instanceof Code ) {
				$text .= $n->getLiteral();
			}
		}
		return $text;
	}

	private static function sameText( string $a, string $b ): bool {
		$norm = static fn( string $s ): string => mb_strtolower( trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( $s, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ), 'UTF-8' );
		return '' !== $norm( $a ) && $norm( $a ) === $norm( $b );
	}

	/**
	 * Leave out a level-1 heading that starts the document and repeats the post title, because the
	 * theme already shows the title. Ids are assigned first, so other headings keep the ids they
	 * would have had with the heading present and links such as #title-1 still work.
	 */
	private function dropRepeatedTitle( Document $document ): void {
		$first = $document->firstChild();
		if ( '' !== $this->ctx->drop_title && $first instanceof Heading && 1 === $first->getLevel() && self::sameText( self::headingText( $first ), $this->ctx->drop_title ) ) {
			$first->detach();
			$this->ctx->title_dropped = true;
		}
	}

	/** ![alt](img.png){width=32% height=100} */
	private function applyImageAttributes( Image $image ): void {
		$next = $image->next();
		if ( ! $next instanceof Text || 1 !== preg_match( '/^\{([^{}\n]*)\}/', $next->getLiteral(), $m ) ) {
			return;
		}
		$attrs = self::parseAttributes( $m[1] );
		if ( null === $attrs ) {
			return;
		}
		foreach ( $attrs as $k => $v ) {
			$image->data->set( 'attributes/' . $k, $v );
		}
		$rest = substr( $next->getLiteral(), strlen( $m[0] ) );
		if ( '' === $rest ) {
			$next->detach();
		} else {
			$next->setLiteral( $rest );
		}
	}

	/** @return array<string,string>|null null when the braces are not an attribute list */
	private static function parseAttributes( string $body ): ?array {
		$out  = array();
		$rest = preg_replace_callback(
			'/(?:(\w+)=("[^"]*"|\'[^\']*\'|[^\s"\']+))|\.([A-Za-z][\w-]*)/',
			static function ( array $m ) use ( &$out ): string {
				if ( isset( $m[3] ) && '' !== $m[3] ) {
					$out['class'] = trim( ( $out['class'] ?? '' ) . ' ' . $m[3] );
				} else {
					$out[ strtolower( $m[1] ) ] = trim( $m[2], '"\'' );
				}
				return '';
			},
			$body
		);
		if ( null === $rest || '' !== trim( $rest ) || ! $out ) {
			return null;
		}
		$clean = array();
		foreach ( $out as $k => $v ) {
			if ( ( 'width' === $k || 'height' === $k ) && 1 === preg_match( '/^\d+(\.\d+)?(px|%|in|cm|mm|pt)?$/i', $v ) ) {
				$clean[ $k ] = $v;
			} elseif ( 'class' === $k && 1 === preg_match( '/^[\w -]+$/', $v ) ) {
				$clean[ $k ] = $v;
			} else {
				return null;
			}
		}
		return $clean;
	}

	/** > [!NOTE] ... becomes a Callout block. */
	private function convertAlert( BlockQuote $quote ): void {
		$para = $quote->firstChild();
		if ( ! $para instanceof Paragraph ) {
			return;
		}
		$first = $para->firstChild();
		if ( ! $first instanceof Text || 1 !== preg_match( '/^\[!(' . self::ALERTS . ')\][ \t]*/i', $first->getLiteral(), $m ) ) {
			return;
		}
		$rest = substr( $first->getLiteral(), strlen( $m[0] ) );
		if ( '' === $rest ) {
			$after = $first->next();
			$first->detach();
			if ( $after instanceof Newline ) {
				$after->detach();
			}
		} else {
			$first->setLiteral( $rest );
		}
		$callout = new Callout( strtolower( $m[1] ) );
		$callout->detachChildren();
		$children = array();
		foreach ( $quote->children() as $c ) {
			$children[] = $c;
		}
		foreach ( $children as $c ) {
			if ( $c === $para && ! $para->hasChildren() ) {
				continue;
			}
			$callout->appendChild( $c );
		}
		$quote->replaceWith( $callout );
	}

	/**
	 * Heading ids as commonmark-java's HeadingAnchorExtension makes them, so links such as
	 * [x](#15-github-flavored-markdown-extensions) keep working: text and code literals joined,
	 * lower-cased, spaces to hyphens, then only word characters and hyphens kept. Repeats get -1, -2.
	 *
	 * @param list<Heading> $headings
	 */
	private function assignHeadingIds( array $headings ): void {
		$seen = array();
		foreach ( $headings as $h ) {
			$text = self::headingText( $h );
			if ( '' === $this->ctx->title && 1 === $h->getLevel() && '' !== trim( $text ) ) {
				$this->ctx->title = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
			}
			$norm = str_replace( ' ', '-', mb_strtolower( trim( $text ), 'UTF-8' ) );
			preg_match_all( '/[\p{L}\p{N}\p{M}_\-]+/u', $norm, $parts );
			$norm = implode( '', $parts[0] );
			if ( '' === $norm ) {
				$norm = 'id';
			}
			$count         = $seen[ $norm ] ?? 0;
			$id            = 0 === $count ? $norm : $norm . '-' . $count;
			$seen[ $norm ] = $count + 1;
			$h->data->set( 'attributes/id', $id );
		}
	}
}
