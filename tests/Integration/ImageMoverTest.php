<?php
declare(strict_types=1);

namespace PPMD\Tests\Integration;

use PHPUnit\Framework\TestCase;
use PPMD\ImageImporter;
use PPMD\Storage;

final class ImageMoverTest extends TestCase {

	use UniqueImages;

	/** @var list<int> */
	private array $posts = array();
	/** @var list<string> */
	private array $tmp = array();

	protected function setUp(): void {
		wp_set_current_user( 1 );
	}

	protected function tearDown(): void {
		foreach ( $this->posts as $id ) {
			foreach ( get_children( array( 'post_parent' => $id, 'post_type' => 'attachment', 'fields' => 'ids' ) ) as $att ) {
				wp_delete_attachment( (int) $att, true );
			}
			wp_delete_post( $id, true );
		}
		foreach ( $this->tmp as $f ) {
			if ( is_file( $f ) ) {
				unlink( $f );
			}
		}
		foreach ( array( 'old-slug', 'new-slug', 'sizes-old', 'sizes-new', 'one-file', 'draft-slug', 'busy-slug' ) as $dir ) {
			$path = wp_get_upload_dir()['basedir'] . '/' . $dir;
			if ( is_dir( $path ) ) {
				array_map( 'unlink', glob( $path . '/*' ) ?: array() );
				rmdir( $path );
			}
		}
		wp_set_current_user( 0 );
	}

	private function post( string $slug, string $status = 'publish' ): int {
		$id            = (int) wp_insert_post( array( 'post_title' => 'Mover', 'post_name' => $slug, 'post_status' => $status ) );
		$this->posts[] = $id;
		return $id;
	}

	private function fixture( string $name ): string {
		$f           = tempnam( sys_get_temp_dir(), 'ppmdm' );
		$this->tmp[] = $f;
		file_put_contents( $f, $this->unique( (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/' . $name ) ) );
		return $f;
	}

	private function dir( string $folder ): string {
		return wp_get_upload_dir()['basedir'] . '/' . $folder;
	}

	/** @return list<string> */
	private function files( string $folder ): array {
		$out = array_map( 'basename', glob( $this->dir( $folder ) . '/*' ) ?: array() );
		sort( $out );
		return $out;
	}

	private function content( int $id ): string {
		clean_post_cache( $id );
		return (string) get_post_field( 'post_content', $id, 'raw' );
	}

	public function test_a_png_and_an_svg_are_one_file_each(): void {
		$id = $this->post( 'one-file' );
		$a  = ImageImporter::import_file( $id, 'mascot.png', $this->fixture( 'mascot.png' ), 'mascot.png' );
		$b  = ImageImporter::import_file( $id, 'mascot_cartoon.svg', $this->fixture( 'mascot_cartoon.svg' ), 'mascot_cartoon.svg' );
		$this->assertIsArray( $a, is_wp_error( $a ) ? $a->get_error_message() : '' );
		$this->assertIsArray( $b );
		$this->assertSame( array( 'mascot.png', 'mascot_cartoon.svg' ), $this->files( 'one-file' ), 'no 150, 300 or 768 pixel copies' );
		$this->assertSame( array(), wp_get_attachment_metadata( $a['id'] )['sizes'] ?? array() );

		// Used three times in the Markdown, still two attachments and two files.
		Storage::save_source( $id, "![A](mascot.png)\n\n![B](mascot.png)\n\n![C](./mascot.png) ![D](mascot_cartoon.svg) ![E](mascot_cartoon.svg)" );
		$this->assertCount( 2, get_children( array( 'post_parent' => $id, 'post_type' => 'attachment' ) ) );
		$this->assertSame( array( 'mascot.png', 'mascot_cartoon.svg' ), $this->files( 'one-file' ) );
		$this->assertSame( 3, substr_count( $this->content( $id ), $a['url'] ) );
		$this->assertStringNotContainsString( 'srcset', $this->content( $id ) );
	}

	public function test_resized_copies_can_be_switched_back_on(): void {
		add_filter( 'ppmd_generate_image_sizes', '__return_true' );
		$id = $this->post( 'sizes-old' );
		ImageImporter::import_file( $id, 'mascot.png', $this->fixture( 'mascot.png' ), 'mascot.png' );
		remove_filter( 'ppmd_generate_image_sizes', '__return_true' );
		$this->assertGreaterThan( 1, count( $this->files( 'sizes-old' ) ) );
	}

	public function test_changing_the_slug_moves_the_images_and_updates_the_html(): void {
		$id  = $this->post( 'old-slug' );
		$png = ImageImporter::import_file( $id, 'mascot.png', $this->fixture( 'mascot.png' ), 'mascot.png' );
		$svg = ImageImporter::import_file( $id, 'mascot_cartoon.svg', $this->fixture( 'mascot_cartoon.svg' ), 'mascot_cartoon.svg' );
		Storage::save_source( $id, "![A](mascot.png)\n\n![B](mascot_cartoon.svg)" );
		$this->assertStringContainsString( '/uploads/old-slug/mascot.png', $this->content( $id ) );

		wp_update_post( wp_slash( array( 'ID' => $id, 'post_name' => 'new-slug' ) ) );

		$this->assertSame( array( 'mascot.png', 'mascot_cartoon.svg' ), $this->files( 'new-slug' ) );
		$this->assertDirectoryDoesNotExist( $this->dir( 'old-slug' ), 'the empty old folder is removed' );
		$content = $this->content( $id );
		$this->assertStringContainsString( '/uploads/new-slug/mascot.png', $content );
		$this->assertStringContainsString( '/uploads/new-slug/mascot_cartoon.svg', $content );
		$this->assertStringNotContainsString( 'old-slug', $content );
		$this->assertSame( 'new-slug/mascot.png', get_post_meta( $png['id'], '_wp_attached_file', true ) );
		$this->assertSame( 'new-slug/mascot.png', wp_get_attachment_metadata( $png['id'] )['file'] );
		$this->assertFileExists( get_attached_file( $svg['id'] ) );
		$this->assertStringContainsString( '/new-slug/mascot_cartoon.svg', wp_get_attachment_url( $svg['id'] ) );
	}

	public function test_resized_copies_move_with_the_original(): void {
		add_filter( 'ppmd_generate_image_sizes', '__return_true' );
		$id  = $this->post( 'sizes-old' );
		$png = ImageImporter::import_file( $id, 'mascot.png', $this->fixture( 'mascot.png' ), 'mascot.png' );
		remove_filter( 'ppmd_generate_image_sizes', '__return_true' );
		$this->assertIsArray( $png, is_wp_error( $png ) ? $png->get_error_message() : '' );
		$before = $this->files( 'sizes-old' );
		$this->assertGreaterThan( 1, count( $before ) );
		Storage::save_source( $id, '![x](mascot.png)' );

		wp_update_post( wp_slash( array( 'ID' => $id, 'post_name' => 'sizes-new' ) ) );
		$this->assertSame( $before, $this->files( 'sizes-new' ) );
		$this->assertDirectoryDoesNotExist( $this->dir( 'sizes-old' ) );
		foreach ( wp_get_attachment_metadata( $png['id'] )['sizes'] as $size ) {
			$this->assertFileExists( $this->dir( 'sizes-new' ) . '/' . $size['file'] );
		}
	}

	public function test_an_existing_file_with_the_same_name_is_not_overwritten(): void {
		$id = $this->post( 'old-slug' );
		ImageImporter::import_file( $id, 'mascot.png', $this->fixture( 'mascot.png' ), 'mascot.png' );
		Storage::save_source( $id, '![x](mascot.png)' );
		wp_mkdir_p( $this->dir( 'new-slug' ) );
		file_put_contents( $this->dir( 'new-slug' ) . '/mascot.png', 'someone else' );

		wp_update_post( wp_slash( array( 'ID' => $id, 'post_name' => 'new-slug' ) ) );
		$this->assertSame( 'someone else', file_get_contents( $this->dir( 'new-slug' ) . '/mascot.png' ) );
		$this->assertSame( array( 'mascot-1.png', 'mascot.png' ), $this->files( 'new-slug' ) );
		Storage::save_source( $id, '![x](mascot.png)' );
		$this->assertStringContainsString( '/new-slug/mascot-1.png', $this->content( $id ) );
	}

	public function test_images_that_belong_to_other_posts_are_left_alone(): void {
		$id    = $this->post( 'old-slug' );
		$other = $this->post( 'busy-slug' );
		$mine  = ImageImporter::import_file( $id, 'mascot.png', $this->fixture( 'mascot.png' ), 'mascot.png' );
		$att   = (int) wp_insert_attachment( array( 'post_title' => 'Foreign', 'post_mime_type' => 'image/png', 'post_status' => 'inherit' ), false, $other );
		update_post_meta( $att, '_wp_attached_file', '2026/12/foreign.png' );
		Storage::save_source( $id, '![x](mascot.png)' );
		// Pretend the Markdown maps to someone else's attachment.
		update_post_meta( $id, \PPMD\Meta::IMAGES, array( 'mascot.png' => array( 'id' => $mine['id'], 'sha256' => 'a' ), 'f.png' => array( 'id' => $att, 'sha256' => 'b' ) ) );

		wp_update_post( wp_slash( array( 'ID' => $id, 'post_name' => 'new-slug' ) ) );
		$this->assertSame( '2026/12/foreign.png', get_post_meta( $att, '_wp_attached_file', true ) );
		$this->assertSame( 'new-slug/mascot.png', get_post_meta( $mine['id'], '_wp_attached_file', true ) );
		wp_delete_attachment( $att, true );
	}

	public function test_a_draft_without_a_slug_and_a_trashed_post_do_not_move_images(): void {
		$id = $this->post( '', 'draft' );
		ImageImporter::import_file( $id, 'mascot.png', $this->fixture( 'mascot.png' ), 'mascot.png', 'draft-slug' );
		Storage::save_source( $id, '![x](mascot.png)' );
		$this->assertSame( array( 'mascot.png' ), $this->files( 'draft-slug' ), 'no slug yet: images stay where the import put them' );

		wp_update_post( wp_slash( array( 'ID' => $id, 'post_title' => 'Mover', 'post_status' => 'publish', 'post_name' => '' ) ) );
		$slug = get_post_field( 'post_name', $id );
		$this->assertSame( 'mover', substr( $slug, 0, 5 ), 'publishing gives the post a slug' );
		$this->assertFileExists( $this->dir( $slug ) . '/mascot.png', 'and the images follow it' );

		wp_trash_post( $id );
		$this->assertFileExists( $this->dir( $slug ) . '/mascot.png', 'trashing does not move them to ...__trashed' );
		$this->assertDirectoryDoesNotExist( $this->dir( $slug . '__trashed' ) );
		array_map( 'unlink', glob( $this->dir( $slug ) . '/*' ) ?: array() );
		rmdir( $this->dir( $slug ) );
	}
}
