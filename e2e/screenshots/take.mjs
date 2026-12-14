/* eslint-disable no-console */
/**
 * Takes the five screenshots for the WordPress.org plugin page (wporg-assets/screenshot-N.png) on the
 * dev site. Imports tour.md and its image into a new post through the editor, as a user would.
 *
 *   node e2e/screenshots/take.mjs
 */
import { chromium } from 'playwright-core';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const SITE = process.env.PPMD_SITE || 'http://localhost:8765';
const HERE = dirname( fileURLToPath( import.meta.url ) );
const OUT = join( HERE, '..', '..', 'wporg-assets' );
const VIEW = { width: 1440, height: 900 };

const browser = await chromium.launch( {
	executablePath:
		'/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
	headless: true,
} );
// The dev site's SQLite plugin adds a database badge to the toolbar; it is not part of WordPress.
const HIDE =
	'#wp-admin-bar-sqlite-db-integration { display: none !important; }';
const shot = async ( page, n ) => {
	await page.addStyleTag( { content: HIDE } ).catch( () => {} );
	await page.screenshot( { path: join( OUT, `screenshot-${ n }.png` ) } );
};
const editorReady = ( page ) =>
	page.waitForFunction(
		() =>
			window.wp &&
			wp.data &&
			wp.data.select( 'core/editor' ).getCurrentPostId()
	);

const admin = await (
	await browser.newContext( { viewport: VIEW } )
).newPage();
await admin.goto( `${ SITE }/wp-login.php` );
await admin.fill( '#user_login', 'admin' );
await admin.fill( '#user_pass', 'admin' );
await admin.click( '#wp-submit' );
await admin.waitForURL( /wp-admin/ );

await admin.goto( `${ SITE }/wp-admin/post-new.php` );
await editorReady( admin );
await admin.evaluate( () => {
	wp.data
		.dispatch( 'core/preferences' )
		.set( 'core/edit-post', 'welcomeGuide', false );
	wp.data
		.dispatch( 'core/preferences' )
		.set( 'core/edit-post', 'fullscreenMode', false );
	wp.data
		.dispatch( 'core/preferences' )
		.set( 'core', 'distractionFree', false );
} );
await admin.reload();
await editorReady( admin );
const postId = await admin.evaluate( () =>
	wp.data.select( 'core/editor' ).getCurrentPostId()
);

// 2. The import dialog.
await admin
	.getByRole( 'button', { name: 'Markdown', exact: true } )
	.first()
	.click();
await admin.getByRole( 'button', { name: 'Import Markdown…' } ).click();
const chooser = admin.waitForEvent( 'filechooser' );
await admin.getByRole( 'button', { name: 'Choose files…' } ).click();
await (
	await chooser
).setFiles( [ join( HERE, 'tour.md' ), join( HERE, 'mascot_cartoon.svg' ) ] );
await admin.getByText( 'Front matter' ).waitFor();
await admin.waitForTimeout( 500 );
await shot( admin, 2 );

await admin.getByRole( 'button', { name: 'Import', exact: true } ).click();
await admin
	.locator( '.ppmd-done .components-notice__content' )
	.first()
	.waitFor( { timeout: 60000 } );
await admin
	.getByRole( 'button', { name: 'Close', exact: true } )
	.and( admin.locator( '.is-primary' ) )
	.click();
await admin.getByRole( 'button', { name: 'Save draft' } ).click();
await admin.waitForFunction(
	() =>
		! wp.data.select( 'core/editor' ).isSavingPost() &&
		! wp.data.select( 'core/editor' ).isEditedPostDirty(),
	null,
	{ timeout: 30000 }
);
const link = await admin.evaluate( async ( id ) => {
	const p = await wp.apiFetch( {
		path: `/wp/v2/posts/${ id }`,
		method: 'POST',
		data: { status: 'publish' },
	} );
	return p.link;
}, postId );

// 1. The editor: the generated page and the Markdown sidebar.
await admin.reload();
await editorReady( admin );
await admin.evaluate( () =>
	wp.data
		.dispatch( 'core/interface' )
		.enableComplementaryArea( 'core', 'ppmd/ppmd-sidebar' )
);
await admin.waitForTimeout( 5000 );
await shot( admin, 1 );

// 3. Editing the Markdown with the live preview, scrolled to the math and diagram.
await admin.evaluate( () => wp.data.dispatch( 'ppmd/ui' ).open( 'edit' ) );
const source = admin.locator( 'textarea.ppmd-source' );
await source.waitFor();
await admin.waitForTimeout( 4000 );
await source.evaluate( ( t ) => {
	const line = t.value
		.split( '\n' )
		.findIndex( ( l ) => l.startsWith( '> [!TIP]' ) );
	const lh = parseFloat( window.getComputedStyle( t ).lineHeight );
	t.scrollTop = Math.max( 0, line * lh - lh * 0.4 );
} );
const preview = admin
	.frames()
	.find(
		( f ) =>
			f.url().startsWith( 'about:srcdoc' ) &&
			f.parentFrame() === admin.mainFrame()
	);
await preview.evaluate( () =>
	document.getElementById( 'math' ).scrollIntoView()
);
await admin.waitForTimeout( 1500 );
await shot( admin, 3 );
await admin.keyboard.press( 'Escape' );
await admin.locator( '.ppmd-edit-modal' ).waitFor( { state: 'detached' } );

// 4. The Preview dialog, opened from the sidebar, scrolled to the math and diagram.
await admin.getByRole( 'button', { name: 'Preview', exact: true } ).click();
await admin.locator( '.ppmd-preview-modal iframe' ).waitFor();
const dialogHandle = await admin
	.locator( '.ppmd-preview-modal iframe' )
	.elementHandle();
let dialog = await dialogHandle.contentFrame();
for (
	let i = 0;
	i < 50 && ( ! dialog || ! dialog.url().startsWith( 'about:srcdoc' ) );
	i++
) {
	await admin.waitForTimeout( 100 );
	dialog = await dialogHandle.contentFrame();
}
await dialog.waitForFunction(
	() =>
		document.querySelector( 'mjx-container' ) &&
		document.querySelector( '.mermaid svg' )
);
await dialog.evaluate( () => {
	const tip = document.querySelector( '.callout' );
	window.scrollTo( 0, tip.getBoundingClientRect().top + window.scrollY - 16 );
} );
await admin.waitForTimeout( 1500 );
await shot( admin, 4 );
await admin.keyboard.press( 'Escape' );

// 5. The published page, as a visitor sees it, with the lightbox open on the diagram.
const visitor = await (
	await browser.newContext( { viewport: VIEW } )
).newPage();
await visitor.goto( link );
const diagram = visitor.locator( '.ppmd-markdown .mermaid svg' );
await diagram.waitFor( { timeout: 20000 } );
await diagram.scrollIntoViewIfNeeded();
await visitor.waitForTimeout( 1000 );
await diagram.click( { button: 'right', position: { x: 30, y: 30 } } );
await visitor.waitForTimeout( 800 );
await shot( visitor, 5 );

await browser.close();
console.log( 'post', postId, link );
