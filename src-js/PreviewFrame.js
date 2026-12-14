import { useEffect, useMemo, useRef } from '@wordpress/element';
import { cfg } from './config';

/**
 * MathJax settings for the preview: the same as PPMD\\Frontend::mathjax_config(). Extensions,
 * accessibility modules and speech data load on demand from the bundled MathJax folder.
 *
 * @param {string} root URL of the bundled MathJax folder.
 */
const mathjaxConfig = ( root ) =>
	'window.MathJax=' +
	JSON.stringify( {
		loader: { paths: { mathjax: root } },
		tex: {
			inlineMath: [ [ '\\(', '\\)' ] ],
			displayMath: [
				[ '$$', '$$' ],
				[ '\\[', '\\]' ],
			],
		},
		options: {
			skipHtmlTags: [
				'script',
				'noscript',
				'style',
				'textarea',
				'pre',
				'code',
			],
		},
		svg: { fontCache: 'global' },
		startup: { typeset: false },
	} ).replace( /</g, '\\u003c' ) +
	';';

/** Which libraries a piece of generated HTML needs, for HTML that has no stored feature flags. */
export function guessFeatures( html ) {
	return {
		math: /\\\(|\$\$/.test( html ),
		mermaid: html.includes( 'language-mermaid' ),
		code: /<pre><code class="language-(?!mermaid)/.test( html ),
	};
}

/** A complete HTML document that renders Markdown output the way the front end does. */
/**
 * @param {string}  html                 Generated HTML.
 * @param {Object=} features             Which libraries to load. Guessed when omitted.
 * @param {Object=} options
 * @param {boolean} options.lightbox     Include the right-click lightbox. Not for a frame that
 *                                       grows with its content, where it could not fill the window.
 */
export function buildDocument( html, features, { lightbox = true } = {} ) {
	const a = cfg.assetsUrl;
	const f = features || guessFeatures( html );
	const css = [ `<link rel="stylesheet" href="${ a }css/content.css">` ];
	const js = [];
	if ( f.code ) {
		css.push(
			`<link rel="stylesheet" href="${ a }vendor/hljs/hljs-glowingcat.css" media="not all and (prefers-color-scheme: dark)">`
		);
		css.push(
			`<link rel="stylesheet" href="${ a }vendor/hljs/hljs-glowingcat-dark.css" media="(prefers-color-scheme: dark)">`
		);
		js.push(
			`${ a }vendor/hljs/highlight.min.js`,
			`${ a }vendor/hljs/hljs-codegen.js`,
			`${ a }vendor/hljs/hljs-cpusim64.js`
		);
	}
	if ( f.mermaid ) {
		js.push( `${ a }vendor/mermaid.min.js` );
	}
	const scripts = js.map( ( src ) => `<script src="${ src }"></script>` );
	if ( f.math ) {
		scripts.push(
			`<script>${ mathjaxConfig( a + 'vendor/mathjax' ) }</script>`,
			`<script src="${ a }vendor/mathjax/tex-svg.js"></script>`
		);
	}
	scripts.push( `<script src="${ a }js/frontend.js"></script>` );
	if ( lightbox ) {
		css.push( `<link rel="stylesheet" href="${ a }css/lightbox.css">` );
		scripts.push(
			`<script>window.ppmdLightboxText=${ JSON.stringify(
				cfg.lightbox || {}
			).replace( /</g, '\\u003c' ) };</script>`,
			`<script src="${ a }js/lightbox.js"></script>`
		);
	}

	const helper =
		'<script>(function(){document.addEventListener("click",function(e){var a=e.target.closest&&e.target.closest("a");' +
		'if(a&&a.getAttribute("href")&&a.getAttribute("href").charAt(0)==="#"){e.preventDefault();var t=document.getElementById(decodeURIComponent(a.getAttribute("href").slice(1)));if(t)t.scrollIntoView();}});' +
		'function r(){parent.postMessage({ppmdHeight:Math.max(document.documentElement.scrollHeight,document.body.scrollHeight)},"*");}' +
		'if(window.ResizeObserver){new ResizeObserver(r).observe(document.body);}' +
		'document.addEventListener("load",r,true);window.addEventListener("load",r);setTimeout(r,300);setTimeout(r,1500);setTimeout(r,4000);})();</script>';

	return (
		'<!doctype html><html><head><meta charset="utf-8"><base target="_blank">' +
		'<meta name="color-scheme" content="light dark">' +
		'<style>body{margin:0;padding:12px 16px;font:16px/1.6 system-ui,-apple-system,"Segoe UI",sans-serif;overflow-wrap:break-word}' +
		'h1,h2,h3,h4{line-height:1.25}pre{background:rgba(128,128,128,.12);padding:.75em;border-radius:4px}code{font-size:.92em}blockquote{border-left:3px solid rgba(128,128,128,.5);margin-left:0;padding-left:1em}</style>' +
		css.join( '' ) +
		'</head><body><div class="ppmd-markdown">' +
		html +
		'</div>' +
		scripts.join( '' ) +
		helper +
		'</body></html>'
	);
}

/**
 * Renders generated HTML in a sandboxed iframe. The sandbox has no same-origin access, so scripts
 * in raw HTML (allowed for users with unfiltered_html) cannot reach the editor.
 *
 * @param {Object}  props
 * @param {string}  props.html       Generated HTML.
 * @param {Object=} props.features   Which libraries to load. Guessed when omitted.
 * @param {boolean} props.autoHeight Grow with the content instead of filling the parent.
 * @param {string=} props.title      Accessible title of the frame.
 */
export default function PreviewFrame( {
	html,
	features,
	autoHeight = false,
	title,
} ) {
	const ref = useRef();
	const doc = useMemo(
		() => buildDocument( html || '', features, { lightbox: ! autoHeight } ),
		[ html, features, autoHeight ]
	);

	useEffect( () => {
		if ( ! autoHeight ) {
			return undefined;
		}
		// The frame reports its height to its parent window. In the block editor that is the
		// editor canvas (itself an iframe), not the window this script runs in.
		const host = ref.current?.ownerDocument?.defaultView || window;
		const onMessage = ( e ) => {
			if (
				ref.current &&
				e.source === ref.current.contentWindow &&
				e.data &&
				typeof e.data.ppmdHeight === 'number'
			) {
				// Set on the element, so a resize does not re-render the block.
				const next = `${ Math.max(
					60,
					Math.ceil( e.data.ppmdHeight )
				) }px`;
				if ( ref.current.style.height !== next ) {
					ref.current.style.height = next;
				}
			}
		};
		host.addEventListener( 'message', onMessage );
		return () => host.removeEventListener( 'message', onMessage );
	}, [ autoHeight ] );

	return (
		<iframe
			ref={ ref }
			className="ppmd-frame"
			title={ title }
			sandbox="allow-scripts allow-popups allow-popups-to-escape-sandbox allow-downloads"
			srcDoc={ doc }
			// Inline, because the editor canvas does not load the plugin's stylesheet.
			style={ {
				display: 'block',
				width: '100%',
				border: 0,
				...( autoHeight ? { height: 120 } : {} ),
			} }
		/>
	);
}
