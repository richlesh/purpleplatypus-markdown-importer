<?php
/**
 * Per-render state shared by the Markdown extension pieces.
 *
 * @package PPMD
 */

declare(strict_types=1);

namespace PPMD\Markdown;

final class RenderContext {

	/** Images wider than this (CSS px) get their alt text shown as a caption. */
	public const CAPTION_MIN_WIDTH = 128;

	/** @var list<string> image URLs as written in the Markdown, in document order, unique. */
	public array $image_refs = array();

	/** Post title: a leading level-1 heading with the same text is left out. Empty: keep it. */
	public string $drop_title = '';

	/** True when that heading was left out. */
	public bool $title_dropped = false;

	/** Text of the first level-1 heading. */
	public string $title = '';

	/**
	 * @var array<string,array{ref:string,resolved:bool,id:int,url:string}> Links to other Markdown
	 *      documents, by the link as written, in document order.
	 */
	public array $links = array();

	/** True when raw HTML is passed through, so its links and images are mapped too. */
	public bool $allow_html = false;

	public bool $mermaid = false;
	public bool $code    = false;

	/**
	 * @param (callable(string):?array{url:string,width?:int,height?:int,srcset?:string,sizes?:string})|null $resolver
	 *        Maps an image URL as written in the Markdown to the URL (and size) to emit, or null to leave it.
	 * @param (callable(string):?array{url:string,id:int})|null                                              $link_resolver
	 *        Maps a relative link to another Markdown file, as written, to the address of the page
	 *        made from it, or null when there is none.
	 */
	public function __construct( private readonly mixed $resolver = null, private readonly mixed $link_resolver = null ) {}

	/** @return array{url:string,id:int}|null */
	public function resolve_link( string $href ): ?array {
		return is_callable( $this->link_resolver ) ? ( $this->link_resolver )( $href ) : null;
	}

	/** @return array{url:string,width?:int,height?:int,srcset?:string,sizes?:string}|null */
	public function resolve( string $src ): ?array {
		return is_callable( $this->resolver ) ? ( $this->resolver )( $src ) : null;
	}
}
