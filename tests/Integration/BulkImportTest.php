<?php
declare(strict_types=1);

namespace PPMD\Tests\Integration;

use PHPUnit\Framework\TestCase;
use PPMD\LinkIndex;
use PPMD\Meta;

final class BulkImportTest extends TestCase {

	/** @var list<int> */
	private array $posts = array();
	private int $admin   = 0;
	private int $author  = 0;

	protected function setUp(): void {
		$this->admin = (int) wp_insert_user(
			array(
				'user_login' => 'ppmd_bulk_' . wp_generate_password( 6, false ),
				'user_pass'  => wp_generate_password(),
				'role'       => 'administrator',
			)
		);
		wp_set_current_user( $this->admin );
	}

	protected function tearDown(): void {
		LinkIndex::defer( false );
		foreach ( $this->posts as $id ) {
			wp_delete_post( $id, true );
		}
		$this->posts = array();
		wp_set_current_user( 0 );
		wp_delete_user( $this->admin );
		if ( $this->author ) {
			wp_delete_user( $this->author );
		}
	}

	private function call( string $route, array $params ) {
		$req = new \WP_REST_Request( 'POST', '/ppmd/v1' . $route );
		$req->set_body_params( $params );
		return rest_do_request( $req );
	}

	private function import( string $path, string $markdown, array $extra = array() ): array {
		$res = $this->call( '/import', array( 'path' => $path, 'markdown' => $markdown ) + $extra );
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$data          = $res->get_data();
		$this->posts[] = $data['id'];
		return $data;
	}

	private function content( int $id ): string {
		clean_post_cache( $id );
		return (string) get_post_field( 'post_content', $id, 'raw' );
	}

	public function test_files_are_imported_as_drafts_and_links_are_resolved_at_the_end(): void {
		$a = $this->import( 'docs/a.md', "---\ntitle: Alpha\ntags: [one]\n---\n\n[to b](b.md#x) [away](../gone.md) ![i](img/p.png)\n" );
		$b = $this->import( 'docs/b.md', "# Bee\n\n[back](a.md)\n" );

		$this->assertSame( 'created', $a['status'] );
		$this->assertSame( 'Alpha', $a['title'] );
		$this->assertSame( 'draft', get_post_status( $a['id'] ) );
		$this->assertSame( 'post', get_post_type( $a['id'] ) );
		$this->assertSame( 'docs/a.md', get_post_meta( $a['id'], Meta::PATH, true ) );
		$this->assertSame( 'a.md', get_post_meta( $a['id'], Meta::FILE, true ) );
		$this->assertSame( array( 'one' ), wp_get_post_terms( $a['id'], 'post_tag', array( 'fields' => 'names' ) ) );
		$this->assertSame( array( 'img/p.png' ), array_column( $a['images'], 'ref' ) );
		$this->assertSame( 'bee', $b['slug'] );
		// Nothing is resolved while the import runs.
		$this->assertStringContainsString( 'href="b.md#x"', $this->content( $a['id'] ) );

		$res = $this->call( '/import/finish', array( 'ids' => array( $a['id'], $b['id'] ), 'others' => true, 'skip' => array( $a['id'], $b['id'] ) ) );
		$this->assertSame( 200, $res->get_status() );
		$d = $res->get_data();
		$this->assertSame( array(), $d['failed'] );

		$html = $this->content( $a['id'] );
		$this->assertStringContainsString( 'href="' . get_permalink( $b['id'] ) . '#x"', $html );
		$this->assertStringContainsString( 'href="../gone.md"', $html );
		$this->assertStringContainsString( 'href="' . get_permalink( $a['id'] ) . '"', $this->content( $b['id'] ) );

		$links = array_column( $d['posts'], 'links', 'id' );
		$this->assertTrue( $links[ $a['id'] ][0]['resolved'] );
		$this->assertFalse( $links[ $a['id'] ][1]['resolved'] );
		$this->assertSame( array(), array_values( array_filter( $links[ $b['id'] ], static fn( $l ) => ! $l['resolved'] ) ) );
	}

	public function test_the_front_matter_author_is_found_by_login_email_or_display_name(): void {
		$tag    = strtolower( wp_generate_password( 6, false ) );
		$users  = array();
		$logins = array(
			'login' => "ppmd_a_{$tag}",
			'email' => "ppmd_b_{$tag}",
			'name'  => "ppmd_c_{$tag}",
		);
		foreach ( $logins as $k => $login ) {
			$users[ $k ] = (int) wp_insert_user(
				array(
					'user_login'   => $login,
					'user_email'   => "{$login}@example.com",
					'user_pass'    => wp_generate_password(),
					'role'         => 'author',
					'display_name' => 'name' === $k ? "Pat Display {$tag}" : $login,
				)
			);
		}
		$a = $this->import( 'a/login.md', "---\nauthor: {$logins['login']}\n---\n# One\n" );
		$b = $this->import( 'a/email.md', "---\nauthor: ppmd_b_{$tag}@example.com\n---\n# Two\n" );
		$c = $this->import( 'a/name.md', "---\nauthor: Pat Display {$tag}\n---\n# Three\n" );
		$d = $this->import( 'a/none.md', "---\nauthor: nobody-{$tag}\n---\n# Four\n" );
		$this->assertSame( $users['login'], (int) get_post_field( 'post_author', $a['id'] ) );
		$this->assertSame( $users['email'], (int) get_post_field( 'post_author', $b['id'] ) );
		$this->assertSame( $users['name'], (int) get_post_field( 'post_author', $c['id'] ) );
		$this->assertSame( $this->admin, (int) get_post_field( 'post_author', $d['id'] ) );
		$this->assertStringContainsString( "nobody-{$tag}", $d['notes'][0] );

		// Someone who may not edit other people's posts cannot hand a post to another user.
		wp_set_current_user( $users['login'] );
		$e = $this->import( 'a/denied.md', "---\nauthor: {$logins['email']}\n---\n# Five\n" );
		$this->assertSame( $users['login'], (int) get_post_field( 'post_author', $e['id'] ) );
		$this->assertNotSame( array(), $e['notes'] );
		wp_set_current_user( $this->admin );

		foreach ( $users as $uid ) {
			wp_delete_user( $uid );
		}
	}

	public function test_a_file_that_was_imported_before_is_updated_or_skipped(): void {
		$a = $this->import( 'docs/a.md', "# One\n\nfirst\n", array( 'post_type' => 'page' ) );
		$this->assertSame( 'page', get_post_type( $a['id'] ) );

		$skipped = $this->import( 'docs/a.md', "# One\n\nsecond\n", array( 'existing' => 'skip' ) );
		$this->assertSame( 'skipped', $skipped['status'] );
		$this->assertSame( $a['id'], $skipped['id'] );
		$this->assertStringContainsString( 'first', $this->content( $a['id'] ) );

		wp_update_post( array( 'ID' => $a['id'], 'post_title' => 'Edited in WordPress' ) );
		$updated = $this->import( 'docs/a.md', "# One\n\nsecond\n" );
		$this->assertSame( 'updated', $updated['status'] );
		$this->assertSame( $a['id'], $updated['id'] );
		$this->assertStringContainsString( 'second', $this->content( $a['id'] ) );
		$this->assertSame( 'Edited in WordPress', get_the_title( $a['id'] ) );

		$res   = $this->call(
			'/import/plan',
			array(
				'files' => array(
					array( 'path' => 'docs/a.md', 'markdown' => "# One\n" ),
					array( 'path' => 'docs/new-file.md', 'markdown' => "---\nslug: custom-slug\n---\n# Two\n" ),
					array( 'path' => 'docs/plain_name.md', 'markdown' => 'text' ),
				),
			)
		);
		$files = $res->get_data()['files'];
		$this->assertSame( $a['id'], $files[0]['existing']['id'] );
		$this->assertSame( 'page', $files[0]['existing']['type'] );
		$this->assertNull( $files[1]['existing'] );
		$this->assertSame( 'custom-slug', $files[1]['slug'] );
		$this->assertSame( 'plain_name', $files[2]['slug'] );
		$this->assertSame( 'Plain Name', $files[2]['title'] );
	}

	public function test_a_link_can_be_pointed_at_another_post(): void {
		$a = $this->import( 'a.md', "[x](missing.md#top)\n" );
		$c = $this->import( 'c.md', "# C\n" );
		$this->call( '/import/finish', array( 'ids' => array( $a['id'], $c['id'] ) ) );
		$this->assertStringContainsString( 'href="missing.md#top"', $this->content( $a['id'] ) );

		$res = $this->call( "/posts/{$a['id']}/links", array( 'ref' => 'missing.md#top', 'target' => $c['id'] ) );
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$this->assertStringContainsString( 'href="' . get_permalink( $c['id'] ) . '#top"', $this->content( $a['id'] ) );
		$this->assertTrue( $res->get_data()['links'][0]['resolved'] );
		$this->assertSame( 'C', $res->get_data()['links'][0]['title'] );

		$res = $this->call( "/posts/{$a['id']}/links", array( 'ref' => 'missing.md#top', 'target' => 0 ) );
		$this->assertFalse( $res->get_data()['links'][0]['resolved'] );
		$this->assertStringContainsString( 'href="missing.md#top"', $this->content( $a['id'] ) );

		$res = $this->call( "/posts/{$a['id']}/links", array( 'ref' => 'missing.md', 'target' => 99999999 ) );
		$this->assertSame( 400, $res->get_status() );
	}

	public function test_render_route_reports_links_for_the_dialog(): void {
		$c   = $this->import( 'docs/c.md', "# C\n" );
		$res = $this->call(
			'/render',
			array(
				'markdown' => "[ok](c.md) [no](d.md) [pick](e.md)\n",
				'path'     => 'docs/x.md',
				'links'    => array( 'e.md' => $c['id'] ),
			)
		);
		$links = $res->get_data()['links'];
		$this->assertSame( array( true, false, true ), array_column( $links, 'resolved' ) );
		$this->assertSame( array( 'c.md', 'd.md', 'e.md' ), array_column( $links, 'key' ) );
		$this->assertSame( $c['id'], $links[0]['id'] );
	}

	public function test_a_contributor_cannot_import(): void {
		$this->author = (int) wp_insert_user(
			array(
				'user_login' => 'ppmd_contrib_' . wp_generate_password( 6, false ),
				'user_pass'  => wp_generate_password(),
				'role'       => 'contributor',
			)
		);
		wp_set_current_user( $this->author );
		$res = $this->call( '/import', array( 'path' => 'a.md', 'markdown' => '# A' ) );
		$this->assertContains( $res->get_status(), array( 401, 403 ) );
	}
}
