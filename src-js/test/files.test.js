/** @jest-environment node */ // eslint-disable-line jsdoc/check-tag-names
// Node's File has arrayBuffer(), which jsdom's lacks.
/* eslint-env jest */
import { collect, filesFromEntries, projectRoot, readDrop } from '../files';

/** A fake FileSystemFileEntry. */
const fileEntry = ( fullPath, text = 'x' ) => ( {
	isFile: true,
	isDirectory: false,
	fullPath,
	file: ( resolve ) =>
		resolve( new File( [ text ], fullPath.split( '/' ).pop() ) ),
} );

/** A fake FileSystemDirectoryEntry whose reader returns its children in batches of two. */
const dirEntry = ( fullPath, children ) => ( {
	isFile: false,
	isDirectory: true,
	fullPath,
	createReader: () => {
		let i = 0;
		return {
			readEntries: ( resolve ) => {
				resolve( children.slice( i, i + 2 ) );
				i += 2;
			},
		};
	},
} );

describe( 'dropped folders', () => {
	const project = dirEntry( '/project1', [
		fileEntry( '/project1/index.md', '# Index' ),
		fileEntry( '/project1/.DS_Store' ),
		dirEntry( '/project1/docs', [
			fileEntry( '/project1/docs/a.md', '# A' ),
			fileEntry( '/project1/docs/b.md', '# B' ),
			dirEntry( '/project1/docs/img', [
				fileEntry( '/project1/docs/img/p.png' ),
			] ),
		] ),
	] );

	it( 'reads every file in nested folders, also past the first batch', async () => {
		const files = await filesFromEntries( {
			entries: [ project ],
			files: [],
		} );
		expect( files.map( ( f ) => f.ppmdRelativePath ).sort() ).toEqual( [
			'project1/.DS_Store',
			'project1/docs/a.md',
			'project1/docs/b.md',
			'project1/docs/img/p.png',
			'project1/index.md',
		] );
	} );

	it( 'gives the same paths and project folder as choosing the folder', async () => {
		const files = await filesFromEntries( {
			entries: [ project ],
			files: [],
		} );
		const got = await collect( files );
		expect( got.markdowns.map( ( m ) => m.path ).sort() ).toEqual( [
			'project1/docs/a.md',
			'project1/docs/b.md',
			'project1/index.md',
		] );
		expect( [ ...got.images.keys() ] ).toEqual( [
			'project1/docs/img/p.png',
		] );
		expect( projectRoot( got, files ) ).toEqual( {
			prefix: 'project1',
			strip: 'project1',
		} );
	} );

	it( 'uses the plain files when the browser gives no entries', async () => {
		const file = new File( [ '# A' ], 'a.md' );
		const drop = readDrop( { items: [], files: [ file ] } );
		expect( await filesFromEntries( drop ) ).toEqual( [ file ] );
	} );

	it( 'reads entries from file items only', () => {
		const entry = fileEntry( '/a.md' );
		const drop = readDrop( {
			items: [
				{ kind: 'string', webkitGetAsEntry: () => entry },
				{ kind: 'file', webkitGetAsEntry: () => entry },
			],
			files: [],
		} );
		expect( drop.entries ).toEqual( [ entry ] );
	} );
} );
