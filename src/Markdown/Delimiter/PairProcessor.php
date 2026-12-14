<?php
/**
 * Delimiter processor for ~ (subscript / strikethrough), ^ (superscript) and ++ (insert).
 *
 * Single-character sub/sup bodies may not contain whitespace, matching PurplePlatypus.
 *
 * @package PPMD
 */

declare(strict_types=1);

namespace PPMD\Markdown\Delimiter;

use PPMD\Markdown\Node\Insert;
use PPMD\Markdown\Node\Subscript;
use PPMD\Markdown\Node\Superscript;
use PPMD\Vendor\League\CommonMark\Delimiter\DelimiterInterface;
use PPMD\Vendor\League\CommonMark\Delimiter\Processor\DelimiterProcessorInterface;
use PPMD\Vendor\League\CommonMark\Extension\Strikethrough\Strikethrough;
use PPMD\Vendor\League\CommonMark\Node\Inline\AbstractStringContainer;
use PPMD\Vendor\League\CommonMark\Node\Inline\Newline;
use PPMD\Vendor\League\CommonMark\Node\Inline\Text;

final class PairProcessor implements DelimiterProcessorInterface {

	public function __construct( private readonly string $char ) {}

	public function getOpeningCharacter(): string {
		return $this->char;
	}

	public function getClosingCharacter(): string {
		return $this->char;
	}

	public function getMinLength(): int {
		return '+' === $this->char ? 2 : 1;
	}

	public function getDelimiterUse( DelimiterInterface $opener, DelimiterInterface $closer ): int {
		$len = $opener->getLength();
		if ( $len !== $closer->getLength() ) {
			return 0;
		}
		if ( '+' === $this->char ) {
			return 2 === $len ? 2 : 0;
		}
		if ( '^' === $this->char ) {
			return ( 1 === $len && ! $this->hasWhitespaceBetween( $opener, $closer ) ) ? 1 : 0;
		}
		// Tilde: ~sub~ (no whitespace inside) or ~~strikethrough~~.
		if ( 1 === $len ) {
			return $this->hasWhitespaceBetween( $opener, $closer ) ? 0 : 1;
		}
		return 2 === $len ? 2 : 0;
	}

	public function process( AbstractStringContainer $opener, AbstractStringContainer $closer, int $delimiterUse ): void {
		$node = match ( $this->char ) {
			'~'     => 1 === $delimiterUse ? new Subscript() : new Strikethrough( '~~' ),
			'^'     => new Superscript(),
			default => new Insert(),
		};
		$tmp = $opener->next();
		while ( null !== $tmp && $tmp !== $closer ) {
			$next = $tmp->next();
			$node->appendChild( $tmp );
			$tmp = $next;
		}
		$opener->insertAfter( $node );
	}

	private function hasWhitespaceBetween( DelimiterInterface $opener, DelimiterInterface $closer ): bool {
		$stop = $closer->getInlineNode();
		for ( $n = $opener->getInlineNode()->next(); null !== $n && $n !== $stop; $n = $n->next() ) {
			if ( $n instanceof Newline ) {
				return true;
			}
			if ( $n instanceof Text && 1 === preg_match( '/\s/u', $n->getLiteral() ) ) {
				return true;
			}
		}
		return false;
	}
}
