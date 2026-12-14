<?php
/**
 * Front end: keeps WordPress from reformatting the stored HTML and loads the JavaScript
 * libraries that a post actually needs (code highlighting, MathJax, Mermaid).
 *
 * @package PPMD
 */

declare(strict_types=1);

namespace PPMD;

final class Frontend {

	/** Content filters that would change generated HTML, with the priorities they were removed from. */
	private const FILTERS = array( 'wpautop', 'shortcode_unautop', 'wptexturize', 'convert_chars', 'convert_smilies', 'do_shortcode' );

	/** @var array<string,int> Filters removed for the post being rendered. */
	private static array $removed = array();

	public static function hooks(): void {
		add_filter( 'the_content', array( self::class, 'before_content' ), 1 );
		add_filter( 'the_content', array( self::class, 'after_content' ), 99999 );
	}

	public static function before_content( string $content ): string {
		$post_id = get_the_ID();
		if ( ! $post_id || is_feed() || ! Meta::is_managed( (int) $post_id ) ) {
			return $content;
		}
		foreach ( self::FILTERS as $fn ) {
			$priority = has_filter( 'the_content', $fn );
			if ( false !== $priority ) {
				remove_filter( 'the_content', $fn, $priority );
				self::$removed[ $fn ] = $priority;
			}
		}
		self::enqueue( (int) $post_id );
		return $content;
	}

	public static function after_content( string $content ): string {
		foreach ( self::$removed as $fn => $priority ) {
			add_filter( 'the_content', $fn, $priority );
		}
		self::$removed = array();
		return $content;
	}

	/**
	 * MathJax settings. MathJax loads TeX extensions (\\color, \\cancel, \\ce, ...), the menu's
	 * accessibility modules and their speech data only when they are needed, from the folder in
	 * `loader.paths.mathjax`. All of them are bundled in that folder, so nothing comes from a CDN.
	 *
	 * @param string $root URL of the bundled MathJax folder, without a trailing slash.
	 * @return array<string,mixed>
	 */
	public static function mathjax_config( string $root ): array {
		return array(
			'loader'  => array( 'paths' => array( 'mathjax' => $root ) ),
			'tex'     => array(
				'inlineMath'  => array( array( '\\(', '\\)' ) ),
				'displayMath' => array( array( '$$', '$$' ), array( '\\[', '\\]' ) ),
			),
			'options' => array( 'skipHtmlTags' => array( 'script', 'noscript', 'style', 'textarea', 'pre', 'code' ) ),
			'svg'     => array( 'fontCache' => 'global' ),
			'startup' => array( 'typeset' => false ),
		);
	}

	/** @return array<string,string> Labels for the lightbox buttons. */
	public static function lightbox_text(): array {
		return array(
			'zoomIn'   => __( 'Zoom in', 'purpleplatypus-markdown-importer' ),
			'zoomOut'  => __( 'Zoom out', 'purpleplatypus-markdown-importer' ),
			'fit'      => __( 'Fit to window', 'purpleplatypus-markdown-importer' ),
			'download' => __( 'Download', 'purpleplatypus-markdown-importer' ),
			'close'    => __( 'Close', 'purpleplatypus-markdown-importer' ),
			'label'    => __( 'Enlarged image', 'purpleplatypus-markdown-importer' ),
		);
	}

	/** Queue the CSS and scripts for a post. Safe to call more than once. */
	public static function enqueue( int $post_id ): void {
		$features = get_post_meta( $post_id, Meta::FEATURES, true );
		$features = is_array( $features ) ? $features : array();
		$ver      = PPMD_VERSION;
		$url      = PPMD_URL . 'assets/';

		wp_enqueue_style( 'ppmd-content', $url . 'css/content.css', array(), $ver );

		// Right-click (Control-click on a Mac) an image or diagram to enlarge it.
		wp_enqueue_style( 'ppmd-lightbox', $url . 'css/lightbox.css', array(), $ver );
		wp_enqueue_script(
			'ppmd-lightbox',
			$url . 'js/lightbox.js',
			array(),
			$ver,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_add_inline_script( 'ppmd-lightbox', 'window.ppmdLightboxText = ' . wp_json_encode( self::lightbox_text() ) . ';', 'before' );

		$deps = array();
		if ( ! empty( $features['code'] ) ) {
			wp_enqueue_style( 'ppmd-hljs-light', $url . 'vendor/hljs/hljs-glowingcat.css', array(), $ver, 'not all and (prefers-color-scheme: dark)' );
			wp_enqueue_style( 'ppmd-hljs-dark', $url . 'vendor/hljs/hljs-glowingcat-dark.css', array(), $ver, '(prefers-color-scheme: dark)' );
			wp_enqueue_script(
				'ppmd-hljs',
				$url . 'vendor/hljs/highlight.min.js',
				array(),
				$ver,
				array(
					'in_footer' => true,
					'strategy'  => 'defer',
				)
			);
			wp_enqueue_script(
				'ppmd-hljs-codegen',
				$url . 'vendor/hljs/hljs-codegen.js',
				array( 'ppmd-hljs' ),
				$ver,
				array(
					'in_footer' => true,
					'strategy'  => 'defer',
				)
			);
			wp_enqueue_script(
				'ppmd-hljs-cpusim64',
				$url . 'vendor/hljs/hljs-cpusim64.js',
				array( 'ppmd-hljs-codegen' ),
				$ver,
				array(
					'in_footer' => true,
					'strategy'  => 'defer',
				)
			);
			$deps[] = 'ppmd-hljs-cpusim64';
		}
		if ( ! empty( $features['mermaid'] ) ) {
			wp_enqueue_script(
				'ppmd-mermaid',
				$url . 'vendor/mermaid.min.js',
				array(),
				$ver,
				array(
					'in_footer' => true,
					'strategy'  => 'defer',
				)
			);
			$deps[] = 'ppmd-mermaid';
		}
		if ( ! empty( $features['math'] ) ) {
			wp_register_script(
				'ppmd-mathjax',
				$url . 'vendor/mathjax/tex-svg.js',
				array(),
				$ver,
				array(
					'in_footer' => true,
					'strategy'  => 'defer',
				)
			);
			wp_add_inline_script( 'ppmd-mathjax', 'window.MathJax = ' . wp_json_encode( self::mathjax_config( $url . 'vendor/mathjax' ) ) . ';', 'before' );
			wp_enqueue_script( 'ppmd-mathjax' );
			$deps[] = 'ppmd-mathjax';
		}
		// Always loaded: besides starting the libraries above, it shows image captions.
		wp_enqueue_script(
			'ppmd-frontend',
			$url . 'js/frontend.js',
			$deps,
			$ver,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}
}
