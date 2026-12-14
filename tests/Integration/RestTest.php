<?php
declare(strict_types=1);

namespace PPMD\Tests\Integration;

use PHPUnit\Framework\TestCase;
use PPMD\Meta;

final class RestTest extends TestCase {

	/** @var list<int> */
	private array $posts = array();

	protected function tearDown(): void {
		foreach ( $this->posts as $id ) {
			wp_delete_post( $id, true );
		}
		wp_set_current_user( 0 );
	}

	private function post(): int {
		$id            = (int) wp_insert_post( array( 'post_title' => 'REST', 'post_status' => 'draft' ) );
		$this->posts[] = $id;
		return $id;
	}

	private function render( array $params ) {
		$req = new \WP_REST_Request( 'POST', '/ppmd/v1/render' );
		$req->set_body_params( $params );
		return rest_do_request( $req );
	}

	public function test_render_returns_html_features_front_matter_and_image_status(): void {
		wp_set_current_user( 1 );
		$id  = $this->post();
		$res = $this->render(
			array(
				'post_id'  => $id,
				'markdown' => "---\ntitle: From front matter\ndate: 2025-01-15\ntags: [a, b]\ndescription: Short text\n---\n\n# Heading one\n\n![x](a.png) ![y](https://example.com/y.png)\n\n\$x\$",
			)
		);
		$this->assertSame( 200, $res->get_status() );
		$d = $res->get_data();
		$this->assertStringContainsString( '<h1 id="heading-one">', $d['html'] );
		$this->assertTrue( $d['features']['math'] );
		$this->assertSame( 'Heading one', $d['title'] );
		$this->assertSame(
			array(
				'title'   => 'From front matter',
				'slug'    => 'from-front-matter',
				'excerpt' => 'Short text',
				'date'    => '2025-01-15T00:00:00',
				'tags'    => array( 'a', 'b' ),
			),
			$d['suggested']
		);
		$this->assertSame( array( 'a.png', 'https://example.com/y.png' ), array_column( $d['images'], 'ref' ) );
		$this->assertFalse( $d['images'][0]['resolved'] );
		$this->assertTrue( $d['images'][1]['remote'] );
	}

	public function test_render_leaves_out_the_repeated_title_only_when_asked(): void {
		wp_set_current_user( 1 );
		$md = "# The Title\n\nBody";
		$d  = $this->render( array( 'markdown' => $md, 'title' => 'The Title', 'drop_title' => true ) )->get_data();
		$this->assertTrue( $d['title_dropped'] );
		$this->assertStringNotContainsString( '<h1', $d['html'] );
		$this->assertSame( 'The Title', $d['title'] );
		$d = $this->render( array( 'markdown' => $md, 'title' => 'The Title', 'drop_title' => false ) )->get_data();
		$this->assertFalse( $d['title_dropped'] );
		$this->assertStringContainsString( '<h1', $d['html'] );
		$d = $this->render( array( 'markdown' => $md, 'title' => 'Other', 'drop_title' => true ) )->get_data();
		$this->assertFalse( $d['title_dropped'] );
	}

	public function test_title_falls_back_to_the_first_heading(): void {
		wp_set_current_user( 1 );
		$d = $this->render( array( 'markdown' => "Intro\n\n# Real Title\n\n# Second" ) )->get_data();
		$this->assertSame( 'Real Title', $d['suggested']['title'] );
		$this->assertSame( 'real-title', $d['suggested']['slug'] );
	}

	public function test_render_is_limited_to_users_who_can_edit_and_upload(): void {
		$this->assertContains( $this->render( array( 'markdown' => '# x' ) )->get_status(), array( 401, 403 ) );

		$contributor = (int) wp_insert_user( array( 'user_login' => 'ppmd_c_' . wp_generate_password( 5, false ), 'user_pass' => wp_generate_password(), 'role' => 'contributor' ) );
		wp_set_current_user( $contributor );
		$this->assertContains( $this->render( array( 'markdown' => '# x' ) )->get_status(), array( 401, 403 ) );
		wp_set_current_user( 1 );
		wp_delete_user( $contributor );

		$id = $this->post();
		$author = (int) wp_insert_user( array( 'user_login' => 'ppmd_a_' . wp_generate_password( 5, false ), 'user_pass' => wp_generate_password(), 'role' => 'author' ) );
		wp_set_current_user( $author );
		$this->assertContains( $this->render( array( 'post_id' => $id, 'markdown' => '# x' ) )->get_status(), array( 401, 403 ), "another user's post" );
		wp_set_current_user( 1 );
		wp_delete_user( $author );
	}

	public function test_render_applies_the_same_html_rules_as_saving(): void {
		$author = (int) wp_insert_user( array( 'user_login' => 'ppmd_a2_' . wp_generate_password( 5, false ), 'user_pass' => wp_generate_password(), 'role' => 'author' ) );
		wp_set_current_user( $author );
		$d = $this->render( array( 'markdown' => '<script>alert(1)</script> ok' ) )->get_data();
		$this->assertStringNotContainsString( '<script', $d['html'] );
		wp_set_current_user( 1 );
		$d = $this->render( array( 'markdown' => '<div data-x="1">raw</div>' ) )->get_data();
		$this->assertStringContainsString( 'data-x="1"', $d['html'] );
		wp_delete_user( $author );
	}

	public function test_render_rejects_bad_input(): void {
		wp_set_current_user( 1 );
		add_filter( 'ppmd_max_source_bytes', static fn() => 2048 );
		$this->assertSame( 413, $this->render( array( 'markdown' => str_repeat( 'a', 5000 ) ) )->get_status() );
		remove_all_filters( 'ppmd_max_source_bytes' );
	}

	public function test_info_reports_status(): void {
		wp_set_current_user( 1 );
		$id = $this->post();
		$req = new \WP_REST_Request( 'GET', "/ppmd/v1/posts/{$id}" );
		$d   = rest_do_request( $req )->get_data();
		$this->assertFalse( $d['managed'] );
		\PPMD\Storage::save_source( $id, '# Hi' );
		$d = rest_do_request( $req )->get_data();
		$this->assertTrue( $d['managed'] );
		$this->assertFalse( $d['outdated'] );
		$this->assertSame( array(), $d['images'] );
	}

	public function test_image_route_requires_an_uploaded_file(): void {
		wp_set_current_user( 1 );
		$id  = $this->post();
		$req = new \WP_REST_Request( 'POST', "/ppmd/v1/posts/{$id}/images" );
		$req->set_body_params( array( 'path' => 'a.png' ) );
		$this->assertSame( 400, rest_do_request( $req )->get_status() );
		$req = new \WP_REST_Request( 'POST', "/ppmd/v1/posts/{$id}/images" );
		$req->set_body_params( array( 'path' => 'http://127.0.0.1/a.png', 'remote' => true ) );
		$this->assertSame( 400, rest_do_request( $req )->get_status() );
	}

	public function test_meta_is_exposed_to_the_editor(): void {
		wp_set_current_user( 1 );
		$id  = $this->post();
		$req = new \WP_REST_Request( 'GET', "/wp/v2/posts/{$id}" );
		$req->set_param( 'context', 'edit' );
		$meta = rest_do_request( $req )->get_data()['meta'];
		$this->assertArrayHasKey( Meta::SOURCE, $meta );
		$this->assertArrayHasKey( Meta::FILE, $meta );
		$this->assertArrayHasKey( Meta::IMPORTED, $meta );
		$this->assertArrayNotHasKey( Meta::IMAGES, $meta );
		$this->assertArrayNotHasKey( Meta::HASH, $meta );
	}
}
