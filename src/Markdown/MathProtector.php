<?php
/**
 * Pulls math out of Markdown before parsing and puts it back into the HTML afterwards,
 * so CommonMark never sees backslashes, underscores or asterisks inside formulas.
 *
 * Recognised (outside code): $$...$$ and \[...\] (display), \(...\) and $...$ (inline).
 * Inline $...$ follows the Pandoc rule used by PurplePlatypus: the opening $ must be followed by
 * a non-space character, the closing $ must be preceded by a non-space character and must not be
 * followed by a digit. \$ is a literal dollar sign.
 *
 * Output delimiters are \(...\) for inline and $$...$$ for display, which is what the bundled
 * MathJax configuration expects.
 *
 * @package PPMD
 */

declare(strict_types=1);

namespace PPMD\Markdown;

final class MathProtector {

	private const OPEN   = "\u{E000}";
	private const CLOSE  = "\u{E001}";
	private const CODE_O = "\u{E002}";
	private const CODE_C = "\u{E003}";
	private const DOLLAR = "\u{E024}";

	/** @var list<array{0:string,1:bool}> content, isDisplay */
	private array $spans = array();

	public function count(): int {
		return count( $this->spans );
	}

	/** Replace math in $markdown with tokens. */
	public function protect( string $markdown ): string {
		if ( ! str_contains( $markdown, '$' ) && ! str_contains( $markdown, '\\(' ) && ! str_contains( $markdown, '\\[' ) ) {
			return $markdown;
		}
		return $this->mapOutsideFences(
			$markdown,
			function ( string $text ): string {
				return $this->protectSegment( $text );
			}
		);
	}

	/** Turn tokens in rendered HTML back into math delimiters. */
	public function restore( string $html ): string {
		if ( str_contains( $html, self::OPEN ) ) {
			$html = (string) preg_replace_callback(
				'/' . self::OPEN . 'M(\d+)' . self::CLOSE . '/u',
				function ( array $m ): string {
					$span = $this->spans[ (int) $m[1] ] ?? null;
					if ( null === $span ) {
						return '';
					}
					$tex = htmlspecialchars( $span[0], ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8' );
					return $span[1] ? '$$' . $tex . '$$' : '\\(' . $tex . '\\)';
				},
				$html
			);
		}
		return str_replace( self::DOLLAR, '$', $html );
	}

	/**
	 * Apply $callback to the parts of the text that are not fenced code blocks.
	 *
	 * @param callable(string):string $callback
	 */
	public function mapOutsideFences( string $markdown, callable $callback ): string {
		$fence = '/^ {0,3}(`{3,}|~{3,})[^\n]*\n.*?(?:^ {0,3}\1[`~]*[ \t]*$|\z)/msu';
		$parts = preg_split( $fence, $markdown, -1, PREG_SPLIT_OFFSET_CAPTURE );
		if ( false === $parts || 1 === count( $parts ) ) {
			return $callback( $markdown );
		}
		$out  = '';
		$last = 0;
		foreach ( $parts as [ $text, $offset ] ) {
			// Copy the fenced block that sits between the previous part and this one verbatim.
			$out .= substr( $markdown, $last, $offset - $last );
			$out .= '' === $text ? '' : $callback( $text );
			$last = $offset + strlen( $text );
		}
		return $out . substr( $markdown, $last );
	}

	private function protectSegment( string $text ): string {
		// Hide inline code so $ inside it is left alone.
		$codes = array();
		$text  = (string) preg_replace_callback(
			'/(?<!`)(`+)(?!`)(.+?)(?<!`)\1(?!`)/su',
			static function ( array $m ) use ( &$codes ): string {
				$codes[] = $m[0];
				return self::CODE_O . ( count( $codes ) - 1 ) . self::CODE_C;
			},
			$text
		);

		$store               = function ( string $content, bool $display ): string {
			$content       = $this->unhideCode( $content, $this->current_codes );
			$this->spans[] = array( trim( $content ), $display );
			return self::OPEN . 'M' . ( count( $this->spans ) - 1 ) . self::CLOSE;
		};
		$this->current_codes = $codes;

		// \$ -> literal dollar.
		$text = (string) preg_replace( '/(?<!\\\\)((?:\\\\\\\\)*)\\\\\$/', '$1' . self::DOLLAR, $text );
		// $$ ... $$ and \[ ... \] -> display.
		$text = (string) preg_replace_callback( '/\$\$(.+?)\$\$/s', fn( array $m ) => $store( $m[1], true ), $text );
		$text = (string) preg_replace_callback( '/(?<!\\\\)\\\\\[(.+?)\\\\\]/s', fn( array $m ) => $store( $m[1], true ), $text );
		// \( ... \) -> inline, single line.
		$text = (string) preg_replace_callback( '/(?<!\\\\)\\\\\(\s*(.+?)\s*\\\\\)/', fn( array $m ) => $store( $m[1], false ), $text );
		// $ ... $ -> inline, Pandoc rule, not across a blank line.
		$text = (string) preg_replace_callback(
			'/(?<![\\\\$])\$(?=[^\s$])((?:[^$\n]|\n(?![ \t]*\n))+?)(?<=\S)\$(?![\d$])/u',
			fn( array $m ) => $store( $m[1], false ),
			$text
		);

		return $this->unhideCode( $text, $codes );
	}

	/** @var list<string> */
	private array $current_codes = array();

	/** @param list<string> $codes */
	private function unhideCode( string $text, array $codes ): string {
		if ( ! $codes || ! str_contains( $text, self::CODE_O ) ) {
			return $text;
		}
		return (string) preg_replace_callback(
			'/' . self::CODE_O . '(\d+)' . self::CODE_C . '/u',
			static fn( array $m ) => $codes[ (int) $m[1] ] ?? '',
			$text
		);
	}
}
