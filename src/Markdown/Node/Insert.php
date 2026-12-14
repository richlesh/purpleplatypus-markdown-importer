<?php
declare(strict_types=1);

namespace PPMD\Markdown\Node;

use PPMD\Vendor\League\CommonMark\Node\Inline\AbstractInline;

/** ++text++ (rendered as <ins>) */
final class Insert extends AbstractInline {}
