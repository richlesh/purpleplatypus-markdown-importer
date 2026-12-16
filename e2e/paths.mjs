/* eslint-disable no-console */
/**
 * End-to-end checks for the other ways to supply files: a TextPack, a ZIP, a folder, and images
 * linked from a web address. Needs the dev site on PPMD_SITE with several PHP workers:
 *
 *   PHP_CLI_SERVER_WORKERS=4 php -S localhost:8765 -t /path/to/wordpress
 *   node e2e/paths.mjs
 */
import { chromium } from 'playwright-core';
import { zipSync, strToU8 } from 'fflate';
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

const work = mkdtempSync( join( tmpdir(), 'ppmd-paths-' ) );
const PNG_FILE = readFileSync( join( FIX, 'mascot.png' ) );
const SVG_FILE = readFileSync( join( FIX, 'mascot_cartoon.svg' ) );
// Each scenario gets its own images, so one scenario does not reuse another's uploads.
const png = ( tag ) => variant( PNG_FILE, tag );
const svg = ( tag ) => variant( SVG_FILE, tag );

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

const newPost = async () => {
	await page.goto( `${ SITE }/wp-admin/post-new.php` );
	await page.waitForFunction(
		() =>
			window.wp &&
			wp.data &&
			wp.data.select( 'core/editor' ).getCurrentPostId()
	);
	await page.evaluate( () => {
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
	await page
		.getByRole( 'button', { name: 'Markdown', exact: true } )
		.first()
		.click();
	await page.getByRole( 'button', { name: 'Import Markdown…' } ).click();
};

/** Click one of the dialog's pick buttons and hand it files or a folder. */
const choose = async ( button, files ) => {
	const chooser = page.waitForEvent( 'filechooser' );
	await page.getByRole( 'button', { name: button } ).click();
	await ( await chooser ).setFiles( files );
	await page
		.locator( '.ppmd-review, .ppmd-pick .components-notice.is-error' )
		.first()
		.waitFor();
};

const rows = async () =>
	page.locator( '.ppmd-table tbody tr' ).evaluateAll( ( trs ) =>
		trs.map( ( tr ) => [
			tr.cells[ 0 ].innerText,
			// The status, without the name of the file it comes from.
			tr.cells[ 1 ].firstChild.textContent.trim(),
			tr.cells[ 1 ].querySelector( '.ppmd-plan-file' )?.innerText || '',
		] )
	);
const statusOf = async ( ref ) =>
	( await rows() ).find( ( r ) => r[ 0 ] === ref )?.[ 1 ];
const fileOf = async ( ref ) =>
	( await rows() ).find( ( r ) => r[ 0 ] === ref )?.[ 2 ];

const finish = async () => {
	await page
		.getByRole( 'button', { name: /^(Import|Replace and import)$/ } )
		.click();
	await page
		.locator( '.ppmd-done .components-notice__content' )
		.first()
		.waitFor( { timeout: 90000 } );
	const report = await page.locator( '.ppmd-done' ).innerText();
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
	const post = await page.evaluate( async () => {
		const id = wp.data.select( 'core/editor' ).getCurrentPostId();
		const p = await wp.apiFetch( {
			path: `/wp/v2/posts/${ id }?context=edit`,
		} );
		return {
			id,
			slug: p.slug,
			content: p.content.raw,
			source: p.meta._ppmd_source,
			file: p.meta._ppmd_file,
		};
	} );
	return { report, post };
};

try {
	await page.goto( `${ SITE }/wp-login.php` );
	await page.fill( '#user_login', 'admin' );
	await page.fill( '#user_pass', 'admin' );
	await page.click( '#wp-submit' );
	await page.waitForURL( /wp-admin/ );

	// ---- 1. TextPack: .textbundle folder zipped, with macOS junk inside ------------------------
	const md1 =
		'# Pack Test\n\nA TextPack.\n\n![Mascot](assets/mascot.png)\n\n![Vector art](assets/vec.svg)\n';
	writeFileSync(
		join( work, 'Pack.textpack' ),
		zipSync( {
			'Pack.textbundle/text.md': strToU8( md1 ),
			'Pack.textbundle/info.json': strToU8(
				'{"version":2,"type":"net.daringfireball.markdown"}'
			),
			'Pack.textbundle/assets/mascot.png': png( 'pack' ),
			'Pack.textbundle/assets/vec.svg': svg( 'pack' ),
			'__MACOSX/Pack.textbundle/._text.md': strToU8( 'junk' ),
			'__MACOSX/Pack.textbundle/assets/._mascot.png': strToU8( 'junk' ),
		} )
	);
	await newPost();
	await choose( 'Choose files…', join( work, 'Pack.textpack' ) );
	await shot( 'p1-textpack-review' );
	check(
		( await page.locator( '.ppmd-review strong' ).first().innerText() ) ===
			'Pack.textbundle/text.md',
		'TextPack: text.md found inside the bundle'
	);
	check(
		( await statusOf( 'assets/mascot.png' ) ) === 'Will be uploaded',
		'TextPack: png matched'
	);
	check(
		( await statusOf( 'assets/vec.svg' ) ) === 'Will be uploaded',
		'TextPack: svg matched'
	);
	check(
		( await rows() ).length === 2,
		'TextPack: macOS junk files ignored'
	);
	let r = await finish();
	check(
		( await page.evaluate(
			async ( id ) =>
				(
					await wp.apiFetch( {
						path: `/wp/v2/media?parent=${ id }&per_page=50`,
					} )
				).filter( ( m ) => ! /-\d+x\d+\./.test( m.source_url ) ).length,
			r.post.id
		) ) === 2,
		'TextPack: one PNG file and one SVG file, no resized copies'
	);
	check(
		r.post.source === md1,
		'TextPack: Markdown stored exactly as in the bundle'
	);
	check(
		r.post.file === 'text.md',
		'TextPack: file name is text.md',
		r.post.file
	);
	check(
		new RegExp( `/uploads/${ r.post.slug }/mascot[^"]*\\.png` ).test(
			r.post.content
		) &&
			new RegExp( `/uploads/${ r.post.slug }/vec[^"]*\\.svg` ).test(
				r.post.content
			),
		'TextPack: images in the folder named after the saved slug',
		r.post.slug
	);

	// ---- 2. ZIP: two Markdown files, ../ and ./ image paths ---------------------------------
	const guide =
		'# Guide\n\n![A](../img/a.png)\n\n![B](./b.png)\n\n![Gone](../img/missing.png)\n';
	writeFileSync(
		join( work, 'site.zip' ),
		zipSync( {
			'docs/guide.md': strToU8( guide ),
			'docs/other.md': strToU8( '# Other\n\nNo images here.\n' ),
			'docs/b.png': png( 'zip' ),
			'img/a.png': png( 'zip' ),
		} )
	);
	await newPost();
	await choose( 'Choose files…', join( work, 'site.zip' ) );
	await shot( 'p2-zip-review' );
	const options = await page
		.locator( '.ppmd-review select option' )
		.allInnerTexts();
	check(
		options.join( ',' ) === 'docs/guide.md,docs/other.md',
		'ZIP: both Markdown files offered, guide first',
		options.join( ',' )
	);
	check(
		( await statusOf( '../img/a.png' ) ) === 'Will be uploaded',
		'ZIP: ../ path resolved against the Markdown file'
	);
	check(
		( await statusOf( './b.png' ) ) === 'Will be uploaded',
		'ZIP: ./ path resolved'
	);
	check(
		( await statusOf( '../img/missing.png' ) ) === 'File not found',
		'ZIP: missing image reported'
	);
	await page
		.locator( '.ppmd-review select' )
		.selectOption( { label: 'docs/other.md' } );
	await page.getByText( 'The Markdown has no images.' ).waitFor();
	check( true, 'ZIP: switching to the other Markdown file re-analyses it' );
	await page
		.locator( '.ppmd-review select' )
		.selectOption( { label: 'docs/guide.md' } );
	await page.locator( '.ppmd-table' ).waitFor();
	r = await finish();
	check(
		r.post.source === guide && r.post.file === 'guide.md',
		'ZIP: guide.md stored as written'
	);
	check(
		(
			r.post.content.match(
				new RegExp( `/uploads/${ r.post.slug }/[^"]*\\.png`, 'g' )
			) || []
		).length >= 2,
		'ZIP: both found images rewritten (folder from the # Guide title)',
		r.post.slug
	);
	check(
		r.post.content.includes( 'src="../img/missing.png"' ),
		'ZIP: missing image left as written'
	);
	check(
		/1 uploaded, 1 already/.test( r.report ),
		'ZIP: identical image bytes under two paths reuse one upload',
		r.report
	);
	check(
		r.report.includes( '../img/missing.png' ),
		'ZIP: report lists the missing image'
	);

	// ---- 3. Folder -------------------------------------------------------------------------
	const proj = join( work, 'proj' );
	mkdirSync( join( proj, 'pics' ), { recursive: true } );
	const folderMd =
		'# Folder Test\n\n![Same case](pics/x.png)\n\n![Other case](PICS/Y.PNG)\n\n![Outside](../shared/z.png)\n\n![Encoded](pics/my%20pic.svg)\n';
	writeFileSync( join( proj, 'readme.md' ), folderMd );
	writeFileSync( join( proj, 'pics', 'x.png' ), png( 'folder-x' ) );
	writeFileSync( join( proj, 'pics', 'y.png' ), png( 'folder-y' ) );
	writeFileSync( join( proj, 'pics', 'my pic.svg' ), svg( 'folder' ) );
	writeFileSync( join( proj, 'notes.txt.bak' ), 'ignored' );
	await newPost();
	await choose( 'Choose folder…', proj );
	await shot( 'p3-folder-review' );
	check(
		( await page.locator( '.ppmd-review strong' ).first().innerText() ) ===
			'proj/readme.md',
		'Folder: Markdown path includes the folder name'
	);
	check(
		( await statusOf( 'pics/x.png' ) ) === 'Will be uploaded',
		'Folder: relative image matched'
	);
	check(
		( await statusOf( 'PICS/Y.PNG' ) ) === 'Will be uploaded',
		'Folder: path matched ignoring letter case'
	);
	check(
		( await statusOf( 'pics/my%20pic.svg' ) ) === 'Will be uploaded',
		'Folder: percent-encoded path matched a file with a space'
	);
	check(
		( await statusOf( '../shared/z.png' ) ) === 'File not found',
		'Folder: path outside the chosen folder reported missing'
	);
	r = await finish();
	check( r.post.source === folderMd, 'Folder: Markdown stored as written' );
	check(
		(
			r.post.content.match(
				new RegExp( `/uploads/${ r.post.slug }/[^"]*\\.(png|svg)`, 'g' )
			) || []
		).length >= 3,
		'Folder: three images in the folder named after the saved slug',
		r.post.slug
	);

	// Re-import the same folder: everything is reused.
	await page.getByRole( 'button', { name: 'Re-import…' } ).waitFor();
	await page.waitForTimeout( 800 );
	await page.getByRole( 'button', { name: 'Re-import…' } ).click();
	await choose( 'Choose folder…', proj );
	r = await finish();
	check(
		/0 uploaded, 3 already/.test( r.report ),
		'Folder: re-import reuses all three images',
		r.report
	);

	// ---- Add image files…, more than once ----------------------------------------------------
	const addDir = join( work, 'adding' );
	mkdirSync( join( addDir, 'later' ), { recursive: true } );
	writeFileSync(
		join( addDir, 'post.md' ),
		'# Adding Images\n\n![One](pics/one.png)\n\n![Two](pics/two.svg)\n'
	);
	writeFileSync( join( addDir, 'later', 'one.png' ), png( 'add-one' ) );
	writeFileSync( join( addDir, 'later', 'stray.png' ), png( 'add-stray' ) );
	writeFileSync( join( addDir, 'later', 'two.svg' ), svg( 'add-two' ) );
	writeFileSync( join( addDir, 'later', 'other.md' ), '# Not this one\n' );
	await newPost();
	await choose( 'Choose files…', join( addDir, 'post.md' ) );
	check(
		( await statusOf( 'pics/one.png' ) ) === 'File not found' &&
			( await statusOf( 'pics/two.svg' ) ) === 'File not found',
		'Add images: both images start as not found'
	);

	const addFiles = async ( names ) => {
		const chooser = page.waitForEvent( 'filechooser' );
		await page.getByRole( 'button', { name: 'Add image files…' } ).click();
		// While the dialog is open, the input must stay in the page: a detached one can be
		// garbage collected, and then a slow multi-file selection is lost.
		check(
			await page.evaluate(
				() =>
					!! document.querySelector( 'input.ppmd-file-input' )
						?.isConnected
			),
			'Add images: the file input stays attached while the dialog is open'
		);
		await (
			await chooser
		).setFiles( names.map( ( n ) => join( addDir, 'later', n ) ) );
		await page.waitForTimeout( 100 );
		check(
			! ( await page.evaluate(
				() => !! document.querySelector( 'input.ppmd-file-input' )
			) ),
			'Add images: the file input is removed once files are chosen'
		);
		await page.waitForTimeout( 400 );
	};
	const unmatchedList = () =>
		page.locator( '.ppmd-unmatched li' ).allInnerTexts();

	// First click: one match and one that matches nothing, plus a Markdown file that must be ignored.
	await addFiles( [ 'one.png', 'stray.png', 'other.md' ] );
	check(
		( await statusOf( 'pics/one.png' ) ) === 'Will be uploaded',
		'Add images: a matching file updates the status',
		await statusOf( 'pics/one.png' )
	);
	check(
		( await fileOf( 'pics/one.png' ) ) === 'one.png',
		'Add images: the table names the file it will upload'
	);
	check(
		( await statusOf( 'pics/two.svg' ) ) === 'File not found',
		'Add images: the other image is still not found'
	);
	check(
		JSON.stringify( await unmatchedList() ) ===
			JSON.stringify( [ 'stray.png' ] ),
		'Add images: a file that matches nothing is listed',
		JSON.stringify( await unmatchedList() )
	);
	const notice1 = await page
		.locator( '.ppmd-review .components-notice' )
		.last()
		.innerText();
	check(
		/Added 2 image files; 1 of them match/.test( notice1 ) &&
			/Markdown files in the selection were not used/.test( notice1 ),
		'Add images: the message counts matches and says the Markdown file was not used',
		notice1
	);
	check(
		( await page.locator( '.ppmd-review strong' ).first().innerText() ) ===
			'post.md',
		'Add images: the Markdown being imported is unchanged'
	);
	check(
		/1 image was not found/.test(
			await page.locator( '.ppmd-review' ).innerText()
		),
		'Add images: the not-found warning counts one image now'
	);

	// Second click: the remaining image.
	await addFiles( [ 'two.svg' ] );
	check(
		( await statusOf( 'pics/two.svg' ) ) === 'Will be uploaded',
		'Add images: clicking again adds more files'
	);
	check(
		/Added 1 image file\. It matches an image in the Markdown\./.test(
			await page
				.locator( '.ppmd-review .components-notice' )
				.last()
				.innerText()
		),
		'Add images: the message for a single file reads naturally'
	);
	check(
		( await statusOf( 'pics/one.png' ) ) === 'Will be uploaded',
		'Add images: earlier files stay'
	);
	check(
		JSON.stringify( await unmatchedList() ) ===
			JSON.stringify( [ 'stray.png' ] ),
		'Add images: the unmatched list is kept'
	);
	check(
		! /was not found|were not found/.test(
			await page.locator( '.ppmd-review' ).innerText()
		),
		'Add images: no not-found warning once all match'
	);
	await shot( 'p6-add-images' );

	r = await finish();
	check(
		/2 uploaded/.test( r.report ),
		'Add images: both added images are uploaded, the stray one is not',
		r.report
	);
	check(
		( await page.evaluate(
			async ( id ) =>
				(
					await wp.apiFetch( {
						path: `/wp/v2/media?parent=${ id }&per_page=50`,
					} )
				).length,
			r.post.id
		) ) === 2,
		'Add images: two Media Library items'
	);

	// ---- GIF and WebP ------------------------------------------------------------------------
	const gifDir = join( work, 'gifwebp' );
	mkdirSync( gifDir, { recursive: true } );
	writeFileSync(
		join( gifDir, 'post.md' ),
		'# GIF and WebP\n\n![Animated](anim.gif)\n\n![Photo](pic.webp)\n'
	);
	writeFileSync(
		join( gifDir, 'anim.gif' ),
		variant(
			Buffer.from(
				'R0lGODlhBAADAPAAAP8AAAAAACH/C05FVFNDQVBFMi4wAwEAAAAh+QQAFAAAACwAAAAABAADAAACA4SPVgAh+QQAFAAAACwAAAAABAADAIAAAP8AAAACA4SPVgA7',
				'base64'
			),
			'gif'
		)
	);
	writeFileSync(
		join( gifDir, 'pic.webp' ),
		Buffer.from(
			'UklGRjwAAABXRUJQVlA4IDAAAADQAQCdASoDAAIAAgA0JaACdLoB+AADsAD+8MQL/yC5YXXI1/8gP+QH/ID/+PIAAAA=',
			'base64'
		)
	);
	await newPost();
	await choose( 'Choose folder…', gifDir );
	check(
		( await statusOf( 'anim.gif' ) ) === 'Will be uploaded',
		'GIF: picked up from the folder'
	);
	check(
		( await statusOf( 'pic.webp' ) ) === 'Will be uploaded',
		'WebP: picked up from the folder'
	);
	r = await finish();
	check(
		/2 uploaded|1 uploaded, 1 already/.test( r.report ),
		'GIF and WebP: both imported',
		r.report
	);
	await page.evaluate(
		async ( id ) =>
			wp.apiFetch( {
				path: `/wp/v2/posts/${ id }`,
				method: 'POST',
				data: { status: 'publish' },
			} ),
		r.post.id
	);
	await page.goto( `${ SITE }/?p=${ r.post.id }` );
	await page.waitForLoadState( 'load' );
	const loaded = await page.evaluate( () =>
		[ ...document.querySelectorAll( '.ppmd-markdown img' ) ].map(
			( i ) => `${ i.src.split( '.' ).pop() }:${ i.naturalWidth }`
		)
	);
	check(
		loaded.includes( 'gif:4' ) && loaded.includes( 'webp:3' ),
		'GIF and WebP: both show on the published page',
		JSON.stringify( loaded )
	);
	await page.goBack();

	// ---- Sizes and captions on the published page --------------------------------------------
	const sizesMd =
		'# Sizes\n\n![Alone](pics/s.svg)\n\n![Half](pics/s.svg){width=50%}\n\n' +
		'![r1](pics/s.svg){width=9%}\n![r2](pics/s.svg){width=19%}\n![r3](pics/s.svg){width=29%}\n![r4](pics/s.svg){width=39%}\n\n' +
		'Text with ![Inline wide](pics/p.png){width=300} inside.\n\n- ![Listed](pics/p.png){width=200}\n- ![Tiny](pics/p.png){width=64}\n\n' +
		// 200px: a table cell is as wide as its image, and images are at most 75% of it.
		'| Cell |\n|---|\n| ![In table](pics/p.png){width=200} |\n';
	const sizes = join( work, 'sizes' );
	mkdirSync( join( sizes, 'pics' ), { recursive: true } );
	writeFileSync( join( sizes, 'sizes.md' ), sizesMd );
	writeFileSync( join( sizes, 'pics', 's.svg' ), svg( 'sizes' ) );
	writeFileSync( join( sizes, 'pics', 'p.png' ), png( 'sizes' ) );
	await newPost();
	await choose( 'Choose folder…', sizes );
	r = await finish();
	await page.evaluate(
		async ( id ) =>
			wp.apiFetch( {
				path: `/wp/v2/posts/${ id }`,
				method: 'POST',
				data: { status: 'publish' },
			} ),
		r.post.id
	);
	await page.goto( `${ SITE }/?p=${ r.post.id }` );
	await page.waitForLoadState( 'load' );
	await page.waitForTimeout( 800 );
	const shown = await page.evaluate( () => {
		const root = document.querySelector( '.ppmd-markdown' );
		const W = root.getBoundingClientRect().width;
		const out = {};
		for ( const img of root.querySelectorAll( 'img[alt]' ) ) {
			const fig = img.closest( 'figure' );
			const after = (
				img.parentElement.tagName === 'A' ? img.parentElement : img
			).nextElementSibling;
			let cap = 'none';
			if ( fig && fig.querySelector( 'figcaption' ) ) {
				cap =
					fig.querySelector( 'figcaption' ).offsetHeight > 0
						? 'shown'
						: 'hidden';
			} else if ( after && after.classList.contains( 'pp-caption' ) ) {
				cap = 'shown';
			}
			out[ img.alt ] = {
				pct: Math.round(
					( 100 * img.getBoundingClientRect().width ) / W
				),
				cap,
				top: Math.round( img.getBoundingClientRect().top ),
			};
		}
		return out;
	} );
	await shot( 'p5-sizes-frontend' );
	const near = ( a, b ) => Math.abs( a - b ) <= 2;
	check(
		near( shown.Half.pct, 50 ),
		'Sizes: {width=50%} image is half the content width',
		JSON.stringify( shown.Half )
	);
	check(
		near( shown.r1.pct, 9 ) &&
			near( shown.r2.pct, 19 ) &&
			near( shown.r3.pct, 29 ) &&
			near( shown.r4.pct, 39 ),
		'Sizes: images in a row get their percentage once, not squared',
		JSON.stringify( [ shown.r1, shown.r2, shown.r3, shown.r4 ] )
	);
	check(
		new Set( [ shown.r1.top, shown.r2.top, shown.r3.top, shown.r4.top ] )
			.size === 1,
		'Sizes: the row stays on one line'
	);
	check(
		shown.Alone.cap === 'shown' && shown.Half.cap === 'shown',
		'Captions: lone images wider than 128px have a caption'
	);
	check(
		shown.r1.cap === 'hidden' && shown.r4.cap === 'shown',
		'Captions: row images show the caption only when wider than 128px',
		JSON.stringify( [ shown.r1.cap, shown.r4.cap ] )
	);
	check(
		shown[ 'Inline wide' ].cap === 'shown' &&
			shown.Listed.cap === 'shown' &&
			shown[ 'In table' ].cap === 'shown',
		'Captions: images in text, lists and tables wider than 128px have a caption',
		JSON.stringify( [
			shown[ 'Inline wide' ],
			shown.Listed,
			shown[ 'In table' ],
		] )
	);
	check( shown.Tiny.cap === 'none', 'Captions: a 64px image has none' );
	await page.goBack();

	// ---- 4. Images linked from a web address ------------------------------------------------
	// Served by the dev site from a file this run writes, so its bytes are new.
	const remoteName = `remote-${ RUN }.png`;
	const remoteDir = join( FIX, '..', '..', 'e2e', 'tmp' );
	mkdirSync( remoteDir, { recursive: true } );
	writeFileSync( join( remoteDir, remoteName ), png( 'remote' ) );
	const remoteUrl = `${ SITE }/wp-content/plugins/purpleplatypus-markdown-importer/e2e/tmp/${ remoteName }`;
	const remoteMd = `# Remote Test\n\n![From the web](${ remoteUrl })\n`;
	writeFileSync( join( work, 'remote.md' ), remoteMd );
	await newPost();
	await choose( 'Choose files…', join( work, 'remote.md' ) );
	check(
		( await statusOf( remoteUrl ) ) === 'Will be downloaded',
		'Remote: download planned by default'
	);
	await page
		.getByLabel( 'Download images linked from other websites' )
		.uncheck();
	check(
		( await statusOf( remoteUrl ) ) === 'Left as it is',
		'Remote: untick leaves the link alone'
	);
	await page
		.getByLabel( 'Download images linked from other websites' )
		.check();
	r = await finish();
	check(
		/1 uploaded/.test( r.report ),
		'Remote: image downloaded',
		r.report
	);
	check(
		new RegExp( `/uploads/${ r.post.slug }/remote-[^"]*\\.png` ).test(
			r.post.content
		),
		'Remote: HTML points at the Media Library copy',
		r.post.content.slice( 0, 300 )
	);
	check(
		r.post.source.includes( remoteUrl ),
		'Remote: Markdown keeps the original address'
	);

	// Unsafe addresses are refused and reported, and the rest of the import still completes.
	const badMd =
		'# Bad Remote\n\n![nope](http://127.0.0.1:9/x.png)\n\nText survives.\n';
	writeFileSync( join( work, 'bad.md' ), badMd );
	await newPost();
	await choose( 'Choose files…', join( work, 'bad.md' ) );
	r = await finish();
	check(
		/could not be imported/.test( r.report ) &&
			r.report.includes( '127.0.0.1' ),
		'Remote: private address refused and reported',
		r.report
	);
	check(
		r.post.content.includes( 'Text survives.' ) && r.post.source === badMd,
		'Remote: import still completed'
	);

	check(
		consoleErrors.length === 0,
		'no editor console errors',
		consoleErrors.slice( 0, 3 ).join( ' | ' )
	);
} catch ( e ) {
	failures++;
	console.log( 'ERROR', e.message );
	await shot( 'p-error' ).catch( () => {} );
} finally {
	await browser.close();
}
console.log(
	failures ? `\n${ failures } check(s) failed` : '\nall checks passed'
);
process.exit( failures ? 1 : 0 );
