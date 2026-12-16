<?php
declare(strict_types=1);

namespace PPMD\Tests\Integration;

use PHPUnit\Framework\TestCase;
use PPMD\LinkIndex;
use PPMD\Meta;
use PPMD\Storage;

final class LinkTest extends TestCase {

	/** @var list<int> */
	private array $posts = array();
	private int $admin   = 0;

	protected function setUp(): void {
		$this->admin = (int) wp_insert_user(
			array(
				'user_login' => 'ppmd_links_' . wp_generate_password( 6, false ),
				'user_pass'  => wp_generate_password(),
				'role'       => 'administrator',
			)
		);
		wp_set_current_user( $this->admin );
	}

	/** Addresses made from the slug, whatever the site's permalink settings. */
	public function pretty_links( string $url, \WP_Post $post ): string {
		return home_url( '/' . $post->post_name . '/' );
	}

	protected function tearDown(): void {
		remove_filter( 'post_link', array( $this, 'pretty_links' ) );
		foreach ( $this->posts as $id ) {
			wp_delete_post( $id, true );
		}
		$this->posts = array();
		wp_set_current_user( 0 );
		wp_delete_user( $this->admin );
	}

	private function page( string $path, string $markdown, string $slug = '' ): int {
		$id = (int) wp_insert_post(
			array(
				'post_title'  => 'PPMD link test ' . $path,
				'post_name'   => $slug,
				'post_status' => 'draft',
				'post_author' => $this->admin,
			)
		);
		$this->posts[] = $id;
		update_post_meta( $id, Meta::PATH, $path );
		$result = Storage::save_source( $id, $markdown );
		$this->assertNotInstanceOf( \WP_Error::class, $result );
		return $id;
	}

	private function content( int $id ): string {
		clean_post_cache( $id );
		return (string) get_post_field( 'post_content', $id, 'raw' );
	}

	public function test_links_resolve_once_the_target_exists(): void {
		$a = $this->page( 'docs/a.md', "[to b](b.md#part) and [gone](missing.md)\n", 'ppmd-link-a' );
		$this->assertStringContainsString( 'href="b.md#part"', $this->content( $a ) );
		$this->assertSame( '1', get_post_meta( $a, Meta::BROKEN, true ) );

		$b = $this->page( 'docs/b.md', "# B\n", 'ppmd-link-b' );
		$html = $this->content( $a );
		$this->assertStringContainsString( 'href="' . get_permalink( $b ) . '#part"', $html );
		$this->assertStringContainsString( 'href="missing.md"', $html );
		$this->assertContains( (string) $b, array_map( 'strval', get_post_meta( $a, Meta::LINKS_TO ) ) );

		$state = LinkIndex::state( $a );
		$this->assertTrue( $state[0]['resolved'] );
		$this->assertSame( $b, $state[0]['id'] );
		$this->assertFalse( $state[1]['resolved'] );
	}

	public function test_links_follow_a_changed_slug_and_a_removed_target(): void {
		add_filter( 'post_link', array( $this, 'pretty_links' ), 10, 2 );
		$b = $this->page( 'docs/b.md', "# B\n", 'ppmd-link-b' );
		$a = $this->page( 'docs/a.md', "[b](b.md)\n", 'ppmd-link-a' );
		$this->assertStringContainsString( 'href="' . get_permalink( $b ) . '"', $this->content( $a ) );
		$this->assertStringContainsString( '/ppmd-link-b/', $this->content( $a ) );
		$this->assertSame( '', (string) get_post_meta( $a, Meta::BROKEN, true ) );

		wp_update_post(
			array(
				'ID'        => $b,
				'post_name' => 'ppmd-link-b-renamed',
			)
		);
		$this->assertStringContainsString( 'ppmd-link-b-renamed', $this->content( $a ) );

		wp_trash_post( $b );
		$this->assertStringContainsString( 'href="b.md"', $this->content( $a ) );
		$this->assertSame( '1', get_post_meta( $a, Meta::BROKEN, true ) );
	}

	public function test_chosen_target_is_used_for_a_link_that_matches_nothing(): void {
		$c = $this->page( 'other/c.md', "# C\n", 'ppmd-link-c' );
		$a = $this->page( 'docs/a.md', "[x](missing.md#top)\n", 'ppmd-link-a' );
		$this->assertStringContainsString( 'href="missing.md#top"', $this->content( $a ) );

		update_post_meta( $a, Meta::LINKS, array( 'missing.md' => $c ) );
		Storage::rerender( $a );
		$this->assertStringContainsString( 'href="' . get_permalink( $c ) . '#top"', $this->content( $a ) );
		$this->assertSame( '', (string) get_post_meta( $a, Meta::BROKEN, true ) );
	}

	public function test_a_path_is_resolved_from_the_folder_of_the_linking_file(): void {
		$root  = $this->page( 'index.md', "# Index\n", 'ppmd-link-index' );
		$other = $this->page( 'docs/index.md', "# Docs\n", 'ppmd-link-docs' );
		$a     = $this->page( 'docs/a.md', "[up](../index.md) [here](index.md)\n", 'ppmd-link-a' );
		$html  = $this->content( $a );
		$this->assertStringContainsString( 'href="' . get_permalink( $root ) . '"', $html );
		$this->assertStringContainsString( 'href="' . get_permalink( $other ) . '"', $html );
	}

	public function test_deferred_saves_are_resolved_by_one_pass(): void {
		LinkIndex::defer( true );
		try {
			$a = $this->page( 'docs/a.md', "[b](b.md)\n", 'ppmd-link-a' );
			$b = $this->page( 'docs/b.md', "# B\n", 'ppmd-link-b' );
		} finally {
			LinkIndex::defer( false );
		}
		$this->assertStringContainsString( 'href="b.md"', $this->content( $a ) );
		$this->assertSame( 1, LinkIndex::refresh_waiting_for( array( $b ) ) );
		$this->assertStringContainsString( 'href="' . get_permalink( $b ) . '"', $this->content( $a ) );
	}

	public function test_a_rest_save_with_a_path_stores_its_own_render_and_resolves_waiting_posts(): void {
		$waiting = $this->page( 'docs/w.md', "[to new](new.md)\n", 'ppmd-link-w' );
		$this->assertSame( '1', get_post_meta( $waiting, Meta::BROKEN, true ) );

		$req = new \WP_REST_Request( 'POST', '/wp/v2/posts' );
		$req->set_body_params(
			array(
				'title'  => 'PPMD link test new',
				'status' => 'draft',
				'meta'   => array(
					Meta::SOURCE => "[back](w.md)\n",
					Meta::PATH   => 'docs/new.md',
				),
			)
		);
		$res = rest_do_request( $req );
		$this->assertSame( 201, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$new           = (int) $res->get_data()['id'];
		$this->posts[] = $new;

		$this->assertSame( (string) \PPMD\Markdown\Renderer::VERSION, (string) get_post_meta( $new, Meta::VERSION, true ) );
		$this->assertTrue( LinkIndex::state( $new )[0]['resolved'] );
		$this->assertStringContainsString( 'href="' . get_permalink( $new ) . '"', $this->content( $waiting ) );
	}

	public function test_only_posts_waiting_for_a_path_are_generated_again(): void {
		$wants_b = $this->page( 'docs/a.md', "[b](b.md)\n", 'ppmd-link-a' );
		$wants_z = $this->page( 'docs/y.md', "[z](z.md)\n", 'ppmd-link-y' );
		$this->assertSame( array( 'docs/b.md' ), get_post_meta( $wants_b, Meta::WANTED ) );

		$saved = array();
		$count = static function ( int $id ) use ( &$saved ): void {
			$saved[] = $id;
		};
		add_action( 'wp_after_insert_post', $count );
		try {
			$b = $this->page( 'docs/b.md', "# B\n", 'ppmd-link-b' );
			$this->assertContains( $wants_b, $saved, 'the post waiting for docs/b.md is generated again' );
			$this->assertNotContains( $wants_z, $saved, 'a post waiting for another path is left alone' );

			// Deleting something that is not an imported post generates nothing again.
			$saved = array();
			$other = (int) wp_insert_post(
				array(
					'post_title'  => 'PPMD plain',
					'post_status' => 'draft',
				)
			);
			$saved = array();
			wp_delete_post( $other, true );
			$this->assertSame( array(), $saved );
		} finally {
			remove_action( 'wp_after_insert_post', $count );
		}
		$this->assertSame( array(), get_post_meta( $wants_b, Meta::WANTED ) );
		$this->assertStringContainsString( 'href="' . get_permalink( $b ) . '"', $this->content( $wants_b ) );
	}
}
