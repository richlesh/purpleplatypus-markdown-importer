/* eslint-disable no-console */
/**
 * End-to-end check of links to other Markdown files in the block editor: the import dialog lists
 * them, a post can be chosen for one that matches nothing, and the choice is saved with the post.
 *
 *   node e2e/links.mjs     (site must be running at PPMD_SITE, default http://localhost:8765)
 */
import { chromium } from 'playwright-core';

const SITE = process.env.PPMD_SITE || 'http://localhost:8765';
const RUN = Date.now().toString( 36 );

let failures = 0;
const check = ( ok, message ) => {
	console.log( `${ ok ? 'PASS' : 'FAIL' }  ${ message }` );
	if ( ! ok ) {
		failures++;
	}
};

const browser = await chromium.launch( {
	executablePath:
		'/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
	headless: true,
} );
const page = await (
	await browser.newContext( { viewport: { width: 1400, height: 1000 } } )
).newPage();
const errors = [];
page.on( 'pageerror', ( e ) => errors.push( String( e ) ) );
const api = ( path, options = {} ) =>
	page.evaluate(
		( [ p, o ] ) => window.wp.apiFetch( { path: p, ...o } ),
		[ path, options ]
	);

const ids = [];
try {
	await page.goto( `${ SITE }/wp-login.php` );
	await page.fill( '#user_login', 'admin' );
	await page.fill( '#user_pass', 'admin' );
	await page.click( '#wp-submit' );
	await page.waitForURL( /wp-admin/ );

	await page.goto( `${ SITE }/wp-admin/post-new.php` );
	const ready = () =>
		page.waitForFunction( () =>
			window.wp?.data?.select( 'core/editor' )?.getCurrentPostId()
		);
	await ready();
	await page.evaluate( () => {
		window.wp.data
			.dispatch( 'core/preferences' )
			.set( 'core/edit-post', 'welcomeGuide', false );
	} );
	await page.reload();
	await ready();
	const postId = await page.evaluate( () =>
		window.wp.data.select( 'core/editor' ).getCurrentPostId()
	);
	ids.push( postId );

	const target = await api( '/wp/v2/posts', {
		method: 'POST',
		data: { title: `Link Target ${ RUN }`, status: 'draft' },
	} );
	ids.push( target.id );

	await page
		.getByRole( 'button', { name: 'Markdown', exact: true } )
		.first()
		.click();
	await page.getByRole( 'button', { name: 'Import Markdown…' } ).click();
	const chooser = page.waitForEvent( 'filechooser' );
	await page.getByRole( 'button', { name: 'Choose files…' } ).click();
	await (
		await chooser
	).setFiles( [
		{
			name: 'page.md',
			mimeType: 'text/markdown',
			buffer: Buffer.from(
				`# Page ${ RUN }\n\nSee [the other](other.md#part).\n`
			),
		},
	] );
	await page.getByText( 'Links to other files' ).first().waitFor();
	check(
		( await page.getByText( 'No imported file matches' ).count() ) === 1,
		'unresolved link is flagged'
	);

	const pathField = page.getByLabel( 'Path in the project' );
	check(
		( await pathField.inputValue() ) === 'page.md',
		'a single file has its name as its path'
	);
	await pathField.fill( `/site-${ RUN }/./page.md` );
	await pathField.blur();
	await page.waitForFunction(
		( want ) =>
			document.querySelector( '.ppmd-review input[type="text"]' )
				?.value === want,
		`site-${ RUN }/page.md`
	);
	await page.getByRole( 'button', { name: 'Choose a post…' } ).click();
	await page.locator( '.ppmd-picker input' ).fill( `Link Target ${ RUN }` );
	await page
		.locator( `[role="option"]:has-text("Link Target ${ RUN }")` )
		.click();
	await page.getByText( 'your choice' ).waitFor();
	check(
		( await page.getByText( `Goes to “Link Target ${ RUN }”` ).count() ) ===
			1,
		'chosen post is shown'
	);

	await page.getByRole( 'button', { name: 'Import', exact: true } ).click();
	await page
		.locator( '.components-notice__content' )
		.getByText( 'The Markdown is in the editor' )
		.waitFor();
	await page.locator( '.ppmd-done .is-primary' ).click();
	await page.evaluate( () =>
		window.wp.data.dispatch( 'core/editor' ).savePost()
	);
	await page.waitForFunction(
		() => ! window.wp.data.select( 'core/editor' ).isSavingPost()
	);
	await page.waitForTimeout( 500 );

	const saved = await api(
		`/wp/v2/posts/${ postId }?context=edit&_fields=content,link,meta`
	);
	check(
		saved.meta._ppmd_path === `site-${ RUN }/page.md`,
		'the path typed in the dialog was saved with the post'
	);
	check(
		saved.meta._ppmd_links?.[ 'other.md' ] === target.id,
		'the choice was saved with the post'
	);
	check(
		saved.content.raw.includes( `href="${ target.link }#part"` ),
		'the saved page links to the chosen post'
	);

	// Sidebar after a reload: the link is listed and the choice can be cleared.
	await page.reload();
	await ready();
	// The editor remembers that the sidebar was open.
	if (
		! ( await page
			.locator( '.ppmd-side-buttons' )
			.isVisible()
			.catch( () => false ) )
	) {
		await page
			.getByRole( 'button', { name: 'Markdown', exact: true } )
			.first()
			.click();
	}
	await page.getByText( 'Links to other files' ).first().waitFor();
	await page.getByRole( 'button', { name: 'Clear' } ).click();
	await page.getByText( 'No imported file matches' ).waitFor();
	check( true, 'clearing the choice in the sidebar flags the link again' );
} catch ( e ) {
	console.log( 'ERROR', e.message );
	failures++;
	await page
		.screenshot( { path: '/tmp/ppmd-links-error.png', fullPage: true } )
		.catch( () => {} );
} finally {
	for ( const id of ids ) {
		await api( `/wp/v2/posts/${ id }?force=true`, {
			method: 'DELETE',
		} ).catch( () => {} );
	}
	await browser.close();
}
check( errors.length === 0, `no script errors ${ errors.join( '; ' ) }` );
console.log( failures ? `${ failures } FAILED` : 'ALL PASSED' );
process.exit( failures ? 1 : 0 );
