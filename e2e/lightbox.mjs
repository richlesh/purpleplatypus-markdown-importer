/* eslint-disable no-console, @wordpress/no-global-active-element */
/* global innerWidth, innerHeight, MouseEvent */
/**
 * Right-click lightbox on the published page and in the editor's Preview dialog.
 *   node e2e/lightbox.mjs <post id>   (a post with an image, an SVG and a Mermaid diagram)
 */
import { chromium } from 'playwright-core';
import { readFileSync } from 'node:fs';

const SITE = process.env.PPMD_SITE || 'http://localhost:8765';
const id = process.argv[ 2 ];
let failures = 0;
const check = ( ok, label, extra = '' ) => {
	console.log(
		`${ ok ? 'PASS' : 'FAIL' }  ${ label }${
			! ok && extra ? '  -> ' + extra : ''
		}`
	);
	if ( ! ok ) {
		failures++;
	}
};
const browser = await chromium.launch( {
	executablePath:
		'/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
	headless: true,
} );
const context = await browser.newContext( {
	viewport: { width: 1400, height: 900 },
	acceptDownloads: true,
} );
const page = await context.newPage();
const errors = [];
page.on( 'pageerror', ( e ) => errors.push( String( e ) ) );

/** State of the lightbox in a page or frame. */
const state = ( where ) =>
	where.evaluate( () => {
		const o = document.querySelector( '.ppmd-lightbox' );
		const c =
			o &&
			o.querySelector(
				'.ppmd-lightbox-wrapper img, .ppmd-lightbox-wrapper svg'
			);
		const r = c ? c.getBoundingClientRect() : null;
		return {
			open: !! o && o.classList.contains( 'is-active' ),
			kind: c ? c.tagName.toLowerCase() : '',
			w: r ? Math.round( r.width ) : 0,
			h: r ? Math.round( r.height ) : 0,
			vw: innerWidth,
			vh: innerHeight,
			focus:
				document.activeElement &&
				document.activeElement.getAttribute( 'aria-label' ),
		};
	} );

try {
	await page.goto( `${ SITE }/wp-login.php` );
	await page.fill( '#user_login', 'admin' );
	await page.fill( '#user_pass', 'admin' );
	await page.click( '#wp-submit' );
	await page.waitForURL( /wp-admin/ );

	// ---- Published page ----
	await page.goto( `${ SITE }/?p=${ id }` );
	await page
		.locator( '.ppmd-markdown .mermaid svg' )
		.waitFor( { timeout: 15000 } );

	await page
		.locator( '.ppmd-markdown img[alt="Mascot photo"]' )
		.click( { button: 'right' } );
	await page.waitForTimeout( 300 );
	let s = await state( page );
	check(
		s.open && s.kind === 'img',
		'right-click on an image opens the lightbox',
		JSON.stringify( s )
	);
	check(
		s.h > s.vh * 0.8 || s.w > s.vw * 0.8,
		'image is fitted to the window, larger than on the page',
		JSON.stringify( s )
	);
	check( s.focus === 'Close', 'focus moves to the Close button' );
	await page.screenshot( { path: '/tmp/ppmd-e2e/lightbox-image.png' } );
	const before = s.w;
	await page.getByRole( 'button', { name: 'Zoom in' } ).click();
	s = await state( page );
	check( s.w > before, 'Zoom in enlarges it', `${ before } -> ${ s.w }` );
	await page.getByRole( 'button', { name: 'Zoom out' } ).click();
	await page.getByRole( 'button', { name: 'Zoom out' } ).click();
	check( ( await state( page ) ).w < before, 'Zoom out shrinks it' );
	await page.getByRole( 'button', { name: 'Fit to window' } ).click();
	check(
		Math.abs( ( await state( page ) ).w - before ) <= 2,
		'Fit to window restores the fitted size'
	);
	let [ dl ] = await Promise.all( [
		page.waitForEvent( 'download' ),
		page.getByRole( 'button', { name: 'Download' } ).click(),
	] );
	check(
		/^mascot(-\d+)?\.png$/.test( dl.suggestedFilename() ),
		'Download saves the image under its file name',
		dl.suggestedFilename()
	);
	check(
		readFileSync( await dl.path() )
			.subarray( 1, 4 )
			.toString() === 'PNG',
		'the downloaded file is the PNG'
	);
	check(
		( await state( page ) ).open,
		'the lightbox stays open after downloading'
	);
	await page.keyboard.press( 'Escape' );
	check( ! ( await state( page ) ).open, 'Escape closes it' );

	await page
		.locator( '.ppmd-markdown img[alt="Vector"]' )
		.click( { button: 'right' } );
	await page.waitForTimeout( 300 );
	s = await state( page );
	check(
		s.open && s.kind === 'img' && s.w > 300,
		'right-click on an SVG image opens it, fitted',
		JSON.stringify( s )
	);
	[ dl ] = await Promise.all( [
		page.waitForEvent( 'download' ),
		page.getByRole( 'button', { name: 'Download' } ).click(),
	] );
	check(
		/\.svg$/.test( dl.suggestedFilename() ) &&
			readFileSync( await dl.path(), 'utf8' ).includes( '<svg' ),
		'Download saves the SVG image',
		dl.suggestedFilename()
	);
	await page.getByRole( 'button', { name: 'Close' } ).click();
	check( ! ( await state( page ) ).open, 'the Close button closes it' );

	await page
		.locator( '.ppmd-markdown .mermaid svg' )
		.click( { button: 'right', position: { x: 20, y: 20 } } );
	await page.waitForTimeout( 300 );
	s = await state( page );
	check(
		s.open && s.kind === 'svg' && s.h > 200,
		'right-click on a Mermaid diagram opens it',
		JSON.stringify( s )
	);
	await page.screenshot( { path: '/tmp/ppmd-e2e/lightbox-mermaid.png' } );
	[ dl ] = await Promise.all( [
		page.waitForEvent( 'download' ),
		page.getByRole( 'button', { name: 'Download' } ).click(),
	] );
	const diagram = readFileSync( await dl.path(), 'utf8' );
	check(
		dl.suggestedFilename() === 'diagram.svg' &&
			diagram.startsWith( '<?xml' ) &&
			diagram.includes( 'xmlns="http://www.w3.org/2000/svg"' ) &&
			diagram.includes( 'Choice' ),
		'Download saves the diagram as a standalone diagram.svg',
		dl.suggestedFilename() + ' ' + diagram.slice( 0, 100 )
	);
	// Labels must be SVG text, which every viewer shows, not HTML inside <foreignObject>.
	check(
		! diagram.includes( '<foreignObject' ) &&
			[ 'Start', 'Choice', 'One', 'Two' ].every( ( w ) =>
				new RegExp( `<text[^>]*>(?:<tspan[^>]*>)*[^<]*${ w }` ).test(
					diagram
				)
			),
		'the saved diagram has its labels as SVG text',
		diagram.slice( 0, 200 )
	);
	await page.mouse.click( 5, s.vh - 5 );
	check( ! ( await state( page ) ).open, 'a click outside closes it' );

	const emoji = page.locator( '.ppmd-markdown img.emoji' );
	if ( await emoji.count() ) {
		await emoji.first().click( { button: 'right' } );
		check( ! ( await state( page ) ).open, 'an emoji does not open it' );
	}
	// Right-click on ordinary page text keeps the browser menu.
	const prevented = await page.evaluate( () => {
		const el = document.querySelector( '.ppmd-markdown p' );
		const ev = new MouseEvent( 'contextmenu', {
			bubbles: true,
			cancelable: true,
		} );
		el.dispatchEvent( ev );
		return ev.defaultPrevented;
	} );
	check( ! prevented, 'right-click on text keeps the normal browser menu' );

	// ---- Editor: Preview dialog has it; the inline preview does not ----
	await page.goto( `${ SITE }/wp-admin/post.php?post=${ id }&action=edit` );
	await page.waitForFunction(
		() =>
			window.wp &&
			wp.data &&
			wp.data.select( 'core/block-editor' ).getBlocks().length > 0
	);
	await page.waitForTimeout( 2500 );
	const inline = page
		.frames()
		.find(
			( f ) =>
				f.parentFrame() && f.parentFrame().name() === 'editor-canvas'
		);
	check(
		!! inline &&
			( await inline.evaluate(
				() => ! document.querySelector( 'script[src*="lightbox.js"]' )
			) ),
		'inline editor preview has no lightbox'
	);

	await page.evaluate( () =>
		wp.data.dispatch( 'ppmd/ui' ).open( 'preview' )
	);
	await page.locator( '.ppmd-preview-modal iframe' ).waitFor();
	await page.waitForTimeout( 2500 );
	const frame = page
		.frames()
		.find(
			( f ) =>
				f !== page.mainFrame() &&
				f.parentFrame() === page.mainFrame() &&
				f.url().startsWith( 'about:srcdoc' )
		);
	check( !! frame, 'preview frame found' );
	await frame
		.locator( 'img[alt="Mascot photo"]' )
		.click( { button: 'right' } );
	await page.waitForTimeout( 300 );
	s = await state( frame );
	check(
		s.open && s.w > 300,
		'Preview dialog: right-click opens the lightbox inside the preview',
		JSON.stringify( s )
	);
	await page.screenshot( { path: '/tmp/ppmd-e2e/lightbox-preview.png' } );
	const outcome = await Promise.race( [
		page
			.waitForEvent( 'download', { timeout: 8000 } )
			.then( ( d ) => 'download ' + d.suggestedFilename() ),
		context.waitForEvent( 'page', { timeout: 8000 } ).then( async ( p ) => {
			await p.waitForLoadState().catch( () => {} );
			return 'tab ' + p.url();
		} ),
		frame
			.locator( 'button[aria-label="Download"]' )
			.click()
			.then( () => new Promise( () => {} ) ),
	] ).catch( ( e ) => 'nothing: ' + e.message );
	check(
		/^(download mascot|tab .*mascot)/.test( outcome ),
		'Preview dialog: Download saves or opens the image',
		outcome
	);
	console.log( '      preview dialog download ->', outcome );
	for ( const p of context.pages() ) {
		if ( p !== page ) {
			await p.close();
		}
	}
	await frame.locator( 'button[aria-label="Close"]' ).click();
	check( ! ( await state( frame ) ).open, 'Preview dialog: Close works' );

	check(
		errors.length === 0,
		'no script errors',
		errors.slice( 0, 3 ).join( ' | ' )
	);
} catch ( e ) {
	failures++;
	console.log( 'ERROR', e.message );
	await page
		.screenshot( { path: '/tmp/ppmd-e2e/lightbox-error.png' } )
		.catch( () => {} );
} finally {
	await browser.close();
}
console.log(
	failures ? `\n${ failures } check(s) failed` : '\nall checks passed'
);
process.exit( failures ? 1 : 0 );
