<?php
/**
 * Inline parser for :shortcode: emoji. Unknown shortcodes are left as literal text.
 *
 * @package PPMD
 */

declare(strict_types=1);

namespace PPMD\Markdown\Parser;

use PPMD\Markdown\Emoji;
use PPMD\Markdown\Node\EmojiImage;
use PPMD\Vendor\League\CommonMark\Node\Inline\Text;
use PPMD\Vendor\League\CommonMark\Parser\Inline\InlineParserInterface;
use PPMD\Vendor\League\CommonMark\Parser\Inline\InlineParserMatch;
use PPMD\Vendor\League\CommonMark\Parser\InlineParserContext;

final class EmojiParser implements InlineParserInterface {

	public function getMatchDefinition(): InlineParserMatch {
		return InlineParserMatch::join(
			InlineParserMatch::string( ':' ),
			InlineParserMatch::regex( '[A-Za-z0-9_+\-]+' ),
			InlineParserMatch::string( ':' )
		);
	}

	public function parse( InlineParserContext $inlineContext ): bool {
		$name = $inlineContext->getSubMatches()[1] ?? '';
		$char = Emoji::unicode( $name );
		if ( null !== $char ) {
			$node = new Text( $char );
		} else {
			$url = Emoji::image( $name );
			if ( null === $url ) {
				return false;
			}
			$node = new EmojiImage( strtolower( $name ), $url );
		}
		$inlineContext->getCursor()->advanceBy( $inlineContext->getFullMatchLength() );
		$inlineContext->getContainer()->appendChild( $node );
		return true;
	}
}
