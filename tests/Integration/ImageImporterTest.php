<?php
declare(strict_types=1);

namespace PPMD\Tests\Integration;

use PHPUnit\Framework\TestCase;
use PPMD\ImageImporter;
use PPMD\Meta;
use PPMD\Storage;

final class ImageImporterTest extends TestCase {

	use UniqueImages;

	/** 1x1 PNG. */
	private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';
	/** 1x1 JPEG. */
	private const JPG = '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=';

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
		wp_set_current_user( 0 );
	}

	private function post( string $slug = 'img-test' ): int {
		$id            = (int) wp_insert_post(
			array(
				'post_title'  => 'Img test',
				'post_name'   => $slug,
				'post_status' => 'draft',
			)
		);
		$this->posts[] = $id;
		return $id;
	}

	private function tmp( string $bytes ): string {
		$f           = tempnam( sys_get_temp_dir(), 'ppmdt' );
		$this->tmp[] = $f;
		file_put_contents( $f, $this->unique( $bytes ) );
		return $f;
	}

	public function test_png_goes_to_the_slug_folder_and_is_mapped(): void {
		$id  = $this->post( 'my-page' );
		$res = ImageImporter::import_file( $id, './images/pic one.png', $this->tmp( base64_decode( self::PNG ) ), 'pic one.png' );
		$this->assertIsArray( $res, is_wp_error( $res ) ? $res->get_error_message() : '' );
		$this->assertSame( 'uploaded', $res['status'] );
		$this->assertSame( 'images/pic one.png', $res['ref'] );
		$this->assertStringContainsString( '/my-page/pic-one', $res['url'] );
		$this->assertStringEndsWith( '.png', $res['url'] );
		$this->assertSame( 1, $res['width'] );
		$this->assertSame( $id, (int) wp_get_post_parent_id( $res['id'] ) );
		$this->assertFileExists( get_attached_file( $res['id'] ) );
		$this->assertSame( 'my-page', basename( dirname( get_attached_file( $res['id'] ) ) ) );
		$this->assertSame( $res['id'], ImageImporter::map( $id )['images/pic one.png']['id'] );
	}

	public function test_same_bytes_are_reused_and_changed_bytes_get_a_new_attachment(): void {
		$id = $this->post();
		$a  = ImageImporter::import_file( $id, 'a.png', $this->tmp( base64_decode( self::PNG ) ), 'a.png' );
		$b  = ImageImporter::import_file( $id, 'a.png', $this->tmp( base64_decode( self::PNG ) ), 'a.png' );
		$this->assertSame( 'reused', $b['status'] );
		$this->assertSame( $a['id'], $b['id'] );
		$c = ImageImporter::import_file( $id, 'copy/a.png', $this->tmp( base64_decode( self::PNG ) ), 'a.png' );
		$this->assertSame( 'reused', $c['status'], 'same bytes under another path share the attachment' );
		$this->assertSame( $a['id'], $c['id'] );

		$d = ImageImporter::import_file( $id, 'a.png', $this->tmp( base64_decode( self::JPG ) ), 'a.png' );
		$this->assertSame( 'uploaded', $d['status'] );
		$this->assertNotSame( $a['id'], $d['id'] );
		$this->assertStringEndsWith( '.jpg', $d['url'], 'extension follows the content, not the name' );
		$this->assertSame( $d['id'], ImageImporter::map( $id )['a.png']['id'] );
	}

	public function test_svg_is_sanitised_and_measured(): void {
		$id  = $this->post();
		$svg = '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" width="2in" viewBox="0 0 200 100" onload="alert(1)"><script>alert(2)</script><rect width="10" height="10" onclick="x()"/><a xlink:href="javascript:alert(3)"><circle r="2"/></a></svg>';
		$res = ImageImporter::import_file( $id, 'd.svg', $this->tmp( $svg ), 'd.svg' );
		$this->assertIsArray( $res, is_wp_error( $res ) ? $res->get_error_message() : '' );
		$this->assertStringEndsWith( '.svg', $res['url'] );
		$this->assertSame( 192, $res['width'] );
		$this->assertSame( 96, $res['height'] );
		$stored = (string) file_get_contents( get_attached_file( $res['id'] ) );
		$this->assertStringNotContainsString( 'script', $stored );
		$this->assertStringNotContainsString( 'onload', $stored );
		$this->assertStringNotContainsString( 'onclick', $stored );
		$this->assertStringNotContainsString( 'javascript:', $stored );
		$this->assertSame( 'image/svg+xml', get_post_mime_type( $res['id'] ) );
	}

	public function test_an_illustrator_svg_with_namespace_entities_is_imported(): void {
		$id  = $this->post();
		$svg = (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/illustrator_entities.svg' );
		// Bytes no earlier run had, so it is really uploaded.
		$svg = str_replace( '<g id="Layer_1">', '<g id="Layer_1"><desc>' . wp_generate_password( 12, false ) . '</desc>', $svg );
		$res = ImageImporter::import_file( $id, 'logo.svg', $this->tmp( $svg ), 'logo.svg' );
		$this->assertIsArray( $res, is_wp_error( $res ) ? $res->get_error_message() : '' );
		$this->assertSame( 'uploaded', $res['status'] );
		$this->assertSame( 80, $res['width'] );
		$this->assertSame( 100, $res['height'] );
		$stored = (string) file_get_contents( get_attached_file( $res['id'] ) );
		$this->assertStringNotContainsString( '<!DOCTYPE', $stored );
		$this->assertStringNotContainsString( '<!ENTITY', $stored );
		$this->assertStringContainsString( 'xmlns="http://www.w3.org/2000/svg"', $stored );
		$this->assertStringContainsString( '<path', $stored );
	}

	public function test_an_svg_with_an_external_entity_is_still_rejected(): void {
		$id  = $this->post();
		$svg = '<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY x SYSTEM "file:///etc/passwd">]><svg xmlns="http://www.w3.org/2000/svg"><text>&x;</text></svg>';
		$res = ImageImporter::import_file( $id, 'x.svg', $this->tmp( $svg ), 'x.svg' );
		if ( is_array( $res ) ) {
			$this->assertStringNotContainsString( 'root:', (string) file_get_contents( get_attached_file( $res['id'] ) ) );
		} else {
			$this->assertSame( 'ppmd_svg_invalid', $res->get_error_code() );
		}
	}

	public function test_svg_support_is_not_enabled_site_wide(): void {
		$id = $this->post();
		ImageImporter::import_file( $id, 'd.svg', $this->tmp( '<svg xmlns="http://www.w3.org/2000/svg" width="5" height="5"/>' ), 'd.svg' );
		$this->assertArrayNotHasKey( 'svg', get_allowed_mime_types() );
		$this->assertFalse( has_filter( 'upload_dir', '__return_true' ) );
	}

	/** 3x2 WebP. */
	private const WEBP = 'UklGRjwAAABXRUJQVlA4IDAAAADQAQCdASoDAAIAAgA0JaACdLoB+AADsAD+8MQL/yC5YXXI1/8gP+QH/ID/+PIAAAA=';
	/** 4x3 GIF with two frames (red, blue) that loops. */
	private const ANIMATED_GIF = 'R0lGODlhBAADAPAAAP8AAAAAACH/C05FVFNDQVBFMi4wAwEAAAAh+QQAFAAAACwAAAAABAADAAACA4SPVgAh+QQAFAAAACwAAAAABAADAIAAAP8AAAACA4SPVgA7';

	public function test_gif_and_webp_are_imported_as_they_are(): void {
		$id = $this->post( 'gif-webp' );
		foreach ( array(
			'anim.gif' => array( self::ANIMATED_GIF, 'gif', 'image/gif', 4, 3 ),
			'pic.webp' => array( self::WEBP, 'webp', 'image/webp', 3, 2 ),
		) as $name => [ $b64, $ext, $mime, $w, $h ] ) {
			$src  = $this->tmp( base64_decode( $b64 ) );
			$hash = hash_file( 'sha256', $src ); // The import moves the file into uploads.
			$res = ImageImporter::import_file( $id, $name, $src, $name );
			$this->assertIsArray( $res, $name . ': ' . ( is_wp_error( $res ) ? $res->get_error_message() : '' ) );
			$this->assertStringEndsWith( '.' . $ext, $res['url'] );
			$this->assertSame( $mime, get_post_mime_type( $res['id'] ) );
			$this->assertSame( array( $w, $h ), array( $res['width'], $res['height'] ) );
			$this->assertSame( $hash, hash_file( 'sha256', get_attached_file( $res['id'] ) ), "$name is stored byte for byte" );
			$this->assertSame( array(), wp_get_attachment_metadata( $res['id'] )['sizes'] ?? array(), "$name has no resized copies" );
		}
		$this->assertStringContainsString( 'NETSCAPE2.0', (string) file_get_contents( get_attached_file( ImageImporter::map( $id )['anim.gif']['id'] ) ), 'the GIF keeps its animation' );

		Storage::save_source( $id, "![Animated](anim.gif)\n\n![Photo](pic.webp)" );
		clean_post_cache( $id );
		$html = get_post_field( 'post_content', $id, 'raw' );
		$this->assertMatchesRegularExpression( '#src="[^"]+/gif-webp/anim[^"]*\.gif"#', $html );
		$this->assertMatchesRegularExpression( '#src="[^"]+/gif-webp/pic[^"]*\.webp"#', $html );
	}

	public function test_a_file_renamed_to_another_type_keeps_its_real_type(): void {
		$id  = $this->post();
		$res = ImageImporter::import_file( $id, 'really-webp.png', $this->tmp( base64_decode( self::WEBP ) ), 'really-webp.png' );
		$this->assertStringEndsWith( '.webp', $res['url'] );
	}

	public function test_rejects_other_files_even_with_an_image_name(): void {
		$id = $this->post();
		foreach ( array(
			'php'  => '<?php echo 1;',
			'html' => '<html><body>hi</body></html>',
			'bmp'  => 'BM' . str_repeat( "\0", 60 ),
			'txt'  => 'not an image',
		) as $label => $bytes ) {
			$res = ImageImporter::import_file( $id, "x-{$label}.png", $this->tmp( $bytes ), "x-{$label}.png" );
			$this->assertInstanceOf( \WP_Error::class, $res, $label );
			$this->assertSame( 'ppmd_image_type', $res->get_error_code(), $label );
		}
		$this->assertSame( array(), ImageImporter::map( $id ) );
	}

	public function test_rejects_oversized_images(): void {
		$id = $this->post();
		add_filter( 'ppmd_max_image_bytes', static fn() => 2048 );
		$res = ImageImporter::import_file( $id, 'big.png', $this->tmp( base64_decode( self::PNG ) . str_repeat( "\0", 5000 ) ), 'big.png' );
		remove_all_filters( 'ppmd_max_image_bytes' );
		$this->assertSame( 'ppmd_image_too_large', $res->get_error_code() );
	}

	public function test_remote_downloads_refuse_unsafe_urls(): void {
		$id = $this->post();
		foreach ( array( 'http://127.0.0.1/a.png', 'http://169.254.169.254/latest/meta-data', 'ftp://example.com/a.png', 'file:///etc/passwd' ) as $url ) {
			$res = ImageImporter::import_remote( $id, $url );
			$this->assertInstanceOf( \WP_Error::class, $res, $url );
			$this->assertSame( 'ppmd_remote_blocked', $res->get_error_code(), $url );
		}
		add_filter( 'ppmd_allow_remote_images', '__return_false' );
		$this->assertSame( 'ppmd_remote_blocked', ImageImporter::import_remote( $id, 'https://example.com/a.png' )->get_error_code() );
		remove_all_filters( 'ppmd_allow_remote_images' );
	}

	public function test_folder_name_rules(): void {
		$id = $this->post( 'from-post' );
		$this->assertSame( 'from-post', ImageImporter::folder( $id ) );
		$this->assertSame( 'chosen-slug', ImageImporter::folder( $id, 'Chosen Slug!' ) );
		$auto = (int) wp_insert_post( array( 'post_status' => 'auto-draft', 'post_title' => 'Auto Draft' ) );
		$this->posts[] = $auto;
		$this->assertSame( 'post-' . $auto, ImageImporter::folder( $auto ) );
	}

	public function test_saved_html_points_at_the_uploaded_copy_and_markdown_is_unchanged(): void {
		$id = $this->post( 'with-images' );
		$a  = ImageImporter::import_file( $id, 'img/my pic.png', $this->tmp( base64_decode( self::PNG ) ), 'my pic.png' );
		$md = "![A wide caption](img/my%20pic.png)\n\n![again](./img/my pic.png)\n\n![missing](nope.png)\n";
		Storage::save_source( $id, $md );

		$this->assertSame( $md, get_post_meta( $id, Meta::SOURCE, true ), 'the Markdown keeps its original paths' );
		clean_post_cache( $id );
		$html = get_post_field( 'post_content', $id, 'raw' );
		$this->assertSame( 2, substr_count( $html, 'src="' . $a['url'] . '"' ) );
		$this->assertStringContainsString( 'src="nope.png"', $html );
		$this->assertStringContainsString( 'width="1" height="1"', $html );
	}

	public function test_svg_dimensions_drive_the_caption_rule(): void {
		$id = $this->post( 'svgs' );
		ImageImporter::import_file( $id, 'small.svg', $this->tmp( '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64"/>' ), 'small.svg' );
		ImageImporter::import_file( $id, 'big.svg', $this->tmp( '<svg xmlns="http://www.w3.org/2000/svg" width="640" height="480"/>' ), 'big.svg' );
		Storage::save_source( $id, "![tiny](small.svg)\n\n![large](big.svg)" );
		clean_post_cache( $id );
		$html = get_post_field( 'post_content', $id, 'raw' );
		$this->assertStringNotContainsString( '<figcaption>tiny', $html );
		$this->assertStringContainsString( '<figcaption>large</figcaption>', $html );
	}

	public function test_svg_size_helper(): void {
		$this->assertSame( array( 100, 50 ), ImageImporter::svg_size( '<svg width="100" height="50">' ) );
		$this->assertSame( array( 200, 100 ), ImageImporter::svg_size( '<svg viewBox="0 0 200 100">' ) );
		$this->assertSame( array( 300, 150 ), ImageImporter::svg_size( '<svg width="300" viewBox="0 0 200 100">' ) );
		$this->assertSame( array( 0, 0 ), ImageImporter::svg_size( '<svg width="100%" height="100%">' ) );
		$this->assertSame( array( 0, 0 ), ImageImporter::svg_size( '<svg>' ) );
	}
}
