/**
 * Front-end behaviour for imported Markdown: image captions, Mermaid diagrams, code highlighting
 * and MathJax. Each library is only present on pages that need it.
 */
( function () {
	'use strict';

	/*
	 * Captions, as in PurplePlatypus: an image with alt text that is displayed wider than 128px
	 * shows the alt text as a caption. An image alone in its paragraph is already a <figure>
	 * with a <figcaption>, which is hidden while the image is displayed 128px wide or less. Any
	 * other image gets a caption line after it. Emoji are skipped.
	 */
	var MIN_WIDTH = 128;

	function caption( img ) {
		var alt = ( img.getAttribute( 'alt' ) || '' ).trim();
		if ( ! alt ) {
			return;
		}
		var big = img.offsetWidth > MIN_WIDTH;
		var figure = img.closest( 'figure' );
		if ( figure ) {
			var cap = figure.querySelector( 'figcaption' );
			if ( cap ) {
				cap.style.display = big ? '' : 'none';
			}
			return;
		}
		var parent = img.parentElement;
		var anchor =
			parent && parent.tagName === 'A' && parent.children.length === 1 ? parent : img;
		var next = anchor.nextSibling;
		var existing =
			next && next.nodeType === 1 && next.classList.contains( 'pp-caption' ) ? next : null;
		if ( big && ! existing ) {
			var span = document.createElement( 'span' );
			span.className = 'pp-caption';
			span.textContent = alt;
			anchor.parentNode.insertBefore( span, anchor.nextSibling );
		} else if ( ! big && existing ) {
			existing.parentNode.removeChild( existing );
		}
	}

	function captions() {
		document.querySelectorAll( '.ppmd-markdown img[alt]' ).forEach( function ( img ) {
			if ( img.classList.contains( 'emoji' ) ) {
				return;
			}
			// Images with a known size (width/height attributes or a width style) are laid out
			// before they load, which matters for lazy-loaded images further down the page.
			if ( img.offsetWidth > 0 || ( img.complete && img.naturalWidth > 0 ) ) {
				caption( img );
			}
			if ( ! img.complete ) {
				img.addEventListener(
					'load',
					function () {
						caption( img );
					},
					{ once: true }
				);
			}
		} );
	}

	var resizeTimer = null;
	window.addEventListener( 'resize', function () {
		clearTimeout( resizeTimer );
		resizeTimer = setTimeout( captions, 150 );
	} );

	function init() {
		var roots = Array.prototype.slice.call( document.querySelectorAll( '.ppmd-markdown' ) );
		if ( ! roots.length ) {
			return;
		}
		captions();

		roots.forEach( function ( root ) {
			// Mermaid blocks become diagram containers before highlight.js sees them.
			root.querySelectorAll( 'pre > code.language-mermaid' ).forEach( function ( code ) {
				var div = document.createElement( 'div' );
				div.className = 'mermaid';
				div.textContent = code.textContent;
				// Kept for the lightbox's Download button, which draws the diagram again for a file.
				div.setAttribute( 'data-ppmd-source', code.textContent );
				code.parentElement.replaceWith( div );
			} );

			if ( window.hljs ) {
				root.querySelectorAll( 'pre > code' ).forEach( function ( el ) {
					window.hljs.highlightElement( el );
				} );
			}
		} );

		if ( window.mermaid ) {
			var dark = window.matchMedia && window.matchMedia( '(prefers-color-scheme: dark)' ).matches;
			window.mermaid.initialize( { startOnLoad: false, theme: dark ? 'dark' : 'default' } );
			window.mermaid.run( {
				nodes: document.querySelectorAll( '.ppmd-markdown .mermaid' ),
				suppressErrors: true,
			} );
		}

		if ( window.MathJax && window.MathJax.startup ) {
			window.MathJax.startup.promise.then( function () {
				return window.MathJax.typesetPromise( roots );
			} );
		}
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
