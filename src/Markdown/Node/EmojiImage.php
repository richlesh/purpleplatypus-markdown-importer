<?php
declare(strict_types=1);

namespace PPMD\Markdown\Node;

use PPMD\Vendor\League\CommonMark\Node\Inline\AbstractInline;

/** A GitHub image-only emoji such as :shipit:. */
final class EmojiImage extends AbstractInline {

	public function __construct( public readonly string $name, public readonly string $url ) {
		parent::__construct();
	}
}
