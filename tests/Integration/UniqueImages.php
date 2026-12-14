<?php
declare(strict_types=1);

namespace PPMD\Tests\Integration;

/**
 * Images are shared between posts when their bytes are identical, and the dev site keeps images
 * from earlier runs. Each test therefore gets its own variant of the fixtures: the same bytes
 * everywhere inside one test, different bytes from every other test and run.
 */
trait UniqueImages {

	private string $variant = '';

	protected function unique( string $bytes ): string {
		$this->variant = '' === $this->variant ? bin2hex( random_bytes( 8 ) ) : $this->variant;
		if ( 1 === preg_match( '/<svg[\s>]/i', substr( $bytes, 0, 4096 ) ) ) {
			// An attribute keeps self-closing <svg .../> tags valid.
			return (string) preg_replace( '/<svg\b/i', '<svg data-variant="' . $this->variant . '"', $bytes, 1 );
		}
		return $bytes . $this->variant; // Data after the end of a PNG or JPEG is ignored by readers.
	}
}
