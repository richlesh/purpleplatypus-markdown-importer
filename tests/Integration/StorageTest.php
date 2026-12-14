<?php
declare(strict_types=1);

namespace PPMD\Tests\Integration;

use PHPUnit\Framework\TestCase;
use PPMD\Meta;
use PPMD\Storage;

final class StorageTest extends TestCase {

	/** @var list<int> */
	private array $posts = array();
	/** @var list<int> */
	private array $users = array();

	protected function tearDown(): void {
		foreach ( $this->posts as $id ) {
			wp_delete_post( $id, true );
		}
		foreach ( $this->users as $id ) {
			wp_delete_user( $id );
		}
		$this->posts = array();
		$this->users = array();
		wp_set_current_user( 0 );
	}

	private function user( string $role ): int {
		$id            = (int) wp_insert_user(
			array(
				'user_login' => 'ppmd_' . $role . '_' . wp_generate_password( 6, false ),
				'user_pass'  => wp_generate_password(),
				'role'       => $role,
			)
		);
		$this->users[] = $id;
		return $id;
	}

	private function post( int $author = 0 ): int {
		$id            = (int) wp_insert_post(
			array(
				'post_title'  => 'PPMD test',
				'post_status' => 'draft',
				'post_author' => $author ?: 1,
			)
		);
		$this->posts[] = $id;
		return $id;
	}

	private function content( int $id ): string {
		clean_post_cache( $id );
		return (string) get_post_field( 'post_content', $id, 'raw' );
	}

	private function assertWPError( $value, string $code ): void {
		$this->assertInstanceOf( \WP_Error::class, $value );
		$this->assertSame( $code, $value->get_error_code() );
	}

	public function test_save_source_renders_html_into_post_content_and_keeps_source_exactly(): void {
		wp_set_current_user( 1 );
		$id = $this->post();
		$md = "# Title\r\n\r\nInline \\(a_1 * b_2\\) and `code`  \r\n\r\n```php\r\necho 1;\r\n```\r\n";
		$this->assertSame( $id, Storage::save_source( $id, $md ) );

		$this->assertSame( $md, get_post_meta( $id, Meta::SOURCE, true ), 'source must round-trip byte for byte, backslashes included' );
		$content = $this->content( $id );
		$this->assertStringStartsWith( '<!-- wp:ppmd/markdown -->', $content );
		$this->assertStringEndsWith( '<!-- /wp:ppmd/markdown -->', $content );
		$this->assertStringContainsString( '<h1 id="title">Title</h1>', $content );
		$this->assertStringContainsString( '\\(a_1 * b_2\\)', $content );
		$this->assertStringContainsString( 'language-php', $content );

		$this->assertSame( hash( 'sha256', $md ), get_post_meta( $id, Meta::HASH, true ) );
		$this->assertSame( \PPMD\Markdown\Renderer::VERSION, (int) get_post_meta( $id, Meta::VERSION, true ) );
		$features = get_post_meta( $id, Meta::FEATURES, true );
		$this->assertTrue( $features['math'] );
		$this->assertTrue( $features['code'] );
		$this->assertFalse( $features['mermaid'] );
	}

	public function test_replacing_the_source_replaces_the_html(): void {
		wp_set_current_user( 1 );
		$id = $this->post();
		Storage::save_source( $id, '# One' );
		Storage::save_source( $id, "# Two\n\n```mermaid\ngraph TD\n```" );
		$content = $this->content( $id );
		$this->assertStringNotContainsString( 'One', $content );
		$this->assertStringContainsString( 'Two', $content );
		$this->assertTrue( get_post_meta( $id, Meta::FEATURES, true )['mermaid'] );
	}

	public function test_editing_other_fields_keeps_generated_html_authoritative(): void {
		wp_set_current_user( 1 );
		$id = $this->post();
		Storage::save_source( $id, '# Keep me' );
		$expected = $this->content( $id );
		wp_update_post(
			wp_slash(
				array(
					'ID'           => $id,
					'post_title'   => 'New title',
					'post_content' => '<p>tampered</p>',
				)
			)
		);
		$this->assertSame( $expected, $this->content( $id ) );
	}

	public function test_a_leading_heading_that_repeats_the_title_is_left_out_on_save(): void {
		wp_set_current_user( 1 );
		$id = (int) wp_insert_post( wp_slash( array( 'post_title' => 'Fish & Chips', 'post_status' => 'draft' ) ) );
		$this->posts[] = $id;
		Storage::save_source( $id, "# Fish & Chips\n\n## Menu\n\nText" );
		$this->assertStringNotContainsString( '<h1', $this->content( $id ) );
		$this->assertStringContainsString( '<h2 id="menu">', $this->content( $id ) );

		// The title changes: the heading no longer repeats it, so the next save keeps it.
		wp_update_post( wp_slash( array( 'ID' => $id, 'post_title' => 'Something else' ) ) );
		$this->assertStringContainsString( '<h1 id="fish--chips">Fish &amp; Chips</h1>', $this->content( $id ) );

		// Switched off for this post.
		wp_update_post( wp_slash( array( 'ID' => $id, 'post_title' => 'Fish & Chips' ) ) );
		$this->assertStringNotContainsString( '<h1', $this->content( $id ) );
		update_post_meta( $id, Meta::DROP_TITLE, false );
		wp_update_post( wp_slash( array( 'ID' => $id, 'post_title' => 'Fish & Chips' ) ) );
		$this->assertStringContainsString( '<h1', $this->content( $id ) );
	}

	public function test_rest_save_applies_the_setting_sent_with_it(): void {
		wp_set_current_user( 1 );
		$id = (int) wp_insert_post( wp_slash( array( 'post_title' => 'Same Title', 'post_status' => 'draft' ) ) );
		$this->posts[] = $id;
		$req = new \WP_REST_Request( 'POST', '/wp/v2/posts/' . $id );
		$req->set_body_params( array( 'meta' => array( Meta::SOURCE => "# Same Title\n\nBody" ) ) );
		$this->assertSame( 200, rest_do_request( $req )->get_status() );
		$this->assertStringNotContainsString( '<h1', $this->content( $id ) );

		$req = new \WP_REST_Request( 'POST', '/wp/v2/posts/' . $id );
		$req->set_body_params( array( 'meta' => array( Meta::DROP_TITLE => false ) ) );
		$this->assertSame( 200, rest_do_request( $req )->get_status() );
		$this->assertStringContainsString( '<h1 id="same-title">', $this->content( $id ), 'turning it off and saving in one request shows the heading' );
		$this->assertFalse( Storage::stored_drop( $id ) );
	}

	public function test_the_setting_is_on_for_posts_that_never_set_it(): void {
		wp_set_current_user( 1 );
		$id = $this->post();
		$this->assertTrue( Storage::stored_drop( $id ) );
		$this->assertTrue( Storage::stored_drop( 0 ) );
	}

	public function test_authors_cannot_smuggle_scripts(): void {
		$author = $this->user( 'author' );
		wp_set_current_user( $author );
		$id = $this->post( $author );
		Storage::save_source( $id, "<script>alert(1)</script>\n\n<img src=x onerror=alert(1)>\n\n- [x] done\n\n![cap](a.png){width=50%}\n\n| a |\n|:-:|\n| b |" );
		$content = $this->content( $id );
		$this->assertStringNotContainsString( '<script', $content );
		$this->assertStringNotContainsString( 'onerror', $content );
		$this->assertStringContainsString( '<input checked="" disabled="" type="checkbox">', $content );
		$this->assertStringContainsString( '<figure>', $content );
		$this->assertStringContainsString( 'text-align: center', $content );
		$this->assertStringContainsString( 'width: 50%', $content );
	}

	public function test_admin_may_keep_raw_html(): void {
		wp_set_current_user( 1 );
		$id = $this->post();
		Storage::save_source( $id, '<div class="x" data-k="1">raw</div>' );
		$this->assertStringContainsString( '<div class="x" data-k="1">raw</div>', $this->content( $id ) );
	}

	public function test_rejects_oversized_and_non_utf8_sources(): void {
		wp_set_current_user( 1 );
		$id = $this->post();
		add_filter( 'ppmd_max_source_bytes', static fn() => 2048 );
		$this->assertWPError( Storage::save_source( $id, str_repeat( 'a', 5000 ) ), 'ppmd_too_large' );
		remove_all_filters( 'ppmd_max_source_bytes' );
		$this->assertWPError( Storage::save_source( $id, "bad \xC3\x28 bytes" ), 'ppmd_encoding' );
		$this->assertSame( '', (string) get_post_meta( $id, Meta::SOURCE, true ) );
	}

	public function test_rest_update_renders_and_stores_source(): void {
		wp_set_current_user( 1 );
		$id = $this->post();
		$md = "# Via REST\n\n\\[ x \\\\ y \\]\n";

		$req = new \WP_REST_Request( 'POST', '/wp/v2/posts/' . $id );
		$req->set_body_params( array( 'meta' => array( Meta::SOURCE => $md ) ) );
		$res = rest_do_request( $req );
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );

		$this->assertSame( $md, get_post_meta( $id, Meta::SOURCE, true ) );
		$content = $this->content( $id );
		$this->assertStringContainsString( '<h1 id="via-rest">Via REST</h1>', $content );
		$this->assertStringContainsString( '$$x \\\\ y$$', $content );
		$this->assertTrue( get_post_meta( $id, Meta::FEATURES, true )['math'] );
	}

	public function test_rest_create_renders_the_source(): void {
		wp_set_current_user( 1 );
		$req = new \WP_REST_Request( 'POST', '/wp/v2/posts' );
		$req->set_body_params(
			array(
				'title'  => 'Created',
				'status' => 'draft',
				'meta'   => array( Meta::SOURCE => '# Fresh' ),
			)
		);
		$res = rest_do_request( $req );
		$this->assertSame( 201, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$id            = (int) $res->get_data()['id'];
		$this->posts[] = $id;
		$this->assertStringContainsString( '<h1 id="fresh">Fresh</h1>', $this->content( $id ) );
		$this->assertSame( hash( 'sha256', '# Fresh' ), get_post_meta( $id, Meta::HASH, true ) );
	}

	public function test_rest_rejects_users_who_cannot_upload(): void {
		$contrib = $this->user( 'contributor' );
		wp_set_current_user( $contrib );
		$id  = $this->post( $contrib );
		$req = new \WP_REST_Request( 'POST', '/wp/v2/posts/' . $id );
		$req->set_body_params( array( 'meta' => array( Meta::SOURCE => '# Nope' ) ) );
		$res = rest_do_request( $req );
		$this->assertContains( $res->get_status(), array( 401, 403 ) );
		$this->assertSame( '', (string) get_post_meta( $id, Meta::SOURCE, true ) );
	}

	public function test_rest_rejects_oversized_source(): void {
		wp_set_current_user( 1 );
		$id = $this->post();
		add_filter( 'ppmd_max_source_bytes', static fn() => 2048 );
		$req = new \WP_REST_Request( 'POST', '/wp/v2/posts/' . $id );
		$req->set_body_params( array( 'meta' => array( Meta::SOURCE => str_repeat( 'a', 5000 ) ) ) );
		$res = rest_do_request( $req );
		remove_all_filters( 'ppmd_max_source_bytes' );
		$this->assertSame( 413, $res->get_status() );
	}

	public function test_revisions_keep_the_source(): void {
		wp_set_current_user( 1 );
		$id = $this->post();
		Storage::save_source( $id, '# Rev one' );
		Storage::save_source( $id, '# Rev two' );
		$revisions = wp_get_post_revisions( $id );
		$this->assertNotEmpty( $revisions );
		$sources = array();
		foreach ( $revisions as $rev ) {
			$sources[] = get_post_meta( $rev->ID, Meta::SOURCE, true );
		}
		$this->assertContains( '# Rev two', $sources );
	}

	public function test_the_content_is_served_unchanged_and_filters_are_restored(): void {
		wp_set_current_user( 1 );
		$id = $this->post();
		Storage::save_source( $id, "It's \"quoted\" -- and 8) :) \$a<b\$ [gallery]\n\n\$\$\nx'\n\$\$" );
		$stored = $this->content( $id );

		$GLOBALS['post'] = get_post( $id );
		setup_postdata( $GLOBALS['post'] );
		$out = apply_filters( 'the_content', $stored );

		$this->assertStringContainsString( 'It\'s &quot;quoted&quot; -- and 8) :)', $out, 'no texturize or smilies' );
		$this->assertStringContainsString( '[gallery]', $out, 'shortcodes are not run' );
		$this->assertStringNotContainsString( '&#8217;', $out );
		$this->assertStringContainsString( '\\(a&lt;b\\)', $out );
		$this->assertStringContainsString( '$$x\'$$', $out );
		$this->assertTrue( wp_style_is( 'ppmd-content', 'enqueued' ) );
		$this->assertTrue( wp_script_is( 'ppmd-mathjax', 'enqueued' ) );
		$this->assertFalse( wp_script_is( 'ppmd-mermaid', 'enqueued' ) );
		$this->assertFalse( wp_script_is( 'ppmd-hljs', 'enqueued' ) );

		$this->assertNotFalse( has_filter( 'the_content', 'wpautop' ) );
		$this->assertNotFalse( has_filter( 'the_content', 'wptexturize' ) );
		$this->assertNotFalse( has_filter( 'the_content', 'do_shortcode' ) );
		wp_reset_postdata();
	}

	public function test_other_posts_are_not_affected_by_the_content_filter_changes(): void {
		wp_set_current_user( 1 );
		$plain           = $this->post();
		$GLOBALS['post'] = get_post( $plain );
		setup_postdata( $GLOBALS['post'] );
		$out = apply_filters( 'the_content', 'Line one' . "\n\n" . 'Line "two"' );
		$this->assertStringContainsString( '<p>Line one</p>', $out );
		$this->assertStringContainsString( '&#8220;two&#8221;', $out );
		wp_reset_postdata();
	}

	public function test_rerender_regenerates_from_stored_source(): void {
		wp_set_current_user( 1 );
		$id = $this->post();
		Storage::save_source( $id, '# Again' );
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_content' => 'garbage' ), array( 'ID' => $id ) );
		clean_post_cache( $id );
		$this->assertSame( $id, Storage::rerender( $id ) );
		$this->assertStringContainsString( '<h1 id="again">Again</h1>', $this->content( $id ) );
	}

	public function test_posts_without_markdown_are_left_alone(): void {
		wp_set_current_user( 1 );
		$id = $this->post();
		wp_update_post(
			wp_slash(
				array(
					'ID'           => $id,
					'post_content' => '<p>Hand written *not markdown*</p>',
				)
			)
		);
		$this->assertSame( '<p>Hand written *not markdown*</p>', $this->content( $id ) );
		$this->assertFalse( Meta::is_managed( $id ) );
	}
}
