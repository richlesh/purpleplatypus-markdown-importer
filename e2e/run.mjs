/* eslint-disable no-console */
/**
 * End-to-end check of the editor UI against the local dev site, driven through system Chrome.
 *
 *   npm run e2e        (site must be running at PPMD_SITE, default http://localhost:8765)
 *
 * Screenshots go to /tmp/ppmd-e2e.
 */
import { chromium } from 'playwright-core';
import { mkdirSync, mkdtempSync, readFileSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const SITE = process.env.PPMD_SITE || 'http://localhost:8765';
const FIX = join(
	dirname( fileURLToPath( import.meta.url ) ),
	'..',
	'tests',
	'fixtures'
);
const SHOTS = '/tmp/ppmd-e2e';
mkdirSync( SHOTS, { recursive: true } );

/**
 * Identical images are shared between posts, and the dev site keeps images from earlier runs.
 * Give this run's images bytes no earlier run had, so they are really uploaded.
 *
 * @param {Buffer} bytes PNG or SVG file.
 * @param {string} tag   Distinguishes images within one run.
 */
const RUN = `${ Date.now() }-${ Math.random().toString( 36 ).slice( 2 ) }`;
const variant = ( bytes, tag = '' ) => {
	const text = bytes.subarray( 0, 4096 ).toString( 'latin1' );
	if ( /<svg[\s>]/i.test( text ) ) {
		return Buffer.from(
			bytes
				.toString( 'utf8' )
				.replace( /<svg\b/i, `<svg data-run="${ RUN }${ tag }"` )
		);
	}
	return Buffer.concat( [ bytes, Buffer.from( RUN + tag ) ] ); // Ignored after the end of a PNG.
};

// demo.md and this run's copies of its two images.
const DEMO = mkdtempSync( join( tmpdir(), 'ppmd-run-' ) );
writeFileSync(
	join( DEMO, 'demo.md' ),
	readFileSync( join( FIX, 'demo.md' ) )
);
for ( const f of [ 'mascot.png', 'mascot_cartoon.svg' ] ) {
	writeFileSync( join( DEMO, f ), variant( readFileSync( join( FIX, f ) ) ) );
}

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
const page = await (
	await browser.newContext( { viewport: { width: 1400, height: 1000 } } )
).newPage();
const consoleErrors = [];
page.on( 'pageerror', ( e ) => consoleErrors.push( String( e ) ) );
page.on( 'console', ( m ) => {
	if (
		m.type() === 'error' &&
		! /favicon|Failed to load resource/.test( m.text() )
	) {
		consoleErrors.push( m.text() );
	}
} );
const shot = ( name ) =>
	page.screenshot( { path: join( SHOTS, name + '.png' ) } );
const api = ( fn, arg ) => page.evaluate( fn, arg );

try {
	// Log in.
	await page.goto( `${ SITE }/wp-login.php` );
	await page.fill( '#user_login', 'admin' );
	await page.fill( '#user_pass', 'admin' );
	await page.click( '#wp-submit' );
	await page.waitForURL( /wp-admin/ );

	// New post, with the welcome guide switched off.
	await page.goto( `${ SITE }/wp-admin/post-new.php` );
	await page.waitForFunction(
		() =>
			window.wp &&
			wp.data &&
			wp.data.select( 'core/editor' ).getCurrentPostId()
	);
	await api( () => {
		wp.data
			.dispatch( 'core/preferences' )
			.set( 'core/edit-post', 'welcomeGuide', false );
		wp.data
			.dispatch( 'core/preferences' )
			.set( 'core/edit-post', 'fullscreenMode', false );
	} );
	await page.reload();
	await page.waitForFunction(
		() =>
			window.wp &&
			wp.data &&
			wp.data.select( 'core/editor' ).getCurrentPostId()
	);
	const postId = await api( () =>
		wp.data.select( 'core/editor' ).getCurrentPostId()
	);
	console.log( 'post', postId );

	// Open the Markdown sidebar.
	await page
		.getByRole( 'button', { name: 'Markdown', exact: true } )
		.first()
		.click();
	await page.getByRole( 'button', { name: 'Import Markdown…' } ).click();
	await shot( '01-import-pick' );

	// Choose the demo file together with its images.
	const chooser = page.waitForEvent( 'filechooser' );
	await page.getByRole( 'button', { name: 'Choose files…' } ).click();
	await (
		await chooser
	).setFiles(
		[ 'demo.md', 'mascot.png', 'mascot_cartoon.svg' ].map( ( f ) =>
			join( DEMO, f )
		)
	);
	await page.getByText( 'Front matter' ).waitFor();
	await shot( '02-import-review' );

	const rows = await page.locator( '.ppmd-table tbody tr' ).allInnerTexts();
	check( rows.length === 2, 'two images listed', JSON.stringify( rows ) );
	check(
		rows.every( ( r ) => /Will be uploaded/.test( r ) ),
		'both images matched to the chosen files',
		JSON.stringify( rows )
	);
	check(
		( await page.getByText( 'Title: Markdown Feature Demo' ).count() ) ===
			1,
		'front matter title offered'
	);
	check(
		( await page
			.getByText( /Tags: markdown, demo, documentation/ )
			.count() ) === 1,
		'front matter tags offered'
	);

	// Preview before importing: images come from the chosen files.
	await page.getByRole( 'button', { name: 'Preview', exact: true } ).click();
	const frame = page.frameLocator( '.ppmd-preview-modal iframe' );
	await frame.locator( 'h1' ).first().waitFor();
	await page.waitForTimeout( 2500 );
	const previewImg = await frame.locator( 'img[src^="data:"]' ).count();
	check(
		previewImg >= 2,
		'preview shows the not-yet-uploaded images',
		String( previewImg )
	);
	check(
		( await frame.locator( 'mjx-container' ).count() ) > 0,
		'preview typesets math'
	);
	check(
		( await frame.locator( 'pre code.hljs' ).count() ) > 0,
		'preview highlights code'
	);
	const previewScroll = await page.evaluate(
		() =>
			[ ...document.querySelectorAll( '.ppmd-preview-modal *' ) ].filter(
				( el ) =>
					el.tagName !== 'IFRAME' &&
					el.scrollHeight > el.clientHeight + 1 &&
					/(auto|scroll)/.test(
						window.getComputedStyle( el ).overflowY
					)
			).length
	);
	check( previewScroll === 0, 'preview dialog has no outer scrollbar' );
	await shot( '03-preview' );
	await page.keyboard.press( 'Escape' );

	// Import.
	await page.getByRole( 'button', { name: 'Import', exact: true } ).click();
	await page
		.locator( '.ppmd-done .components-notice__content' )
		.waitFor( { timeout: 60000 } );
	await shot( '04-import-done' );
	check(
		( await page.getByText( /2 uploaded, 0 already/ ).count() ) === 1,
		'report says 2 images uploaded'
	);
	await page
		.getByRole( 'button', { name: 'Close', exact: true } )
		.and( page.locator( '.is-primary' ) )
		.click();

	const state = await api( () => {
		const ed = wp.data.select( 'core/editor' );
		return {
			title: ed.getEditedPostAttribute( 'title' ),
			slug: ed.getEditedPostAttribute( 'slug' ),
			source: ed.getEditedPostAttribute( 'meta' )._ppmd_source,
			file: ed.getEditedPostAttribute( 'meta' )._ppmd_file,
			blocks: wp.data
				.select( 'core/block-editor' )
				.getBlocks()
				.map( ( b ) => ( { name: b.name, valid: b.isValid } ) ),
			tags: ed.getEditedPostAttribute( 'tags' ).length,
		};
	} );
	check(
		state.title === 'Markdown Feature Demo',
		'title taken from front matter',
		state.title
	);
	check( state.file === 'demo.md', 'file name stored', state.file );
	check(
		state.blocks.length === 1 &&
			state.blocks[ 0 ].name === 'ppmd/markdown' &&
			state.blocks[ 0 ].valid,
		'one valid Markdown block',
		JSON.stringify( state.blocks )
	);
	check( state.tags === 3, 'three tags assigned', String( state.tags ) );
	check(
		state.source.startsWith( '---\ntitle:' ) &&
			state.source.includes( '![Purple Platypus](mascot.png)' ),
		'Markdown source kept as written (relative image paths intact)'
	);
	await shot( '05-editor-after-import' );

	// Save as draft.
	await page.getByRole( 'button', { name: 'Save draft' } ).click();
	await page.waitForFunction(
		() =>
			! wp.data.select( 'core/editor' ).isSavingPost() &&
			! wp.data.select( 'core/editor' ).isEditedPostDirty(),
		null,
		{ timeout: 30000 }
	);

	const saved = await api( async ( id ) => {
		const post = await wp.apiFetch( {
			path: `/wp/v2/posts/${ id }?context=edit`,
		} );
		return {
			content: post.content.raw,
			slug: post.slug,
			source: post.meta._ppmd_source,
		};
	}, postId );
	check(
		saved.content.startsWith( '<!-- wp:ppmd/markdown -->' ),
		'saved content is the Markdown block'
	);
	// Images live in a folder named after the saved slug, also when WordPress had to add -2 to it.
	const folder = saved.slug;
	check(
		new RegExp( `/uploads/${ folder }/mascot[^"]*\\.png` ).test(
			saved.content
		),
		'png rewritten to the slug folder in uploads',
		saved.slug
	);
	check(
		new RegExp( `/uploads/${ folder }/mascot_cartoon[^"]*\\.svg` ).test(
			saved.content
		),
		'svg rewritten to the slug folder in uploads'
	);
	check(
		! /src="mascot/.test( saved.content ),
		'no relative image paths left in the HTML'
	);
	check(
		saved.source === state.source,
		'stored Markdown identical to the imported text'
	);

	check(
		! saved.content.includes( 'id="markdown-feature-demo"' ),
		'first heading that repeats the title is left out of the page'
	);
	check(
		saved.content.includes( 'id="h1-heading"' ),
		'other level-1 headings stay'
	);
	check(
		/href="#15-github-flavored-markdown-extensions"/.test( saved.content ),
		'links to headings still match their ids'
	);
	const mediaUrls = () =>
		api(
			async ( id ) =>
				(
					await wp.apiFetch( {
						path: `/wp/v2/media?parent=${ id }&per_page=50`,
					} )
				).map( ( m ) => m.source_url ),
			postId
		);
	const media = await mediaUrls();
	check(
		media.length === 2,
		'two Media Library items: one PNG and one SVG',
		JSON.stringify( media )
	);
	check(
		media.every( ( u ) => ! /-\d+x\d+\./.test( u ) ),
		'no resized copies'
	);
	const sizeProbe = await page.request.get(
		media
			.find( ( u ) => u.endsWith( '.png' ) )
			.replace( '.png', '-150x150.png' )
	);
	check(
		sizeProbe.status() === 404,
		'no 150x150 file on disk',
		String( sizeProbe.status() )
	);
	check(
		( saved.content.match( /src="[^"]*mascot[^"/]*\.png"/g ) || [] )
			.length >= 3,
		'the PNG is used several times in the page'
	);

	// Reload: the block must still validate, and the sidebar shows the file.
	await page.reload();
	await page.waitForFunction(
		() =>
			window.wp &&
			wp.data &&
			wp.data.select( 'core/block-editor' ).getBlocks().length > 0
	);
	const reloaded = await api( () =>
		wp.data
			.select( 'core/block-editor' )
			.getBlocks()
			.map( ( b ) => ( { name: b.name, valid: b.isValid } ) )
	);
	check(
		reloaded.length === 1 && reloaded[ 0 ].valid,
		'block is valid after reload',
		JSON.stringify( reloaded )
	);
	await page
		.getByRole( 'button', { name: 'Markdown', exact: true } )
		.first()
		.click()
		.catch( () => {} );
	// Measured from the page, without attaching to the editor canvas frame.
	const measureBlock = () =>
		api( () => {
			const canvas = document.querySelector(
				'iframe[name="editor-canvas"]'
			);
			const f = canvas.contentDocument.querySelector( '.ppmd-frame' );
			return {
				width: f.getBoundingClientRect().width,
				height: f.getBoundingClientRect().height,
				canvas: canvas.contentDocument.documentElement.clientWidth,
			};
		} );
	await page
		.waitForFunction(
			() => {
				const c = document.querySelector(
					'iframe[name="editor-canvas"]'
				);
				const f = c && c.contentDocument.querySelector( '.ppmd-frame' );
				return f && f.getBoundingClientRect().height > 3000;
			},
			null,
			{ timeout: 15000 }
		)
		.catch( () => {} );
	const frameBox = await measureBlock();
	check(
		frameBox.width > frameBox.canvas * 0.9,
		'block preview fills the editor width',
		JSON.stringify( frameBox )
	);
	check(
		frameBox.height > 3000,
		'block preview is as tall as the post',
		JSON.stringify( frameBox )
	);
	await shot( '06-editor-reloaded' );
	check(
		( await page.getByText( 'demo.md' ).count() ) > 0,
		'sidebar shows the imported file name'
	);
	const download = page.getByRole( 'button', { name: 'Download .md' } );
	check(
		await download.evaluate( ( b ) =>
			b.classList.contains( 'is-secondary' )
		),
		'Download .md has a border like the other buttons'
	);
	const about = page.getByRole( 'link', { name: /Get PurplePlatypus/ } );
	check(
		( await about.getAttribute( 'href' ) ) ===
			'https://www.glowingcat.com/PurplePlatypus.html' &&
			( await about.getAttribute( 'target' ) ) === '_blank' &&
			/noopener/.test( ( await about.getAttribute( 'rel' ) ) || '' ),
		'About panel links to PurplePlatypus in a new tab'
	);

	// The sidebar switch brings the first heading back, and takes it away again.
	const dropSwitch = page.getByLabel(
		'Leave out a first heading that repeats the title'
	);
	await dropSwitch.waitFor();
	check( await dropSwitch.isChecked(), 'sidebar switch is on by default' );
	const blockHtml = () =>
		api(
			() =>
				wp.data.select( 'core/block-editor' ).getBlocks()[ 0 ]
					.attributes.html
		);
	await dropSwitch.uncheck();
	await page.waitForFunction( () =>
		wp.data
			.select( 'core/block-editor' )
			.getBlocks()[ 0 ]
			.attributes.html.includes( 'id="markdown-feature-demo"' )
	);
	check( true, 'switching off shows the first heading again' );
	await dropSwitch.check();
	await page.waitForFunction(
		() =>
			! wp.data
				.select( 'core/block-editor' )
				.getBlocks()[ 0 ]
				.attributes.html.includes( 'id="markdown-feature-demo"' )
	);
	check(
		! ( await blockHtml() ).includes( 'id="markdown-feature-demo"' ),
		'switching on leaves it out again'
	);

	// Edit the Markdown.
	await page.getByRole( 'button', { name: 'Edit Markdown…' } ).click();
	const ta = page.locator( 'textarea.ppmd-source' );
	await ta.waitFor();
	const efr = page.frameLocator( '.ppmd-edit-modal iframe' );
	await efr.locator( 'h1' ).first().waitFor();
	await ta.press( 'Control+End' );
	await ta.press( 'Meta+ArrowDown' );
	await ta.type(
		'\n\n## Added in the editor\n\nNew paragraph with $x^2$ and :tada:.\n'
	);
	await efr
		.getByRole( 'heading', { name: 'Added in the editor' } )
		.waitFor( { timeout: 15000 } );
	check( true, 'live preview updates while typing' );
	await shot( '07-edit' );
	await page.getByRole( 'button', { name: 'Cancel' } ).click();
	await page.getByRole( 'heading', { name: 'Discard changes?' } ).waitFor();
	await page.getByRole( 'button', { name: 'Keep editing' } ).click();
	check(
		( await ta.inputValue() ).includes( 'Added in the editor' ),
		'cancel asks before discarding, and keeps the text'
	);
	await page.getByRole( 'button', { name: 'Apply to post' } ).click();
	await page.locator( '.ppmd-edit-modal' ).waitFor( { state: 'detached' } );
	await page.getByRole( 'button', { name: 'Save draft' } ).click();
	await page.waitForFunction(
		() =>
			! wp.data.select( 'core/editor' ).isSavingPost() &&
			! wp.data.select( 'core/editor' ).isEditedPostDirty(),
		null,
		{ timeout: 30000 }
	);
	const edited = await api(
		async ( id ) =>
			(
				await wp.apiFetch( {
					path: `/wp/v2/posts/${ id }?context=edit`,
				} )
			).content.raw,
		postId
	);
	check(
		edited.includes( 'Added in the editor' ) && edited.includes( '🎉' ),
		'edit saved and regenerated'
	);
	check(
		/uploads\/[^"]+mascot/.test( edited ),
		're-render kept the uploaded image URLs'
	);

	// Changing the slug moves the images and keeps the page working.
	const before = await mediaUrls();
	const newSlug = `moved-${ Date.now() }`;
	await api(
		( s ) => wp.data.dispatch( 'core/editor' ).editPost( { slug: s } ),
		newSlug
	);
	await page.getByRole( 'button', { name: 'Save draft' } ).click();
	await page.waitForFunction(
		() =>
			! wp.data.select( 'core/editor' ).isSavingPost() &&
			! wp.data.select( 'core/editor' ).isEditedPostDirty(),
		null,
		{ timeout: 30000 }
	);
	const after = await mediaUrls();
	check(
		after.length === 2 &&
			after.every( ( u ) => u.includes( `/uploads/${ newSlug }/` ) ),
		'images moved to the new slug folder',
		JSON.stringify( after )
	);
	const moved = await api(
		async ( id ) =>
			(
				await wp.apiFetch( {
					path: `/wp/v2/posts/${ id }?context=edit`,
				} )
			).content.raw,
		postId
	);
	check(
		! moved.includes( `/uploads/${ saved.slug }/` ) &&
			moved.includes( `/uploads/${ newSlug }/` ),
		'page now points at the new folder'
	);
	check(
		( await page.request.get( before[ 0 ] ) ).status() === 404,
		'old image address is gone'
	);
	check(
		( await page.request.get( after[ 0 ] ) ).status() === 200,
		'new image address works'
	);

	// Re-import a changed file: same images are reused.
	await page.getByRole( 'button', { name: 'Re-import…' } ).click();
	const chooser2 = page.waitForEvent( 'filechooser' );
	await page.getByRole( 'button', { name: 'Choose files…' } ).click();
	await (
		await chooser2
	).setFiles( [ 'emoji_demo.md' ].map( ( f ) => join( FIX, f ) ) );
	await page
		.getByText( 'Front matter' )
		.or( page.getByRole( 'button', { name: 'Replace and import' } ) )
		.first()
		.waitFor();
	await shot( '08-reimport-review' );
	await page.getByRole( 'button', { name: 'Replace and import' } ).click();
	await page
		.locator( '.ppmd-done .components-notice__content' )
		.waitFor( { timeout: 60000 } );
	await page
		.getByRole( 'button', { name: 'Close', exact: true } )
		.and( page.locator( '.is-primary' ) )
		.click();
	const afterRe = await api(
		() =>
			wp.data.select( 'core/editor' ).getEditedPostAttribute( 'meta' )
				._ppmd_file
	);
	check(
		afterRe === 'emoji_demo.md',
		're-import replaced the stored file',
		afterRe
	);

	// Front end.
	await page.getByRole( 'button', { name: 'Save draft' } ).click();
	await page.waitForFunction(
		() =>
			! wp.data.select( 'core/editor' ).isSavingPost() &&
			! wp.data.select( 'core/editor' ).isEditedPostDirty(),
		null,
		{ timeout: 30000 }
	);
	await api(
		async ( id ) =>
			wp.apiFetch( {
				path: `/wp/v2/posts/${ id }`,
				method: 'POST',
				data: { status: 'publish' },
			} ),
		postId
	);
	const link = await api(
		async ( id ) =>
			( await wp.apiFetch( { path: `/wp/v2/posts/${ id }` } ) ).link,
		postId
	);
	await page.goto( link );
	await page.waitForTimeout( 1500 );
	await shot( '09-frontend' );
	check(
		( await page.locator( '.ppmd-markdown' ).count() ) === 1,
		'front end shows the generated page'
	);

	// A second post that imports the same files uses the first post's two files.
	const firstUrls = [ ...after ].sort();
	await page.goto( `${ SITE }/wp-admin/post-new.php` );
	await page.waitForFunction(
		() =>
			window.wp &&
			wp.data &&
			wp.data.select( 'core/editor' ).getCurrentPostId()
	);
	await page
		.getByRole( 'button', { name: 'Markdown', exact: true } )
		.first()
		.click();
	await page.getByRole( 'button', { name: 'Import Markdown…' } ).click();
	const chooser3 = page.waitForEvent( 'filechooser' );
	await page.getByRole( 'button', { name: 'Choose files…' } ).click();
	await (
		await chooser3
	).setFiles(
		[ 'demo.md', 'mascot.png', 'mascot_cartoon.svg' ].map( ( f ) =>
			join( DEMO, f )
		)
	);
	await page.getByRole( 'button', { name: 'Import', exact: true } ).click();
	await page
		.locator( '.ppmd-done .components-notice__content' )
		.first()
		.waitFor( { timeout: 60000 } );
	const secondReport = await page.locator( '.ppmd-done' ).innerText();
	check(
		/0 uploaded, 2 already/.test( secondReport ),
		'second post: both images reused, nothing uploaded',
		secondReport
	);
	await page
		.getByRole( 'button', { name: 'Close', exact: true } )
		.and( page.locator( '.is-primary' ) )
		.click();
	await page.getByRole( 'button', { name: 'Save draft' } ).click();
	await page.waitForFunction(
		() =>
			! wp.data.select( 'core/editor' ).isSavingPost() &&
			! wp.data.select( 'core/editor' ).isEditedPostDirty(),
		null,
		{ timeout: 30000 }
	);
	const second = await api( async () => {
		const id = wp.data.select( 'core/editor' ).getCurrentPostId();
		const p = await wp.apiFetch( {
			path: `/wp/v2/posts/${ id }?context=edit`,
		} );
		const own = await wp.apiFetch( {
			path: `/wp/v2/media?parent=${ id }&per_page=50`,
		} );
		return { content: p.content.raw, own: own.length };
	} );
	const secondSrcs = [
		...new Set(
			[
				...second.content.matchAll( /src="([^"]*\/uploads\/[^"]+)"/g ),
			].map( ( m ) => m[ 1 ] )
		),
	].sort();
	check(
		second.own === 0,
		'second post added no Media Library items',
		String( second.own )
	);
	check(
		JSON.stringify( secondSrcs ) === JSON.stringify( firstUrls ),
		"second post's page uses the first post's files",
		JSON.stringify( { secondSrcs, firstUrls } )
	);

	check(
		consoleErrors.length === 0,
		'no editor console errors',
		consoleErrors.slice( 0, 3 ).join( ' | ' )
	);
} catch ( e ) {
	failures++;
	console.log( 'ERROR', e.message );
	console.log(
		'editor state',
		await page
			.evaluate( () =>
				JSON.stringify( {
					saving: wp.data.select( 'core/editor' ).isSavingPost(),
					dirty: wp.data.select( 'core/editor' ).isEditedPostDirty(),
					edits: Object.keys(
						wp.data.select( 'core/editor' ).getPostEdits()
					),
					notices: wp.data
						.select( 'core/notices' )
						.getNotices()
						.map( ( n ) => n.content ),
				} )
			)
			.catch( () => 'n/a' )
	);
	await shot( 'error' ).catch( () => {} );
} finally {
	await browser.close();
}
console.log(
	failures ? `\n${ failures } check(s) failed` : '\nall checks passed'
);
process.exit( failures ? 1 : 0 );
