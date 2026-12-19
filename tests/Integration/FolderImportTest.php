<?php
declare(strict_types=1);

namespace PPMD\Tests\Integration;

use PHPUnit\Framework\TestCase;
use PPMD\FolderImporter;
use PPMD\ImageImporter;
use PPMD\Meta;

final class FolderImportTest extends TestCase {

	private int $admin = 0;
	private string $dir = '';
	/** @var list<int> */
	private array $posts = array();

	protected function setUp(): void {
		$this->admin = (int) wp_insert_user(
			array(
				'user_login' => 'ppmd_folder_' . wp_generate_password( 6, false ),
				'user_pass'  => wp_generate_password(),
				'role'       => 'administrator',
			)
		);
		wp_set_current_user( $this->admin );
		$run       = wp_generate_password( 8, false );
		$this->dir = sys_get_temp_dir() . '/ppmd-folder-' . $run;
		$top       = $this->dir . '/notes';
		mkdir( $top . '/docs/img', 0777, true );
		mkdir( $top . '/__MACOSX', 0777, true );
		// Bytes no other test used, so the image is really uploaded.
		$png = (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/mascot.png' );
		file_put_contents( $top . '/docs/img/p.png', $png . $run );
		file_put_contents( $top . '/index.md', "# Index {$run}\n\n[Guide](docs/guide.md#a) [Nope](nope.md)\n" );
		file_put_contents( $top . '/docs/guide.md', "# Guide {$run}\n\n![p](img/p.png) ![gone](img/gone.png)\n\n[Up](../index.md)\n" );
		file_put_contents( $top . '/__MACOSX/._index.md', 'junk' );
	}

	protected function tearDown(): void {
		foreach ( $this->posts as $id ) {
			foreach ( ImageImporter::map( $id ) as $entry ) {
				wp_delete_attachment( (int) $entry['id'], true );
			}
			wp_delete_post( $id, true );
		}
		wp_set_current_user( 0 );
		wp_delete_user( $this->admin );
		exec( 'rm -rf ' . escapeshellarg( $this->dir ) );
	}

	private function content( int $id ): string {
		clean_post_cache( $id );
		return (string) get_post_field( 'post_content', $id, 'raw' );
	}

	public function test_scan_uses_the_folder_name_as_prefix_and_skips_junk(): void {
		$scan = ( new FolderImporter( $this->dir . '/notes' ) )->scan();
		$this->assertSame( 'notes', $scan['prefix'] );
		$this->assertSame( array( 'docs/guide.md', 'index.md' ), array_keys( $scan['markdowns'] ) );
		$this->assertSame( array( 'docs/img/p.png' ), array_keys( $scan['images'] ) );
		$this->assertSame( 'renamed', ( new FolderImporter( $this->dir . '/notes', null, '/renamed/' ) )->scan()['prefix'] );
		$this->assertSame( 'other/name', FolderImporter::clean_prefix( '/other/./name/' ) );
		$this->assertSame( 'a/b', FolderImporter::clean_prefix( '../a/../b' ) );
	}

	public function test_a_folder_is_imported_with_images_and_links(): void {
		$out = ( new FolderImporter( $this->dir . '/notes' ) )->run( array( 'remote' => false ) );
		$this->assertIsArray( $out );
		$ids         = array_column( $out['files'], 'id', 'path' );
		$this->posts = array_values( $ids );
		$this->assertSame( array( 'notes/docs/guide.md', 'notes/index.md' ), array_keys( $ids ) );
		$this->assertSame( array(), $out['failed'] );
		$this->assertSame( 1, $out['images']['uploaded'] );
		$this->assertSame( array( 'notes/docs/guide.md: img/gone.png' ), $out['images']['missing'] );

		$index = $this->content( $ids['notes/index.md'] );
		$guide = $this->content( $ids['notes/docs/guide.md'] );
		$this->assertStringContainsString( 'href="' . get_permalink( $ids['notes/docs/guide.md'] ) . '#a"', $index );
		$this->assertStringContainsString( 'href="nope.md"', $index );
		$this->assertStringContainsString( 'href="' . get_permalink( $ids['notes/index.md'] ) . '"', $guide );
		$this->assertMatchesRegularExpression( '#<img[^>]+src="[^"]*/uploads/[^"]*p[^"]*\.png"#', $guide );
		$this->assertTrue( is_file( $this->dir . '/notes/docs/img/p.png' ), 'the source image is left in place' );

		$plan = ( new FolderImporter( $this->dir . '/notes' ) )->plan( 'post' );
		$this->assertSame( $ids['notes/docs/guide.md'], $plan[0]['existing']['id'] );

		$again = ( new FolderImporter( $this->dir . '/notes' ) )->run( array( 'existing' => 'skip' ) );
		$this->assertSame( array( 'skipped', 'skipped' ), array_column( $again['files'], 'status' ) );
	}

	public function test_the_front_matter_image_becomes_the_featured_image(): void {
		$top = $this->dir . '/notes';
		file_put_contents( $top . '/docs/guide.md', "---\nfeatured_image: img/p.png\n---\n# Guide\n\ntext\n" );
		$out         = ( new FolderImporter( $top ) )->run( array( 'remote' => false ) );
		$ids         = array_column( $out['files'], 'id', 'path' );
		$this->posts = array_values( $ids );
		$this->assertSame( 1, $out['images']['uploaded'] );
		$thumb = (int) get_post_thumbnail_id( $ids['notes/docs/guide.md'] );
		$this->assertGreaterThan( 0, $thumb );
		$this->assertSame( $thumb, (int) ImageImporter::map( $ids['notes/docs/guide.md'] )['img/p.png']['id'] );
		$this->assertSame( 0, (int) get_post_thumbnail_id( $ids['notes/index.md'] ) );
	}

	public function test_a_zip_is_imported(): void {
		if ( ! class_exists( \ZipArchive::class ) ) {
			$this->markTestSkipped( 'No zip extension.' );
		}
		$zip_path = $this->dir . '/notes.zip';
		$zip      = new \ZipArchive();
		$zip->open( $zip_path, \ZipArchive::CREATE );
		$zip->addFile( $this->dir . '/notes/index.md', 'notes/index.md' );
		$zip->addFile( $this->dir . '/notes/docs/guide.md', 'notes/docs/guide.md' );
		$zip->addFromString( '../evil.md', '# Evil' );
		$zip->close();

		$out         = ( new FolderImporter( $zip_path ) )->run( array( 'remote' => false ) );
		$this->posts = array_column( $out['files'], 'id' );
		$this->assertSame( array( 'notes/docs/guide.md', 'notes/index.md' ), array_column( $out['files'], 'path' ) );
		$this->assertSame( 'notes/docs/guide.md', get_post_meta( $this->posts[0], Meta::PATH, true ) );
		$this->assertFalse( is_file( dirname( $this->dir ) . '/evil.md' ) );
	}

	public function test_a_zip_without_a_top_folder_uses_its_own_name(): void {
		if ( ! class_exists( \ZipArchive::class ) ) {
			$this->markTestSkipped( 'No zip extension.' );
		}
		$zip_path = $this->dir . '/flat-project.zip';
		$zip      = new \ZipArchive();
		$zip->open( $zip_path, \ZipArchive::CREATE );
		$zip->addFile( $this->dir . '/notes/index.md', 'index.md' );
		$zip->addFile( $this->dir . '/notes/docs/guide.md', 'docs/guide.md' );
		$zip->close();
		$scan = ( new FolderImporter( $zip_path ) )->scan();
		$this->assertSame( 'flat-project', $scan['prefix'] );
		$this->assertSame( array( 'docs/guide.md', 'index.md' ), array_keys( $scan['markdowns'] ) );
	}

	public function test_two_projects_with_the_same_file_names_stay_apart(): void {
		$second = $this->dir . '/project2';
		exec( 'cp -R ' . escapeshellarg( $this->dir . '/notes' ) . ' ' . escapeshellarg( $second ) );
		$one = ( new FolderImporter( $this->dir . '/notes' ) )->run( array( 'remote' => false ) );
		$two = ( new FolderImporter( $second ) )->run( array( 'remote' => false ) );
		$this->posts = array_merge( array_column( $one['files'], 'id' ), array_column( $two['files'], 'id' ) );

		$this->assertSame( array( 'created', 'created' ), array_column( $two['files'], 'status' ) );
		$this->assertSame( array( 'project2/docs/guide.md', 'project2/index.md' ), array_column( $two['files'], 'path' ) );
		$this->assertCount( 4, array_unique( $this->posts ) );

		// Each project's links stay inside the project.
		$one_ids = array_column( $one['files'], 'id', 'path' );
		$two_ids = array_column( $two['files'], 'id', 'path' );
		$this->assertStringContainsString( 'href="' . get_permalink( $one_ids['notes/docs/guide.md'] ) . '#a"', $this->content( $one_ids['notes/index.md'] ) );
		$this->assertStringContainsString( 'href="' . get_permalink( $two_ids['project2/docs/guide.md'] ) . '#a"', $this->content( $two_ids['project2/index.md'] ) );

		// A renamed folder matches the earlier posts when given its old name.
		rename( $second, $this->dir . '/project2-renamed' );
		$plan = ( new FolderImporter( $this->dir . '/project2-renamed', null, 'project2' ) )->plan( 'post' );
		$this->assertSame( $two_ids['project2/docs/guide.md'], $plan[0]['existing']['id'] );
		$this->assertNull( ( new FolderImporter( $this->dir . '/project2-renamed' ) )->plan( 'post' )[0]['existing'] );
	}
}
