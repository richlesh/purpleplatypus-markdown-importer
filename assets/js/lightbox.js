/**
 * Lightbox for images and Mermaid diagrams in imported Markdown, ported from PurplePlatypus.
 * Right-click (Control-click on a Mac) an image or diagram to open it. Zoom with the buttons or
 * the mouse wheel, drag to pan, and close with the × button, Escape or a click outside.
 */
( function () {
	'use strict';

	var MIN_SCALE = 0.1;
	var MAX_SCALE = 5.0;
	var SCALE_STEP = 0.25;
	var WHEEL_STEP = 0.1;

	var text = Object.assign(
		{
			zoomIn: 'Zoom in',
			zoomOut: 'Zoom out',
			fit: 'Fit to window',
			close: 'Close',
			label: 'Enlarged image',
		},
		window.ppmdLightboxText || {}
	);

	var overlay, container, wrapper, closeBtn, lastFocus;
	var scale = 1;
	var naturalW = 0;
	var naturalH = 0;
	var dragging = false;
	var startX, startY, startLeft, startTop;

	function button( label, symbol, onClick ) {
		var b = document.createElement( 'button' );
		b.type = 'button';
		b.textContent = symbol;
		b.title = label;
		b.setAttribute( 'aria-label', label );
		b.addEventListener( 'click', function ( e ) {
			e.stopPropagation();
			onClick();
		} );
		return b;
	}

	function create() {
		if ( overlay ) {
			return;
		}
		overlay = document.createElement( 'div' );
		overlay.className = 'ppmd-lightbox';
		overlay.setAttribute( 'role', 'dialog' );
		overlay.setAttribute( 'aria-modal', 'true' );
		overlay.setAttribute( 'aria-label', text.label );

		var toolbar = document.createElement( 'div' );
		toolbar.className = 'ppmd-lightbox-toolbar';
		toolbar.appendChild( button( text.zoomIn, '+', function () { zoom( SCALE_STEP ); } ) );
		toolbar.appendChild( button( text.zoomOut, '\u2212', function () { zoom( -SCALE_STEP ); } ) );
		toolbar.appendChild( button( text.fit, '\u2922', fit ) );
		closeBtn = button( text.close, '\u00d7', close );
		toolbar.appendChild( closeBtn );

		container = document.createElement( 'div' );
		container.className = 'ppmd-lightbox-container';
		wrapper = document.createElement( 'div' );
		wrapper.className = 'ppmd-lightbox-wrapper';
		container.appendChild( wrapper );

		overlay.appendChild( toolbar );
		overlay.appendChild( container );
		document.body.appendChild( overlay );

		overlay.addEventListener( 'click', function ( e ) {
			if ( e.target === overlay || e.target === container ) {
				close();
			}
		} );
		document.addEventListener( 'keydown', function ( e ) {
			if ( ! overlay.classList.contains( 'is-active' ) ) {
				return;
			}
			if ( e.key === 'Escape' ) {
				close();
			} else if ( e.key === '+' || e.key === '=' ) {
				zoom( SCALE_STEP );
			} else if ( e.key === '-' ) {
				zoom( -SCALE_STEP );
			} else if ( e.key === '0' ) {
				fit();
			}
		} );
		container.addEventListener(
			'wheel',
			function ( e ) {
				e.preventDefault();
				zoom( e.deltaY < 0 ? WHEEL_STEP : -WHEEL_STEP );
			},
			{ passive: false }
		);
		container.addEventListener( 'mousedown', function ( e ) {
			if ( e.button !== 0 ) {
				return;
			}
			dragging = true;
			startX = e.clientX;
			startY = e.clientY;
			startLeft = container.scrollLeft;
			startTop = container.scrollTop;
			container.classList.add( 'is-grabbing' );
			e.preventDefault();
		} );
		document.addEventListener( 'mousemove', function ( e ) {
			if ( dragging ) {
				container.scrollLeft = startLeft - ( e.clientX - startX );
				container.scrollTop = startTop - ( e.clientY - startY );
			}
		} );
		document.addEventListener( 'mouseup', function () {
			if ( dragging ) {
				dragging = false;
				container.classList.remove( 'is-grabbing' );
			}
		} );
	}

	function apply() {
		var w = Math.round( naturalW * scale );
		var h = Math.round( naturalH * scale );
		wrapper.style.width = w + 'px';
		wrapper.style.height = h + 'px';
		var content = wrapper.querySelector( 'img, svg' );
		if ( content ) {
			content.style.width = w + 'px';
			content.style.height = h + 'px';
		}
		var padX = Math.max( 0, ( container.clientWidth - w ) / 2 );
		var padY = Math.max( 0, ( container.clientHeight - h ) / 2 );
		wrapper.style.margin = padY + 'px ' + padX + 'px';
	}

	function zoom( delta ) {
		var next = Math.max( MIN_SCALE, Math.min( MAX_SCALE, scale + delta ) );
		if ( next === scale || ! naturalW ) {
			return;
		}
		var cx = ( container.scrollLeft + container.clientWidth / 2 ) / ( naturalW * scale );
		var cy = ( container.scrollTop + container.clientHeight / 2 ) / ( naturalH * scale );
		scale = next;
		apply();
		container.scrollLeft = cx * naturalW * scale - container.clientWidth / 2;
		container.scrollTop = cy * naturalH * scale - container.clientHeight / 2;
	}

	function fit() {
		if ( ! naturalW || ! naturalH ) {
			return;
		}
		scale = Math.min( container.clientWidth / naturalW, container.clientHeight / naturalH, MAX_SCALE );
		apply();
		container.scrollLeft = ( container.scrollWidth - container.clientWidth ) / 2;
		container.scrollTop = ( container.scrollHeight - container.clientHeight ) / 2;
	}

	function open( element ) {
		create();
		lastFocus = document.activeElement;
		wrapper.innerHTML = '';
		scale = 1;
		naturalW = 0;
		naturalH = 0;
		overlay.classList.add( 'is-active' );
		document.documentElement.classList.add( 'ppmd-lightbox-open' );
		closeBtn.focus();

		if ( element.tagName === 'IMG' ) {
			var img = document.createElement( 'img' );
			img.alt = element.alt || '';
			var ready = function () {
				naturalW = img.naturalWidth || element.width || 600;
				naturalH = img.naturalHeight || element.height || 400;
				// An SVG without a size of its own reports 0: use how it is shown on the page.
				if ( ! img.naturalWidth ) {
					var r = element.getBoundingClientRect();
					naturalW = r.width || naturalW;
					naturalH = r.height || naturalH;
				}
				requestAnimationFrame( fit );
			};
			img.addEventListener( 'load', ready, { once: true } );
			// The full-size file, not a smaller copy picked from srcset.
			img.src = element.currentSrc || element.src;
			wrapper.appendChild( img );
			if ( img.complete && img.naturalWidth > 0 ) {
				ready();
			}
			return;
		}

		var clone = element.cloneNode( true );
		var rect = element.getBoundingClientRect();
		naturalW = rect.width || 600;
		naturalH = rect.height || 400;
		var vb = ( element.getAttribute( 'viewBox' ) || '' ).split( /[\s,]+/ );
		if ( vb.length === 4 && parseFloat( vb[ 2 ] ) > 0 && parseFloat( vb[ 3 ] ) > 0 ) {
			naturalW = parseFloat( vb[ 2 ] );
			naturalH = parseFloat( vb[ 3 ] );
		}
		clone.removeAttribute( 'style' );
		clone.removeAttribute( 'width' );
		clone.removeAttribute( 'height' );
		wrapper.appendChild( clone );
		setTimeout( fit, 50 );
	}

	function close() {
		if ( ! overlay || ! overlay.classList.contains( 'is-active' ) ) {
			return;
		}
		overlay.classList.remove( 'is-active' );
		document.documentElement.classList.remove( 'ppmd-lightbox-open' );
		wrapper.innerHTML = '';
		if ( lastFocus && lastFocus.focus ) {
			lastFocus.focus();
		}
	}

	// Right-click, which is Control-click on a Mac. Only content generated from the Markdown.
	document.addEventListener(
		'contextmenu',
		function ( e ) {
			var target = e.target;
			if ( ! target.closest || ! target.closest( '.ppmd-markdown' ) ) {
				return;
			}
			if ( target.tagName === 'IMG' && ! target.classList.contains( 'emoji' ) ) {
				e.preventDefault();
				open( target );
				return;
			}
			var diagram = target.closest( '.mermaid' );
			var svg = diagram && diagram.querySelector( 'svg' );
			if ( svg ) {
				e.preventDefault();
				open( svg );
			}
		},
		true
	);
}() );
