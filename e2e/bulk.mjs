/* eslint-disable no-console */
/**
 * End-to-end check of Tools > Markdown Bulk Import: a folder of linked files becomes posts,
 * links between them are filled in, and a link that matches nothing can be pointed at a post.
 *
 *   node e2e/bulk.mjs      (site must be running at PPMD_SITE, default http://localhost:8765)
 */
import { chromium } from 'playwright-core';
import { copyFileSync, mkdirSync, mkdtempSync, writeFileSync } from 'node:fs';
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
const RUN = Date.now().toString( 36 );

const work = mkdtempSync( join( tmpdir(), 'ppmd-bulk-' ) );
const root = join( work, `notes-${ RUN }` );
// The chosen folder's name starts each stored path.
const PROJECT = `notes-${ RUN }`;
const DOCS = `docs-${ RUN }`;
mkdirSync( join( root, DOCS, 'img' ), { recursive: true } );
copyFileSync(
	join( FIX, 'mascot.png' ),
	join( root, DOCS, 'img', 'mascot.png' )
);
writeFileSync(
	join( root, 'index.md' ),
	`# Index ${ RUN }\n\n[Guide](${ DOCS }/guide.md#start) and [missing](${ DOCS }/nothing.md).\n`
);
writeFileSync(
	join( root, DOCS, 'guide.md' ),
	`---\ntitle: Guide ${ RUN }\ntags: [bulk-test]\n---\n\n# Guide\n\n![m](img/mascot.png)\n\n[Home](../index.md) [Ref](reference.md)\n`
);
writeFileSync(
	join( root, DOCS, 'reference.md' ),
	`# Reference ${ RUN }\n\n[Guide](guide.md)\n`
);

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

const created = [];
try {
	await page.goto( `${ SITE }/wp-login.php` );
	await page.fill( '#user_login', 'admin' );
	await page.fill( '#user_pass', 'admin' );
	await page.click( '#wp-submit' );
	await page.waitForURL( /wp-admin/ );

	await page.goto( `${ SITE }/wp-admin/tools.php?page=ppmd-bulk-import` );
	await page.waitForSelector( '.ppmd-bulk-app' );

	// Drop files on the drop area (a synthetic drop carries plain files, no folder entries).
	await page.waitForSelector( '.ppmd-drop' );
	const transfer = await page.evaluateHandle( () => {
		const dt = new window.DataTransfer();
		dt.items.add(
			new window.File( [ '# Dropped\n' ], 'dropped.md', {
				type: 'text/markdown',
			} )
		);
		return dt;
	} );
	await page.dispatchEvent( '.ppmd-drop', 'dragover', {
		dataTransfer: transfer,
	} );
	check(
		( await page.locator( '.ppmd-drop.is-dragging' ).count() ) === 1,
		'the drop area lights up while dragging'
	);
	await page.dispatchEvent( '.ppmd-drop', 'drop', {
		dataTransfer: transfer,
	} );
	await page.waitForSelector( 'text=/Import 1 file/' );
	check(
		( await page.locator( 'label', { hasText: 'dropped.md' } ).count() ) ===
			1,
		'a dropped file is listed for import'
	);
	await page.click( 'text=Start over' );

	const chooser = page.waitForEvent( 'filechooser' );
	await page.click( 'text=Choose a folder…' );
	await ( await chooser ).setFiles( root );

	await page.waitForSelector( 'text=/Import 3 files/' );
	check( true, 'three Markdown files listed' );
	check(
		( await page.getByLabel( 'Project folder' ).inputValue() ) === PROJECT,
		'the project folder defaults to the chosen folder name'
	);
	check(
		( await page
			.locator( 'label', { hasText: `${ PROJECT }/${ DOCS }/guide.md` } )
			.count() ) === 1,
		'paths start with the project folder name'
	);
	const reviewRows = await page
		.locator( '.ppmd-table tbody tr' )
		.allInnerTexts();
	check(
		reviewRows.some(
			( r ) =>
				r.includes( `${ DOCS }/guide.md` ) &&
				r.includes( `guide-${ RUN }` )
		),
		'the slug from the front matter title is listed'
	);
	check(
		reviewRows.every( ( r ) => r.includes( 'No, a new draft is created' ) ),
		'no file matches an earlier import'
	);
	await page.click( 'text=/Import 3 files/' );
	await page.waitForSelector( 'text=/files were imported/', {
		timeout: 60000,
	} );
	await page.screenshot( {
		path: '/tmp/ppmd-bulk-done.png',
		fullPage: true,
	} );

	const rows = await page.locator( '.ppmd-table tbody tr' ).allInnerTexts();
	check( rows.length >= 3, 'report lists the files' );

	const posts = await api(
		`/wp/v2/posts?context=edit&status=draft&per_page=20&search=${ RUN }&_fields=id,title,content,meta`
	);
	for ( const p of posts ) {
		created.push( p.id );
	}
	const byTitle = Object.fromEntries(
		posts.map( ( p ) => [ p.title.raw, p ] )
	);
	const index = byTitle[ `Index ${ RUN }` ];
	const guide = byTitle[ `Guide ${ RUN }` ];
	const ref = byTitle[ `Reference ${ RUN }` ];
	check( !! ( index && guide && ref ), 'three drafts were created' );

	if ( index && guide && ref ) {
		const link = await api(
			`/wp/v2/posts/${ index.id }?context=edit&_fields=link`
		);
		const guideLink = (
			await api( `/wp/v2/posts/${ guide.id }?context=edit&_fields=link` )
		).link;
		check(
			index.content.raw.includes( `href="${ guideLink }#start"` ),
			'index links to the guide, keeping #start'
		);
		check(
			index.content.raw.includes( `href="${ DOCS }/nothing.md"` ),
			'a link that matches nothing stays as written'
		);
		check(
			guide.content.raw.includes( `href="${ link.link }"` ),
			'guide links up to the index with ../'
		);
		check(
			/<img[^>]+src="[^"]*wp-content\/uploads/.test( guide.content.raw ),
			'the guide image was uploaded and used'
		);
		check(
			guide.meta._ppmd_path === `${ PROJECT }/${ DOCS }/guide.md`,
			'path is stored with the project folder name'
		);

		// Pick a post for the link that matches nothing.
		await page.waitForSelector( 'text=Links that match no file' );
		await page.click( 'text=Choose a post…' );
		await page.fill( '.ppmd-picker input', `Reference ${ RUN }` );
		await page.click( `[role="option"]:has-text("Reference ${ RUN }")` );
		await page.waitForSelector( 'text=your choice' );
		const after = await api(
			`/wp/v2/posts/${ index.id }?context=edit&_fields=content`
		);
		const refLink = (
			await api( `/wp/v2/posts/${ ref.id }?context=edit&_fields=link` )
		).link;
		check(
			after.content.raw.includes( `href="${ refLink }"` ),
			'the chosen post replaces the unresolved link'
		);

		// Import the folder again: each file matches its post, and an unticked one is skipped.
		writeFileSync(
			join( root, DOCS, 'reference.md' ),
			`# Reference ${ RUN }\n\nChanged.\n`
		);
		writeFileSync(
			join( root, 'index.md' ),
			`# Index ${ RUN }\n\nChanged too.\n`
		);
		await page.click( 'text=Import more files' );
		const again = page.waitForEvent( 'filechooser' );
		await page.click( 'text=Choose a folder…' );
		await ( await again ).setFiles( root );
		await page.waitForSelector( 'text=/Import 3 files/' );
		await page.screenshot( {
			path: '/tmp/ppmd-bulk-review.png',
			fullPage: true,
		} );
		const matches = await page
			.locator( 'text=Replace its Markdown' )
			.count();
		check(
			matches === 3,
			'every file shows the post it matches, with a replace checkbox'
		);
		// Another project folder name: nothing matches; back to the old name: all match again.
		const field = page.getByLabel( 'Project folder' );
		await field.fill( `other-${ RUN }` );
		await field.press( 'Enter' );
		await page.waitForFunction(
			() =>
				document.querySelectorAll( '.ppmd-table tbody tr' ).length ===
					3 &&
				! document.body.innerText.includes( 'Replace its Markdown' )
		);
		check(
			( await page
				.locator( 'text=No, a new draft is created' )
				.count() ) === 3,
			'with another project folder name, no file matches'
		);
		await field.fill( PROJECT );
		await field.press( 'Enter' );
		await page.waitForFunction(
			() =>
				document.body.innerText.split( 'Replace its Markdown' )
					.length === 4
		);
		await page
			.locator( 'tr', { hasText: `${ PROJECT }/index.md` } )
			.getByLabel( /Replace its Markdown/ )
			.uncheck();
		await page.click( 'text=/Import 3 files/' );
		await page.waitForSelector( 'text=/files were imported/', {
			timeout: 60000,
		} );
		const refAfter = await api(
			`/wp/v2/posts/${ ref.id }?context=edit&_fields=content`
		);
		const indexAfter = await api(
			`/wp/v2/posts/${ index.id }?context=edit&_fields=content`
		);
		check(
			refAfter.content.raw.includes( 'Changed.' ),
			'a ticked file replaced its post'
		);
		check(
			! indexAfter.content.raw.includes( 'Changed too.' ),
			'an unticked file was skipped'
		);
		const total = await api(
			`/wp/v2/posts?context=edit&status=draft&per_page=20&search=${ RUN }&_fields=id`
		);
		check( total.length === 3, 'no duplicate posts were created' );
	}
} catch ( e ) {
	console.log( 'ERROR', e.message );
	failures++;
	await page
		.screenshot( { path: '/tmp/ppmd-bulk-error.png', fullPage: true } )
		.catch( () => {} );
} finally {
	for ( const id of created ) {
		await api( `/wp/v2/posts/${ id }?force=true`, {
			method: 'DELETE',
		} ).catch( () => {} );
	}
	await browser.close();
}
check( errors.length === 0, `no script errors ${ errors.join( '; ' ) }` );
console.log( failures ? `${ failures } FAILED` : 'ALL PASSED' );
process.exit( failures ? 1 : 0 );
