<?php
declare(strict_types=1);

namespace PPMD\Markdown\Renderer;

use PPMD\Markdown\Node\Callout;
use PPMD\Vendor\League\CommonMark\Node\Node;
use PPMD\Vendor\League\CommonMark\Renderer\ChildNodeRendererInterface;
use PPMD\Vendor\League\CommonMark\Renderer\NodeRendererInterface;
use PPMD\Vendor\League\CommonMark\Util\HtmlElement;

final class CalloutRenderer implements NodeRendererInterface {

	public function render( Node $node, ChildNodeRendererInterface $childRenderer ) {
		Callout::assertInstanceOf( $node );
		$title = ucfirst( $node->type );
		return new HtmlElement(
			'div',
			array( 'class' => 'callout callout-' . $node->type ),
			"\n" . new HtmlElement( 'p', array( 'class' => 'callout-title' ), $title ) . "\n"
				. $childRenderer->renderNodes( $node->children() ) . "\n"
		);
	}
}
