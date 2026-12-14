<?php
declare(strict_types=1);

namespace PPMD\Tests\Integration;

use PHPUnit\Framework\TestCase;
use PPMD\ImageImporter;
use PPMD\Meta;
use PPMD\Storage;

final class ImageReuseTest extends TestCase {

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
		foreach ( array( 'reuse-a', 'reuse-b', 'reuse-a2', 'reuse-b2' ) as $dir ) {
			$path = wp_get_upload_dir()['basedir'] . '/' . $dir;
			if ( is_dir( $path ) ) {
				array_map( 'unlink', glob( $path . '/*' ) ?: array() );
				rmdir( $path );
			}
		}
		wp_set_current_user( 0 );
	}

	private function post( string $slug ): int {
		$id            = (int) wp_insert_post( array( 'post_title' => 'Reuse ' . $slug, 'post_name' => $slug, 'post_status' => 'publish' ) );
		$this->posts[] = $id;
		return $id;
	}

	private function fixture( string $name ): string {
		$f           = tempnam( sys_get_temp_dir(), 'ppmdr' );
		$this->tmp[] = $f;
		file_put_contents( $f, $this->unique( (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/' . $name ) ) );
		return $f;
	}

	private function content( int $id ): string {
		clean_post_cache( $id );
		return (string) get_post_field( 'post_content', $id, 'raw' );
	}

	/** @return list<string> */
	private function files( string $folder ): array {
		$out = array_map( 'basename', glob( wp_get_upload_dir()['basedir'] . '/' . $folder . '/*' ) ?: array() );
		sort( $out );
		return $out;
	}

	public function test_another_post_importing_the_same_file_uses_the_same_attachment(): void {
		$a  = $this->post( 'reuse-a' );
		$b  = $this->post( 'reuse-b' );
		$ra = ImageImporter::import_file( $a, 'mascot.png', $this->fixture( 'mascot.png' ), 'mascot.png' );
		$rb = ImageImporter::import_file( $b, 'pics/mascot.png', $this->fixture( 'mascot.png' ), 'mascot.png' );

		$this->assertSame( 'uploaded', $ra['status'] );
		$this->assertSame( 'reused', $rb['status'] );
		$this->assertSame( $ra['id'], $rb['id'] );
		$this->assertSame( $ra['url'], $rb['url'] );
		$this->assertSame( array( 'mascot.png' ), $this->files( 'reuse-a' ) );
		$this->assertSame( array(), $this->files( 'reuse-b' ), 'no second copy anywhere' );
		$this->assertSame( $ra['id'], ImageImporter::map( $b )['pics/mascot.png']['id'] );
		$this->assertSame( 1, ImageImporter::map( $b )['pics/mascot.png']['width'] > 0 ? 1 : 0 );

		Storage::save_source( $a, '![x](mascot.png)' );
		Storage::save_source( $b, '![y](pics/mascot.png)' );
		$this->assertStringContainsString( 'src="' . $ra['url'] . '"', $this->content( $a ) );
		$this->assertStringContainsString( 'src="' . $ra['url'] . '"', $this->content( $b ) );
		$this->assertEqualsCanonicalizing( array( $a, $b ), array_map( 'intval', get_post_meta( $ra['id'], Meta::ATTACHMENT_USERS, false ) ) );
	}

	public function test_different_bytes_with_the_same_name_are_stored_separately(): void {
		$a  = $this->post( 'reuse-a' );
		$b  = $this->post( 'reuse-b' );
		$ra = ImageImporter::import_file( $a, 'm.png', $this->fixture( 'mascot.png' ), 'm.png' );
		$rb = ImageImporter::import_file( $b, 'm.png', $this->fixture( 'mascot_cartoon.png' ), 'm.png' );
		$this->assertSame( 'uploaded', $rb['status'] );
		$this->assertNotSame( $ra['id'], $rb['id'] );
	}

	public function test_images_from_before_the_hash_was_kept_on_the_attachment_are_found_too(): void {
		$a  = $this->post( 'reuse-a' );
		$b  = $this->post( 'reuse-b' );
		$ra = ImageImporter::import_file( $a, 'mascot.png', $this->fixture( 'mascot.png' ), 'mascot.png' );
		delete_post_meta( $ra['id'], Meta::ATTACHMENT_SHA );
		delete_post_meta( $ra['id'], Meta::ATTACHMENT_USERS );

		$rb = ImageImporter::import_file( $b, 'mascot.png', $this->fixture( 'mascot.png' ), 'mascot.png' );
		$this->assertSame( 'reused', $rb['status'] );
		$this->assertSame( $ra['id'], $rb['id'] );
		$this->assertNotEmpty( get_post_meta( $ra['id'], Meta::ATTACHMENT_SHA, true ), 'hash is recorded for next time' );
		$this->assertEqualsCanonicalizing( array( $a, $b ), array_map( 'intval', get_post_meta( $ra['id'], Meta::ATTACHMENT_USERS, false ) ), 'the post that first imported it is recorded as a user' );
	}

	public function test_an_svg_is_matched_by_its_cleaned_content(): void {
		$a   = $this->post( 'reuse-a' );
		$b   = $this->post( 'reuse-b' );
		$ra  = ImageImporter::import_file( $a, 'v.svg', $this->fixture( 'mascot_cartoon.svg' ), 'v.svg' );
		$dirty = str_replace( '<svg ', '<svg onload="alert(1)" ', (string) file_get_contents( $this->fixture( 'mascot_cartoon.svg' ) ) );
		$tmp   = tempnam( sys_get_temp_dir(), 'ppmdr' );
		$this->tmp[] = $tmp;
		file_put_contents( $tmp, $dirty );
		$rb = ImageImporter::import_file( $b, 'v.svg', $tmp, 'v.svg' );
		$this->assertSame( 'reused', $rb['status'], 'the same drawing once the script is removed' );
		$this->assertSame( $ra['id'], $rb['id'] );
	}

	public function test_an_attachment_whose_file_is_gone_is_not_reused(): void {
		$a  = $this->post( 'reuse-a' );
		$b  = $this->post( 'reuse-b' );
		$ra = ImageImporter::import_file( $a, 'mascot.png', $this->fixture( 'mascot.png' ), 'mascot.png' );
		unlink( get_attached_file( $ra['id'] ) );
		$rb = ImageImporter::import_file( $b, 'mascot.png', $this->fixture( 'mascot.png' ), 'mascot.png' );
		$this->assertSame( 'uploaded', $rb['status'] );
		$this->assertNotSame( $ra['id'], $rb['id'] );
	}

	public function test_a_shared_image_stays_put_when_one_post_changes_its_slug(): void {
		$a  = $this->post( 'reuse-a' );
		$b  = $this->post( 'reuse-b' );
		$ra = ImageImporter::import_file( $a, 'mascot.png', $this->fixture( 'mascot.png' ), 'mascot.png' );
		ImageImporter::import_file( $b, 'mascot.png', $this->fixture( 'mascot.png' ), 'mascot.png' );
		Storage::save_source( $a, '![x](mascot.png)' );
		Storage::save_source( $b, '![x](mascot.png)' );

		wp_update_post( wp_slash( array( 'ID' => $a, 'post_name' => 'reuse-a2' ) ) );
		$this->assertSame( array( 'mascot.png' ), $this->files( 'reuse-a' ), 'still where post B expects it' );
		$this->assertStringContainsString( '/reuse-a/mascot.png', $this->content( $b ) );
		$this->assertFileExists( get_attached_file( $ra['id'] ) );
		$this->assertStringContainsString( '/reuse-a/mascot.png', $this->content( $a ) );
	}

	public function test_an_image_used_by_one_post_only_still_moves(): void {
		$a = $this->post( 'reuse-a' );
		ImageImporter::import_file( $a, 'mascot.png', $this->fixture( 'mascot.png' ), 'mascot.png' );
		Storage::save_source( $a, '![x](mascot.png)' );
		wp_update_post( wp_slash( array( 'ID' => $a, 'post_name' => 'reuse-a2' ) ) );
		$this->assertSame( array( 'mascot.png' ), $this->files( 'reuse-a2' ) );
		array_map( 'unlink', glob( wp_get_upload_dir()['basedir'] . '/reuse-a2/*' ) ?: array() );
		rmdir( wp_get_upload_dir()['basedir'] . '/reuse-a2' );
	}

	public function test_a_deleted_post_no_longer_blocks_a_move(): void {
		$a = $this->post( 'reuse-a' );
		$b = $this->post( 'reuse-b' );
		ImageImporter::import_file( $a, 'mascot.png', $this->fixture( 'mascot.png' ), 'mascot.png' );
		ImageImporter::import_file( $b, 'mascot.png', $this->fixture( 'mascot.png' ), 'mascot.png' );
		Storage::save_source( $a, '![x](mascot.png)' );
		wp_delete_post( $b, true );
		wp_update_post( wp_slash( array( 'ID' => $a, 'post_name' => 'reuse-a2' ) ) );
		$this->assertSame( array( 'mascot.png' ), $this->files( 'reuse-a2' ) );
		array_map( 'unlink', glob( wp_get_upload_dir()['basedir'] . '/reuse-a2/*' ) ?: array() );
		rmdir( wp_get_upload_dir()['basedir'] . '/reuse-a2' );
	}
}
