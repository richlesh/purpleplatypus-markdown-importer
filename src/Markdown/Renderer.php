<?php
/**
 * Markdown to HTML for PurplePlatypus-flavoured Markdown. No WordPress dependencies.
 *
 * @package PPMD
 */

declare(strict_types=1);

namespace PPMD\Markdown;

use PPMD\Vendor\League\CommonMark\Environment\Environment;
use PPMD\Vendor\League\CommonMark\Extension\Autolink\AutolinkExtension;
use PPMD\Vendor\League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use PPMD\Vendor\League\CommonMark\Extension\Footnote\FootnoteExtension;
use PPMD\Vendor\League\CommonMark\Extension\FrontMatter\Data\SymfonyYamlFrontMatterParser;
use PPMD\Vendor\League\CommonMark\Extension\FrontMatter\FrontMatterParser;
use PPMD\Vendor\League\CommonMark\Extension\Table\TableExtension;
use PPMD\Vendor\League\CommonMark\Extension\TaskList\TaskListExtension;
use PPMD\Vendor\League\CommonMark\MarkdownConverter;

final class Renderer {

	/** Bump when the HTML produced for the same Markdown changes, so stored posts get re-rendered. */
	public const VERSION = 3;

	/** Front matter keys that name the featured image, in order of preference. */
	public const FEATURED_KEYS = array( 'featured_image', 'image' );

	/** The featured image path written in the front matter, or ''. */
	public static function featured_ref( array $front ): string {
		foreach ( self::FEATURED_KEYS as $key ) {
			$value = $front[ $key ] ?? null;
			if ( is_string( $value ) && '' !== trim( $value ) && 1 !== preg_match( '/[\x00-\x1f\x7f]/', trim( $value ) ) ) {
				return trim( $value );
			}
		}
		return '';
	}

	/**
	 * @param array{allow_html?:bool,resolver?:?callable,footnote_prefix?:string,drop_title?:string} $options
	 *        allow_html: pass raw HTML through (only for users who may post unfiltered HTML).
	 *        resolver:   see RenderContext.
	 *        link_resolver: see RenderContext.
	 */
	public function render( string $markdown, array $options = array() ): RenderResult {
		// Strip a UTF-8 byte order mark.
		if ( str_starts_with( $markdown, "\xEF\xBB\xBF" ) ) {
			$markdown = substr( $markdown, 3 );
		}

		$front = array();
		try {
			$parsed = ( new FrontMatterParser( new SymfonyYamlFrontMatterParser() ) )->parse( $markdown );
			$data   = $parsed->getFrontMatter();
			if ( is_array( $data ) ) {
				$front    = $data;
				$markdown = $parsed->getContent();
			}
		} catch ( \Throwable $e ) {
			// Invalid YAML: treat the block as ordinary Markdown.
			$front = array();
		}

		$math = new MathProtector();
		$text = $this->fixLinkSpaces( $math->protect( $markdown ) );

		$ctx             = new RenderContext( $options['resolver'] ?? null, $options['link_resolver'] ?? null );
		$ctx->allow_html = ! empty( $options['allow_html'] );
		$ctx->drop_title = (string) ( $options['drop_title'] ?? '' );
		$env             = new Environment(
			array(
				'html_input'              => ! empty( $options['allow_html'] ) ? 'allow' : 'strip',
				'allow_unsafe_links'      => false,
				'max_nesting_level'       => 100,
				'max_delimiters_per_line' => 1000,
				'table'                   => array(
					'alignment_attributes' => array(
						'left'   => array( 'style' => 'text-align: left' ),
						'center' => array( 'style' => 'text-align: center' ),
						'right'  => array( 'style' => 'text-align: right' ),
					),
				),
				'footnote'                => array(
					'ref_id_prefix'      => ( $options['footnote_prefix'] ?? '' ) . 'fnref:',
					'footnote_id_prefix' => ( $options['footnote_prefix'] ?? '' ) . 'fn:',
				),
			)
		);
		$env->addExtension( new CommonMarkCoreExtension() );
		$env->addExtension( new TableExtension() );
		$env->addExtension( new TaskListExtension() );
		$env->addExtension( new AutolinkExtension() );
		$env->addExtension( new FootnoteExtension() );
		$env->addExtension( new Extension( $ctx ) );

		$html = trim( (string) ( new MarkdownConverter( $env ) )->convert( $text ) );
		$html = $math->restore( $html );

		// The featured image is uploaded with the images of the page, from the same folder.
		$featured = self::featured_ref( $front );
		if ( '' !== $featured && ! in_array( $featured, $ctx->image_refs, true ) ) {
			$ctx->image_refs[] = $featured;
		}

		return new RenderResult(
			$html,
			array(
				'math'    => $math->count() > 0,
				'mermaid' => $ctx->mermaid,
				'code'    => $ctx->code,
			),
			$front,
			$ctx->image_refs,
			$ctx->title,
			$ctx->title_dropped,
			array_values( $ctx->links )
		);
	}

	/**
	 * Spaces in link and image URLs (a.png in "my pics/a b.png") become %20, as PurplePlatypus does.
	 * Links with a title, or written as <url>, are left alone.
	 */
	private function fixLinkSpaces( string $markdown ): string {
		if ( ! str_contains( $markdown, '](' ) ) {
			return $markdown;
		}
		$protector = new MathProtector();
		return $protector->mapOutsideFences(
			$markdown,
			static function ( string $text ): string {
				return (string) preg_replace_callback(
					'/(!?\[[^\]\n]*\]\()([^)\n]+)(\))/u',
					static function ( array $m ): string {
						$url = $m[2];
						if ( ! str_contains( $url, ' ' ) || preg_match( '#^\s*(https?://|<)#i', $url ) || preg_match( '/["\']/', $url ) ) {
							return $m[0];
						}
						return $m[1] . str_replace( ' ', '%20', trim( $url ) ) . $m[3];
					},
					$text
				);
			}
		);
	}
}
