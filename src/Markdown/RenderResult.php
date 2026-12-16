<?php
declare(strict_types=1);

namespace PPMD\Markdown;

final class RenderResult {

	/**
	 * @param string                                                  $html        Rendered HTML (not yet filtered by WordPress).
	 * @param array<string,bool>                                      $features    Keys: math, mermaid, code.
	 * @param array<string,mixed>                                     $front_matter Parsed YAML front matter, or empty.
	 * @param list<string>                                            $image_refs   Image URLs as written in the Markdown.
	 * @param string                                                  $title       Text of the first level-1 heading, or ''.
	 * @param bool                                                    $title_dropped Whether that heading was left out because it repeats the post title.
	 * @param list<array{ref:string,resolved:bool,id:int,url:string}> $links Links to other Markdown files.
	 */
	public function __construct(
		public readonly string $html,
		public readonly array $features,
		public readonly array $front_matter,
		public readonly array $image_refs,
		public readonly string $title = '',
		public readonly bool $title_dropped = false,
		public readonly array $links = array()
	) {}
}
