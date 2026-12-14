<?php
declare(strict_types=1);

namespace PPMD\Markdown\Node;

use PPMD\Vendor\League\CommonMark\Node\Block\AbstractBlock;

/** GitHub-style alert: > [!NOTE] */
final class Callout extends AbstractBlock {

	public function __construct( public readonly string $type ) {
		parent::__construct();
	}
}
