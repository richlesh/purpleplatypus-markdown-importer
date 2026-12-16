<?php
declare(strict_types=1);

namespace PPMD\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PPMD\Support\SvgEntities;
use PPMD\Vendor\enshrined\svgSanitize\Sanitizer;

final class SvgEntitiesTest extends TestCase {

	private const HEAD = '<?xml version="1.0"?>' . "\n" . '<!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.0//EN" "http://www.w3.org/TR/2001/REC-SVG-20010904/DTD/svg10.dtd" [' . "\n";

	private static function sanitize( string $svg ): string|false {
		$s = new Sanitizer();
		$s->removeRemoteReferences( true );
		$s->removeXMLTag( true );
		return @$s->sanitize( $svg ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- the library uses a function deprecated in PHP 8.6.
	}

	public function test_an_illustrator_svg_passes_the_sanitizer_once_expanded(): void {
		$svg = (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/illustrator_entities.svg' );
		$this->assertFalse( self::sanitize( $svg ), 'the sanitizer rejects it as written' );

		$expanded = SvgEntities::expand( $svg );
		$this->assertStringNotContainsString( '<!DOCTYPE', $expanded );
		$this->assertStringNotContainsString( '&ns_', $expanded );
		$this->assertStringContainsString( 'xmlns="http://www.w3.org/2000/svg"', $expanded );

		$clean = self::sanitize( $expanded );
		$this->assertIsString( $clean );
		$this->assertStringContainsString( '<path', $clean );
	}

	public function test_values_are_escaped_and_the_first_declaration_wins(): void {
		$svg = self::HEAD . "<!ENTITY t 'say \"hi\"'>\n<!ENTITY t \"second\">\n<!-- note -->\n]>\n<svg xmlns=\"http://www.w3.org/2000/svg\"><title>&t;</title><text x=\"&t;\">&amp;</text></svg>";
		$out = SvgEntities::expand( $svg );
		$this->assertStringContainsString( '<title>say &quot;hi&quot;</title>', $out );
		$this->assertStringContainsString( 'x="say &quot;hi&quot;"', $out );
		$this->assertStringContainsString( '&amp;', $out );
	}

	/** @return array<string,array{0:string}> */
	public static function unsafe(): array {
		return array(
			'external entity'       => array( '<!ENTITY x SYSTEM "file:///etc/passwd">' ),
			'parameter entity'      => array( '<!ENTITY % p "x">' ),
			'value with markup'     => array( '<!ENTITY x "<script>alert(1)</script>">' ),
			'value with an entity'  => array( '<!ENTITY a "x"><!ENTITY b "&a;&a;">' ),
			'value with a char ref' => array( '<!ENTITY x "&#60;script">' ),
			'element declaration'   => array( '<!ENTITY x "y"><!ELEMENT svg ANY>' ),
			'attribute list'        => array( '<!ENTITY x "y"><!ATTLIST svg onload CDATA "alert(1)">' ),
		);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'unsafe' )]
	public function test_anything_but_plain_entities_is_left_alone( string $decl ): void {
		$svg = self::HEAD . $decl . "\n]>\n<svg xmlns=\"http://www.w3.org/2000/svg\"><text>&x;</text></svg>";
		$this->assertSame( $svg, SvgEntities::expand( $svg ) );
	}

	public function test_a_large_expansion_is_refused(): void {
		$svg = self::HEAD . '<!ENTITY x "' . str_repeat( 'a', 2000 ) . "\">\n]>\n<svg xmlns=\"http://www.w3.org/2000/svg\"><text>" . str_repeat( '&x;', 2000 ) . '</text></svg>';
		$this->assertSame( $svg, SvgEntities::expand( $svg ) );
	}

	public function test_an_svg_without_a_doctype_subset_is_unchanged(): void {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg"><rect width="1" height="1"/></svg>';
		$this->assertSame( $svg, SvgEntities::expand( $svg ) );
		$plain = '<!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd">' . $svg;
		$this->assertSame( $plain, SvgEntities::expand( $plain ) );
	}
}
