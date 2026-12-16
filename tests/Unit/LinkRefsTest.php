<?php
declare(strict_types=1);

namespace PPMD\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PPMD\Markdown\Renderer;
use PPMD\Support\LinkRefs;

final class LinkRefsTest extends TestCase {

	/** @return array<string,array{0:string,1:bool}> */
	public static function docLinks(): array {
		return array(
			'plain'          => array( 'other.md', true ),
			'folder'         => array( '../docs/other.md', true ),
			'fragment'       => array( 'other.md#part', true ),
			'query'          => array( 'other.markdown?x=1', true ),
			'text file'      => array( 'notes.txt', true ),
			'upper case'     => array( 'OTHER.MD', true ),
			'encoded'        => array( 'my%20file.md', true ),
			'anchor only'    => array( '#top', false ),
			'absolute url'   => array( 'https://example.com/a.md', false ),
			'mailto'         => array( 'mailto:a@b.c', false ),
			'root relative'  => array( '/a.md', false ),
			'protocol'       => array( '//example.com/a.md', false ),
			'not markdown'   => array( 'page.html', false ),
			'image'          => array( 'a.png', false ),
			'no extension'   => array( 'other', false ),
			'empty'          => array( '', false ),
		);
	}

	#[DataProvider( 'docLinks' )]
	public function test_is_doc_link( string $href, bool $expected ): void {
		$this->assertSame( $expected, LinkRefs::is_doc_link( $href ) );
	}

	/** @return array<string,array{0:string,1:string,2:string}> */
	public static function paths(): array {
		return array(
			'same folder'     => array( 'docs/a.md', 'b.md', 'docs/b.md' ),
			'dot slash'       => array( 'docs/a.md', './b.md', 'docs/b.md' ),
			'parent'          => array( 'docs/a.md', '../b.md', 'b.md' ),
			'sub folder'      => array( 'a.md', 'sub/b.md#x', 'sub/b.md' ),
			'root file'       => array( 'a.md', 'b.md', 'b.md' ),
			'no own path'     => array( '', 'b.md', 'b.md' ),
			'escapes root'    => array( 'a.md', '../b.md', '' ),
			'escapes deeper'  => array( 'docs/a.md', '../../b.md', '' ),
			'encoded'         => array( 'docs/a.md', 'my%20file.md', 'docs/my file.md' ),
			'windows'         => array( 'docs\\a.md', 'b.md', 'docs/b.md' ),
		);
	}

	#[DataProvider( 'paths' )]
	public function test_resolve( string $from, string $href, string $expected ): void {
		$this->assertSame( $expected, LinkRefs::resolve( $from, $href ) );
	}

	public function test_suffix_and_key(): void {
		$this->assertSame( '#part', LinkRefs::suffix( 'b.md#part' ) );
		$this->assertSame( '?x=1#p', LinkRefs::suffix( 'b.md?x=1#p' ) );
		$this->assertSame( '', LinkRefs::suffix( 'b.md' ) );
		$this->assertSame( 'a b.md', LinkRefs::key( 'a%20b.md#x' ) );
	}

	public function test_renderer_rewrites_resolved_links_and_reports_the_rest(): void {
		$resolver = static fn( string $href ): ?array => 'known.md#intro' === $href ? array(
			'url' => 'https://example.com/known/#intro',
			'id'  => 7,
		) : null;
		$md       = "[a](known.md#intro) [b](missing.md) [c](https://example.com/x.md) [d](#here) [a again](known.md#intro)\n";
		$result   = ( new Renderer() )->render( $md, array( 'link_resolver' => $resolver ) );

		$this->assertStringContainsString( '<a href="https://example.com/known/#intro">a</a>', $result->html );
		$this->assertSame( 2, substr_count( $result->html, 'https://example.com/known/#intro' ) );
		$this->assertStringContainsString( '<a href="missing.md">b</a>', $result->html );
		$this->assertStringContainsString( '<a href="https://example.com/x.md">c</a>', $result->html );
		$this->assertSame(
			array(
				array(
					'ref'      => 'known.md#intro',
					'resolved' => true,
					'id'       => 7,
					'url'      => 'https://example.com/known/#intro',
				),
				array(
					'ref'      => 'missing.md',
					'resolved' => false,
					'id'       => 0,
					'url'      => '',
				),
			),
			$result->links
		);
	}

	public function test_links_are_listed_without_a_resolver(): void {
		$result = ( new Renderer() )->render( '[x](other.md)' );
		$this->assertStringContainsString( '<a href="other.md">x</a>', $result->html );
		$this->assertCount( 1, $result->links );
		$this->assertFalse( $result->links[0]['resolved'] );
	}
}
