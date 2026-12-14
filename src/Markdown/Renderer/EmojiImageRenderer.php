<?php
declare(strict_types=1);

namespace PPMD\Markdown\Renderer;

use PPMD\Markdown\Node\EmojiImage;
use PPMD\Vendor\League\CommonMark\Node\Node;
use PPMD\Vendor\League\CommonMark\Renderer\ChildNodeRendererInterface;
use PPMD\Vendor\League\CommonMark\Renderer\NodeRendererInterface;
use PPMD\Vendor\League\CommonMark\Util\HtmlElement;

final class EmojiImageRenderer implements NodeRendererInterface {

	public function render( Node $node, ChildNodeRendererInterface $childRenderer ) {
		EmojiImage::assertInstanceOf( $node );
		return new HtmlElement(
			'img',
			array(
				'class'  => 'emoji ppmd-emoji',
				'title'  => ':' . $node->name . ':',
				'alt'    => ':' . $node->name . ':',
				'src'    => $node->url,
				'height' => '20',
				'width'  => '20',
			),
			'',
			true
		);
	}
}
