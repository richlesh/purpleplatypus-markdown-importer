<?php
declare(strict_types=1);

namespace PPMD\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PPMD\Markdown\Renderer;

final class RendererTest extends TestCase {

	private function html( string $md, array $opts = array() ): string {
		return ( new Renderer() )->render( $md, $opts )->html;
	}

	public function test_gfm_basics(): void {
		$html = $this->html( "| a | b |\n|---|:-:|\n| 1 | 2 |\n\n~~gone~~ and https://example.com\n\n- [x] done\n- [ ] todo" );
		$this->assertStringContainsString( '<table>', $html );
		$this->assertStringContainsString( 'text-align: center', $html );
		$this->assertStringContainsString( '<del>gone</del>', $html );
		$this->assertStringContainsString( '<a href="https://example.com">', $html );
		$this->assertStringContainsString( '<input checked="" disabled="" type="checkbox">', $html );
	}

	public function test_sub_sup_ins(): void {
		$html = $this->html( 'H~2~O x^2^ ++new++ ~~del~~' );
		$this->assertStringContainsString( 'H<sub>2</sub>O', $html );
		$this->assertStringContainsString( 'x<sup>2</sup>', $html );
		$this->assertStringContainsString( '<ins>new</ins>', $html );
		$this->assertStringContainsString( '<del>del</del>', $html );
	}

	public function test_sub_sup_need_no_whitespace(): void {
		$html = $this->html( 'a ~b c~ d and 2^10 and 3^4' );
		$this->assertStringNotContainsString( '<sub>', $html );
		$this->assertStringNotContainsString( '<sup>', $html );
	}

	public function test_sub_sup_not_applied_in_code(): void {
		$html = $this->html( "`x^2^` and\n\n```\na~b~\n```" );
		$this->assertStringNotContainsString( '<sup>', $html );
		$this->assertStringNotContainsString( '<sub>', $html );
	}

	public function test_emoji(): void {
		$html = $this->html( ':tada: :+1: :shipit: :nope: 10:30:45 `:tada:`' );
		$this->assertStringContainsString( '🎉', $html );
		$this->assertStringContainsString( '👍', $html );
		$this->assertStringContainsString( 'src="https://github.githubassets.com/images/icons/emoji/shipit.png?v8"', $html );
		$this->assertStringContainsString( ':nope:', $html );
		$this->assertStringContainsString( '10:30:45', $html );
		$this->assertStringContainsString( '<code>:tada:</code>', $html );
	}

	public function test_alerts(): void {
		$html = $this->html( "> [!WARNING]\n> Careful **now**\n\n> plain quote" );
		$this->assertStringContainsString( '<div class="callout callout-warning">', $html );
		$this->assertStringContainsString( '<p class="callout-title">Warning</p>', $html );
		$this->assertStringContainsString( 'Careful <strong>now</strong>', $html );
		$this->assertStringContainsString( '<blockquote>', $html );
		$this->assertStringNotContainsString( '[!WARNING]', $html );
	}

	public function test_heading_ids_match_commonmark_java(): void {
		$html = $this->html( "# 1. Headings\n\n## Task List (GFM Extension)\n\n## Same\n\n## Same\n\n### `code` Here\n\n## !!!" );
		$this->assertStringContainsString( '<h1 id="1-headings">', $html );
		$this->assertStringContainsString( 'id="task-list-gfm-extension"', $html );
		$this->assertStringContainsString( 'id="same"', $html );
		$this->assertStringContainsString( 'id="same-1"', $html );
		$this->assertStringContainsString( 'id="code-here"', $html );
		$this->assertStringContainsString( 'id="id"', $html );
	}

	public function test_math_is_protected_and_delimited_for_mathjax(): void {
		$md   = "Inline \$E = mc^2\$ and \\(a_1 * b_2\\) and \$5 or \$6 and \\\$7.\n\n\$\$\n\\int_a^b f(x)\\,dx_1 * 2 < 3\n\$\$\n\n\\[ x \\\\ y \\]";
		$r    = ( new Renderer() )->render( $md );
		$html = $r->html;
		$this->assertTrue( $r->features['math'] );
		$this->assertStringContainsString( '\\(E = mc^2\\)', $html );
		$this->assertStringContainsString( '\\(a_1 * b_2\\)', $html );
		$this->assertStringContainsString( '$5 or $6 and $7.', $html );
		$this->assertStringContainsString( '$$\\int_a^b f(x)\\,dx_1 * 2 &lt; 3$$', $html );
		$this->assertStringContainsString( '$$x \\\\ y$$', $html );
		$this->assertStringNotContainsString( '<em>', $html );
	}

	public function test_math_ignored_in_code(): void {
		$r = ( new Renderer() )->render( "`\$a\$` and\n\n```\n\$\$x\$\$\n```" );
		$this->assertFalse( $r->features['math'] );
		$this->assertStringContainsString( '<code>$a$</code>', $r->html );
		$this->assertStringContainsString( '$$x$$', $r->html );
	}

	public function test_no_math_flag_for_prices(): void {
		$r = ( new Renderer() )->render( 'It costs $2,495 (or $8,100).' );
		$this->assertFalse( $r->features['math'] );
		$this->assertStringContainsString( '$2,495 (or $8,100)', $r->html );
	}

	public function test_feature_flags(): void {
		$r = ( new Renderer() )->render( "```mermaid\ngraph TD; A-->B\n```\n\n```python\nprint(1)\n```" );
		$this->assertTrue( $r->features['mermaid'] );
		$this->assertTrue( $r->features['code'] );
		$this->assertFalse( $r->features['math'] );
		$this->assertStringContainsString( 'class="language-mermaid"', $r->html );
		$this->assertStringContainsString( 'class="language-python"', $r->html );

		$r = ( new Renderer() )->render( "```mermaid\ngraph TD\n```" );
		$this->assertFalse( $r->features['code'] );
	}

	public function test_front_matter_is_stripped_and_returned(): void {
		$r = ( new Renderer() )->render( "---\ntitle: \"Hi there\"\ntags: [a, b]\n---\n\n# Body" );
		$this->assertSame( 'Hi there', $r->front_matter['title'] );
		$this->assertSame( array( 'a', 'b' ), $r->front_matter['tags'] );
		$this->assertStringNotContainsString( 'Hi there', $r->html );
		$this->assertStringContainsString( '<h1', $r->html );
	}

	public function test_featured_image_from_front_matter_is_listed_with_the_images(): void {
		$r = ( new Renderer() )->render( "---\nfeatured_image: img/cover.png\n---\n\n![a](img/a.png)" );
		$this->assertSame( array( 'img/a.png', 'img/cover.png' ), $r->image_refs );

		$r = ( new Renderer() )->render( "---\nimage: ./cover.png\n---\n\n![c](./cover.png)" );
		$this->assertSame( array( './cover.png' ), $r->image_refs );

		$r = ( new Renderer() )->render( "---\nimage: [a, b]\n---\n\ntext" );
		$this->assertSame( array(), $r->image_refs );
	}

	public function test_invalid_front_matter_is_left_as_markdown(): void {
		$r = ( new Renderer() )->render( "---\nfoo: [unclosed\n---\n\nText" );
		$this->assertSame( array(), $r->front_matter );
		$this->assertStringContainsString( 'Text', $r->html );
	}

	public function test_bom_is_ignored(): void {
		$this->assertStringContainsString( '<h1', $this->html( "\xEF\xBB\xBF# Title" ) );
	}

	public function test_raw_html_is_stripped_unless_allowed(): void {
		$md = "<script>alert(1)</script>\n\nText <b>bold</b> [x](javascript:alert(1))";
		$this->assertStringNotContainsString( '<script', $this->html( $md ) );
		$this->assertStringNotContainsString( '<b>', $this->html( $md ) );
		$this->assertStringNotContainsString( 'javascript:', $this->html( $md ) );
		$this->assertStringContainsString( '<b>bold</b>', $this->html( $md, array( 'allow_html' => true ) ) );
		$this->assertStringNotContainsString( 'javascript:', $this->html( $md, array( 'allow_html' => true ) ) );
	}

	public function test_image_alone_gets_figure_caption(): void {
		$html = $this->html( '![A nice view](pic.png)' );
		$this->assertStringContainsString( '<figure><img', $html );
		$this->assertStringContainsString( '<figcaption>A nice view</figcaption>', $html );
	}

	public function test_image_without_alt_has_no_figure(): void {
		$html = $this->html( '![](pic.png)' );
		$this->assertStringNotContainsString( '<figure', $html );
		$this->assertStringContainsString( '<p><img', $html );
	}

	public function test_small_images_get_no_caption(): void {
		$resolver = static fn( string $src ) => array( 'url' => 'https://x.test/a.png', 'width' => 100, 'height' => 50 );
		$html     = $this->html( '![tiny](a.png)', array( 'resolver' => $resolver ) );
		$this->assertStringNotContainsString( '<figure', $html );
		$this->assertStringContainsString( 'src="https://x.test/a.png"', $html );
		$this->assertStringContainsString( 'width="100" height="50"', $html );

		$wide = static fn( string $src ) => array( 'url' => 'https://x.test/a.png', 'width' => 800, 'height' => 400 );
		$this->assertStringContainsString( '<figcaption>', $this->html( '![wide](a.png)', array( 'resolver' => $wide ) ) );
	}

	public function test_image_attributes(): void {
		$html = $this->html( '![cap](a.png){width=200 height=100}' );
		$this->assertStringContainsString( 'width="200"', $html );
		$this->assertStringContainsString( 'height="100"', $html );
		$this->assertStringNotContainsString( '{width', $html );

		$html = $this->html( '![cap](a.png){width=50%}' );
		$this->assertStringContainsString( 'style="width: 50%"', $html );

		// A height alone is set in the style too, where the stylesheet's height: auto cannot undo it.
		$resolver = static fn( string $src ) => array( 'url' => 'https://x.test/linux.svg', 'width' => 300, 'height' => 354 );
		$html     = $this->html( "A running Linux ![tux](logos/linux.svg){height=14} \ncomputer", array( 'resolver' => $resolver ) );
		$this->assertStringContainsString( '<img height="14" src="https://x.test/linux.svg" alt="tux" style="height: 14px"', $html );
		$this->assertStringNotContainsString( 'width=', $html );
		$this->assertStringContainsString( 'style="height: 1.5px"', $this->html( '![x](a.png){height=1.5}' ) );
		$this->assertStringNotContainsString( 'style=', $this->html( '![cap](a.png){width=200 height=100}' ) );

		$html = $this->html( '![cap](a.png){onclick=alert(1)}' );
		$this->assertStringNotContainsString( 'onclick', str_replace( '{onclick', '', $html ) );
	}

	public function test_image_row_with_percent_widths(): void {
		$html = $this->html( "![One](a.png){width=32%}\n![Two](b.png){width=32%}" );
		$this->assertStringContainsString( '<div class="figure-row">', $html );
		$this->assertStringContainsString( '<figure style="flex-basis: 32%">', $html );
		$this->assertStringContainsString( 'style="width: 100%"', $html, 'the image fills its figure' );
		$this->assertStringNotContainsString( 'width: 32%', $html, 'the percentage is not applied twice' );
		$this->assertSame( 2, substr_count( $html, '<figcaption>' ) );
	}

	public function test_caption_br_and_alt(): void {
		$html = $this->html( '![Line one<br>Line two](a.png)', array( 'allow_html' => true ) );
		$this->assertStringContainsString( '<figcaption>Line one<br />Line two</figcaption>', $html );
		$this->assertStringContainsString( 'alt="Line one Line two"', $html );
	}

	public function test_image_refs_are_collected_in_order_and_unique(): void {
		$r = ( new Renderer() )->render( "![a](one.png)\n\n![b](two/x.svg) ![c](one.png)\n\n[link](page.md)" );
		$this->assertSame( array( 'one.png', 'two/x.svg' ), $r->image_refs );
	}

	public function test_resolver_rewrites_src_but_not_markdown(): void {
		$resolver = static fn( string $src ) => 'a b.png' === $src ? null : array( 'url' => 'https://cdn.test/' . $src );
		$html     = $this->html( '![x](img/a.png)', array( 'resolver' => $resolver ) );
		$this->assertStringContainsString( 'src="https://cdn.test/img/a.png"', $html );
	}

	public function test_spaces_in_link_urls(): void {
		$html = $this->html( '![x](my pics/a b.png) [t](other doc.md) [w](https://e.com/a b)' );
		$this->assertStringContainsString( 'src="my%20pics/a%20b.png"', $html );
		$this->assertStringContainsString( 'href="other%20doc.md"', $html );
	}

	public function test_footnotes(): void {
		$html = $this->html( "Text[^1]\n\n[^1]: The note." );
		$this->assertStringContainsString( 'href="#fn:1"', $html );
		$this->assertStringContainsString( 'The note.', $html );
		$html = ( new Renderer() )->render( "Text[^1]\n\n[^1]: The note.", array( 'footnote_prefix' => 'p7-' ) )->html;
		$this->assertStringContainsString( 'href="#p7-fn:1"', $html );
	}

	public function test_leading_heading_that_repeats_the_title_is_left_out(): void {
		$r = ( new Renderer() )->render( "# My Post\n\nIntro\n\n## Part\n", array( 'drop_title' => 'My Post' ) );
		$this->assertTrue( $r->title_dropped );
		$this->assertStringNotContainsString( '<h1', $r->html );
		$this->assertStringContainsString( '<h2 id="part">Part</h2>', $r->html );
		$this->assertSame( 'My Post', $r->title, 'the heading text is still reported for the import dialog' );
	}

	public function test_title_comparison_ignores_case_spacing_markup_and_entities(): void {
		$r = ( new Renderer() )->render( "# **My**  `Post` &amp; more\n\nText", array( 'drop_title' => 'my post &amp; MORE' ) );
		$this->assertTrue( $r->title_dropped );
		$r = ( new Renderer() )->render( "# Fish & Chips\n\nText", array( 'drop_title' => 'Fish &amp; Chips' ) );
		$this->assertTrue( $r->title_dropped );
	}

	public function test_a_different_heading_or_a_later_heading_is_kept(): void {
		$r = ( new Renderer() )->render( "# Another Title\n\nText", array( 'drop_title' => 'My Post' ) );
		$this->assertFalse( $r->title_dropped );
		$this->assertStringContainsString( '<h1', $r->html );

		$r = ( new Renderer() )->render( "Intro first\n\n# My Post\n", array( 'drop_title' => 'My Post' ) );
		$this->assertFalse( $r->title_dropped, 'only a heading that starts the document counts' );
		$this->assertStringContainsString( '<h1', $r->html );

		$r = ( new Renderer() )->render( "## My Post\n\nText", array( 'drop_title' => 'My Post' ) );
		$this->assertFalse( $r->title_dropped, 'only level 1' );

		$r = ( new Renderer() )->render( "# My Post\n\nText" );
		$this->assertFalse( $r->title_dropped, 'off unless a title is given' );
		$r = ( new Renderer() )->render( "# My Post\n\nText", array( 'drop_title' => '' ) );
		$this->assertFalse( $r->title_dropped );
	}

	public function test_front_matter_before_the_heading_does_not_hide_it_from_the_check(): void {
		$r = ( new Renderer() )->render( "---\ntitle: x\n---\n\n# My Post\n\nText", array( 'drop_title' => 'My Post' ) );
		$this->assertTrue( $r->title_dropped );
	}

	public function test_other_headings_keep_their_ids_when_the_title_is_left_out(): void {
		$r = ( new Renderer() )->render( "# Notes\n\n## Notes\n", array( 'drop_title' => 'Notes' ) );
		$this->assertStringContainsString( 'id="notes-1"', $r->html, 'the id the second heading would have had with the first present' );
	}

	#[DataProvider( 'demoFiles' )]
	public function test_demo_files_render( string $file ): void {
		$md = (string) file_get_contents( $file );
		$r  = ( new Renderer() )->render( $md );
		$this->assertNotSame( '', $r->html );
		$this->assertStringNotContainsString( "\u{E000}", $r->html, 'unreplaced math token' );
		$this->assertStringNotContainsString( "\u{E024}", $r->html );
	}

	/** @return array<string,array{0:string}> */
	public static function demoFiles(): array {
		$dir = dirname( __DIR__ ) . '/fixtures';
		$out = array();
		foreach ( glob( $dir . '/*.md' ) ?: array() as $f ) {
			$out[ basename( $f ) ] = array( $f );
		}
		return $out;
	}

	public function test_raw_html_links_and_images_are_mapped(): void {
		$md  = "<table><tr><td><a href=\"b.md#x\">Next</a></td><td><a href='c.md'>No match</a></td></tr></table>\n\n<img src=\"pics/a b.png\" alt=\"x\">\n\n`<a href=\"b.md\">`";
		$res = ( new Renderer() )->render(
			$md,
			array(
				'allow_html'    => true,
				'link_resolver' => static fn( string $h ): ?array => 'b.md#x' === $h ? array( 'url' => 'https://e.test/b/#x', 'id' => 5 ) : null,
				'resolver'      => static fn( string $s ): ?array => 'pics/a b.png' === $s ? array( 'url' => 'https://e.test/a.png' ) : null,
			)
		);
		$this->assertStringContainsString( '<a href="https://e.test/b/#x">Next</a>', $res->html );
		$this->assertStringContainsString( "<a href='c.md'>", $res->html );
		$this->assertStringContainsString( 'src="https://e.test/a.png"', $res->html );
		$this->assertStringContainsString( '&lt;a href=&quot;b.md&quot;&gt;', $res->html );
		$this->assertSame( array( 'pics/a b.png' ), $res->image_refs );
		$this->assertCount( 2, $res->links );
	}

	public function test_raw_html_untouched_when_not_allowed(): void {
		$res = ( new Renderer() )->render( '<img src="a.png">', array( 'allow_html' => false ) );
		$this->assertSame( array(), $res->image_refs );
	}
}
