<?php
declare(strict_types=1);

namespace PPMD\Markdown\Renderer;

use PPMD\Vendor\League\CommonMark\Node\Node;
use PPMD\Vendor\League\CommonMark\Renderer\ChildNodeRendererInterface;
use PPMD\Vendor\League\CommonMark\Renderer\NodeRendererInterface;
use PPMD\Vendor\League\CommonMark\Util\HtmlElement;

/** Renders an inline node as <tag>children</tag>. */
final class TagRenderer implements NodeRendererInterface {

	public function __construct( private readonly string $tag ) {}

	public function render( Node $node, ChildNodeRendererInterface $childRenderer ) {
		return new HtmlElement( $this->tag, array(), $childRenderer->renderNodes( $node->children() ) );
	}
}
