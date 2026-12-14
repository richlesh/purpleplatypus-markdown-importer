/**
 * Lightbox for images and Mermaid diagrams in imported Markdown, ported from PurplePlatypus.
 * Right-click (Control-click on a Mac) an image or diagram to open it. Zoom with the buttons or
 * the mouse wheel, drag to pan, download the image or diagram, and close with the × button,
 * Escape or a click outside.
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
			download: 'Download',
			close: 'Close',
			label: 'Enlarged image',
		},
		window.ppmdLightboxText || {}
	);

	var overlay, container, wrapper, closeBtn, lastFocus;
	var current = null; // What Download saves: { url } for an image, { diagram } (the SVG), plus name.
	var scale = 1;
	var naturalW = 0;
	var naturalH = 0;
	var dragging = false;
	var startX, startY, startLeft, startTop;

	function button( label, symbol, onClick ) {
		var b = document.createElement( 'button' );
		b.type = 'button';
		if ( symbol.charAt( 0 ) === '<' ) {
			b.innerHTML = symbol; // A fixed icon defined in this file.
		} else {
			b.textContent = symbol;
		}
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
		toolbar.appendChild(
			button(
				text.download,
				'<svg width="16" height="16" viewBox="0 0 16 16" aria-hidden="true" focusable="false">' +
					'<path d="M8 1.5v8.2M4.4 6.4 8 10l3.6-3.6M2.5 13.5h11" fill="none" stroke="currentColor"' +
					' stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>',
				download
			)
		);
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

	/** File name for an image: the last part of its address, or the alt text. */
	function fileName( src, alt ) {
		if ( ! /^data:/i.test( src ) ) {
			var last = src.split( /[?#]/ )[ 0 ].split( '/' ).pop();
			try {
				last = decodeURIComponent( last );
			} catch ( e ) {
				// Keep it as written.
			}
			if ( last ) {
				return last;
			}
		}
		var type = ( /^data:image\/([a-z+]+)/i.exec( src ) || [] )[ 1 ] || 'png';
		var ext = { jpeg: 'jpg', 'svg+xml': 'svg' }[ type ] || type;
		return ( ( alt || 'image' ).trim().replace( /[\\/:*?"<>|]+/g, '_' ) || 'image' ) + '.' + ext;
	}

	var SVG_NS = 'http://www.w3.org/2000/svg';
	var XML_NS = 'http://www.w3.org/XML/1998/namespace';
	var NO_REDRAW = /^mindmap$/i;

	/** Lines of text in an HTML label: <br> and block elements start a new line. */
	function labelLines( node ) {
		var copy = node.cloneNode( true );
		copy.querySelectorAll( 'br' ).forEach( function ( br ) {
			br.replaceWith( '\n' );
		} );
		copy.querySelectorAll( 'p, div, li' ).forEach( function ( el ) {
			el.append( '\n' );
		} );
		return copy.textContent
			.split( '\n' )
			.map( function ( l ) {
				return l.replace( /\s+/g, ' ' ).trim();
			} )
			.filter( Boolean );
	}

	/**
	 * Replace HTML labels (<foreignObject>) with SVG text. Browsers show HTML inside an SVG, but
	 * most other programs (macOS Preview, Quick Look, Inkscape, Illustrator) do not, and the
	 * labels would be missing from the downloaded file.
	 */
	function textLabels( svg ) {
		svg.querySelectorAll( 'foreignObject' ).forEach( function ( fo ) {
			var lines = labelLines( fo );
			if ( ! lines.length ) {
				fo.remove();
				return;
			}
			var x = parseFloat( fo.getAttribute( 'x' ) ) || 0;
			var y = parseFloat( fo.getAttribute( 'y' ) ) || 0;
			var w = parseFloat( fo.getAttribute( 'width' ) ) || 0;
			var h = parseFloat( fo.getAttribute( 'height' ) ) || 0;
			var label = fo.querySelector( '*' );
			var style = label && label.ownerDocument.defaultView && label.isConnected ? getComputedStyle( label ) : null;
			var text = document.createElementNS( SVG_NS, 'text' );
			text.setAttribute( 'x', String( x + w / 2 ) );
			text.setAttribute( 'y', String( y + h / 2 ) );
			text.setAttribute( 'text-anchor', 'middle' );
			text.setAttribute( 'dominant-baseline', 'central' );
			if ( style ) {
				text.setAttribute( 'font-family', style.fontFamily );
				text.setAttribute( 'font-size', style.fontSize );
				text.setAttribute( 'fill', style.color );
			}
			lines.forEach( function ( line, i ) {
				var span = document.createElementNS( SVG_NS, 'tspan' );
				span.setAttribute( 'x', String( x + w / 2 ) );
				span.setAttribute( 'dy', i === 0 ? ( -( lines.length - 1 ) * 0.6 ) + 'em' : '1.2em' );
				span.textContent = line;
				text.appendChild( span );
			} );
			fo.replaceWith( text );
		} );
	}

	/**
	 * Standalone SVG file content for a diagram. Mermaid draws the labels of many diagram types
	 * as HTML; such a diagram is drawn again with SVG text labels when its source is known.
	 * Anything still drawn as HTML is converted to SVG text.
	 *
	 * @return {Promise<string>} The file content.
	 */
	function diagramFile( svg ) {
		var holder = svg.closest( '.mermaid' );
		var source = holder && holder.getAttribute( 'data-ppmd-source' );
		var mermaid = window.mermaid;
		// A diagram without HTML labels is saved exactly as shown. Drawing it again could change
		// it: gitGraph makes up new commit IDs, and some layouts are not the same every time.
		if ( ! svg.querySelector( 'foreignObject' ) ) {
			return Promise.resolve( svgFile( svg ) );
		}
		// Mermaid does not centre mindmap labels drawn as SVG text; convert this one as shown.
		if ( NO_REDRAW.test( svg.getAttribute( 'aria-roledescription' ) || '' ) ) {
			return Promise.resolve( svgFile( svg ) );
		}
		if ( ! source || ! mermaid || ! mermaid.render || ! mermaid.mermaidAPI || ! mermaid.mermaidAPI.getConfig ) {
			return Promise.resolve( svgFile( svg ) );
		}
		var config = mermaid.mermaidAPI.getConfig();
		var restore = function () {
			mermaid.initialize( config );
		};
		mermaid.initialize(
			Object.assign( {}, config, {
				startOnLoad: false,
				htmlLabels: false,
				flowchart: Object.assign( {}, config.flowchart, { htmlLabels: false } ),
			} )
		);
		return mermaid
			.render( 'ppmd-export-' + Date.now(), source )
			.then( function ( result ) {
				restore();
				var drawn = new DOMParser().parseFromString( result.svg, 'image/svg+xml' ).documentElement;
				return drawn && drawn.nodeName === 'svg' ? svgFile( drawn ) : svgFile( svg );
			} )
			.catch( function () {
				restore();
				return svgFile( svg );
			} );
	}

	/** Standalone SVG file content for an SVG element. */
	function svgFile( svg ) {
		var clone = svg.cloneNode( true );
		if ( svg.isConnected ) {
			// Converted on the live diagram, so the labels' fonts and colours can be read.
			var live = svg.cloneNode( true );
			live.style.position = 'absolute';
			live.style.left = '-10000px';
			document.body.appendChild( live );
			textLabels( live );
			live.remove();
			live.style.position = '';
			live.style.left = '';
			clone = live;
		} else {
			textLabels( clone );
		}
		clone.setAttribute( 'xmlns', 'http://www.w3.org/2000/svg' );
		clone.setAttribute( 'xmlns:xlink', 'http://www.w3.org/1999/xlink' );
		// Mermaid puts the space between words at the start of the next piece of text (" name").
		// Browsers keep it, other programs drop it unless whitespace is marked as significant.
		clone.setAttributeNS( XML_NS, 'xml:space', 'preserve' );
		// Mermaid's mindmap stylesheet gives deep edges a negative stroke width. Browsers ignore
		// the invalid value and draw a 1px line; other programs may draw nothing.
		clone.querySelectorAll( 'style' ).forEach( function ( style ) {
			style.textContent = style.textContent.replace( /stroke-width:\s*-[\d.]+/g, 'stroke-width:1' );
		} );
		var vb = ( svg.getAttribute( 'viewBox' ) || '' ).split( /[\s,]+/ );
		if ( vb.length === 4 && ! clone.getAttribute( 'width' ) ) {
			clone.setAttribute( 'width', vb[ 2 ] );
			clone.setAttribute( 'height', vb[ 3 ] );
		}
		clone.style.maxWidth = '';
		if ( ! clone.getAttribute( 'style' ) ) {
			clone.removeAttribute( 'style' );
		}
		return '<?xml version="1.0" encoding="UTF-8"?>\n' + new XMLSerializer().serializeToString( clone );
	}

	function saveBlob( blob, name ) {
		var url = URL.createObjectURL( blob );
		var a = document.createElement( 'a' );
		a.href = url;
		a.download = name;
		document.body.appendChild( a );
		a.click();
		a.remove();
		setTimeout( function () {
			URL.revokeObjectURL( url );
		}, 1000 );
	}

	/**
	 * Download what the lightbox shows. Images on this site (and data: images) download directly.
	 * An image on another site is fetched first, because browsers ignore the download attribute
	 * across sites; if that site does not allow it, the image opens in a new tab instead.
	 */
	function download() {
		if ( ! current ) {
			return;
		}
		if ( current.diagram ) {
			var name = current.name;
			diagramFile( current.diagram ).then( function ( file ) {
				saveBlob( new Blob( [ file ], { type: 'image/svg+xml' } ), name );
			} );
			return;
		}
		var src = current.url;
		var sameSite = false;
		try {
			sameSite = new URL( src, location.href ).origin === location.origin;
		} catch ( e ) {
			sameSite = false;
		}
		if ( sameSite || /^data:/i.test( src ) ) {
			var a = document.createElement( 'a' );
			a.href = src;
			a.download = current.name;
			document.body.appendChild( a );
			a.click();
			a.remove();
			return;
		}
		var name = current.name;
		fetch( src, { mode: 'cors', credentials: 'omit' } )
			.then( function ( r ) {
				if ( ! r.ok ) {
					throw new Error( 'HTTP ' + r.status );
				}
				return r.blob();
			} )
			.then( function ( blob ) {
				saveBlob( blob, name );
			} )
			.catch( function () {
				window.open( src, '_blank', 'noopener' );
			} );
	}

	function open( element ) {
		create();
		lastFocus = document.activeElement;
		wrapper.innerHTML = '';
		scale = 1;
		naturalW = 0;
		naturalH = 0;
		current = null;
		overlay.classList.add( 'is-active' );
		document.documentElement.classList.add( 'ppmd-lightbox-open' );
		closeBtn.focus();

		if ( element.tagName === 'IMG' ) {
			var img = document.createElement( 'img' );
			img.alt = element.alt || '';
			current = {
				url: element.currentSrc || element.src,
				name: fileName( element.currentSrc || element.src, element.alt ),
			};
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

		current = { diagram: element, name: 'diagram.svg' };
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
		current = null;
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
