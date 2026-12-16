import { unzipSync } from 'fflate';
import { __, sprintf } from '@wordpress/i18n';
import {
	ARCHIVE_EXT,
	IMAGE_EXT,
	MD_EXT,
	basename,
	cleanPath,
	joinPrefix,
} from './paths';

const MAX_ARCHIVE_BYTES = 200 * 1024 * 1024;

const MIME = {
	png: 'image/png',
	jpg: 'image/jpeg',
	jpeg: 'image/jpeg',
	gif: 'image/gif',
	webp: 'image/webp',
	svg: 'image/svg+xml',
};

/** Decode UTF-8 and keep a byte order mark, so the Markdown is stored as it was in the file. */
export function decodeUtf8( buffer ) {
	return new TextDecoder( 'utf-8', { fatal: true, ignoreBOM: true } ).decode(
		buffer
	);
}

/**
 * Read what the user picked: Markdown files, images, folders, ZIP files and TextPacks.
 *
 * @param {File[]} fileList Files from an <input> or a drop.
 * @return {Promise<{markdowns: {path:string,text:string}[], images: Map<string,File>, notes: string[]}>} Result.
 */
export async function collect( fileList ) {
	const markdowns = [];
	const images = new Map();
	const notes = [];

	const addMarkdown = ( path, buffer ) => {
		try {
			markdowns.push( {
				path: cleanPath( path ),
				text: decodeUtf8( buffer ),
			} );
		} catch ( e ) {
			/* translators: %s: file name */
			const message = __(
				'%s is not valid UTF-8 text and was skipped.',
				'purpleplatypus-markdown-importer'
			);
			notes.push( sprintf( message, path ) );
		}
	};
	const addImage = ( path, file ) => {
		// Remembered on the file, so the import dialog can say which file an image comes from.
		file.ppmdPath = cleanPath( path );
		images.set( file.ppmdPath, file );
	};

	for ( const file of Array.from( fileList ) ) {
		// Dropped files carry their path in ppmdRelativePath (see filesFromEntries()).
		const path =
			file.ppmdRelativePath || file.webkitRelativePath || file.name;
		if ( /(^|\/)(__MACOSX\/|\._|\.DS_Store)/.test( path ) ) {
			continue;
		}
		if ( ARCHIVE_EXT.test( file.name ) ) {
			let total = 0;
			let entries = {};
			try {
				entries = unzipSync(
					new Uint8Array( await file.arrayBuffer() ),
					{
						filter( entry ) {
							if (
								entry.name.endsWith( '/' ) ||
								/(^|\/)(__MACOSX\/|\._)/.test( entry.name )
							) {
								return false;
							}
							if (
								! MD_EXT.test( entry.name ) &&
								! IMAGE_EXT.test( entry.name )
							) {
								return false;
							}
							total += entry.originalSize;
							if ( total > MAX_ARCHIVE_BYTES ) {
								throw new Error(
									__(
										'The archive is too large.',
										'purpleplatypus-markdown-importer'
									)
								);
							}
							return true;
						},
					}
				);
			} catch ( e ) {
				/* translators: 1: file name, 2: error message */
				const message = __(
					'%1$s could not be opened: %2$s',
					'purpleplatypus-markdown-importer'
				);
				notes.push( sprintf( message, file.name, e.message ) );
				continue;
			}
			for ( const [ name, data ] of Object.entries( entries ) ) {
				if ( MD_EXT.test( name ) ) {
					addMarkdown( name, data );
				} else {
					const ext = name.split( '.' ).pop().toLowerCase();
					addImage(
						name,
						new File( [ data ], basename( name ), {
							type: MIME[ ext ] || '',
						} )
					);
				}
			}
		} else if ( MD_EXT.test( file.name ) ) {
			addMarkdown( path, await file.arrayBuffer() );
		} else if ( IMAGE_EXT.test( file.name ) ) {
			addImage( path, file );
		}
	}

	// Prefer TextBundle's text.md, then the shallowest, then alphabetical.
	markdowns.sort( ( a, b ) => {
		const rank = ( m ) =>
			/(^|\/)text\.(md|markdown)$/i.test( m.path ) ? 0 : 1;
		return (
			rank( a ) - rank( b ) ||
			a.path.split( '/' ).length - b.path.split( '/' ).length ||
			a.path.localeCompare( b.path )
		);
	} );
	return { markdowns, images, notes };
}

/** Data URL for a file, or '' when it is too large to inline in a preview. */
export function toDataUrl( file, maxBytes = 8 * 1024 * 1024 ) {
	if ( file.size > maxBytes ) {
		return Promise.resolve( '' );
	}
	return new Promise( ( resolve ) => {
		const reader = new window.FileReader();
		reader.onload = () => resolve( String( reader.result ) );
		reader.onerror = () => resolve( '' );
		reader.readAsDataURL( file );
	} );
}

/**
 * The project folder of a selection, whose name starts the path stored for each Markdown file, so
 * that project1/index.md and project2/index.md stay apart. Must stay in step with
 * PPMD\\FolderImporter::scan().
 *
 * - A chosen folder, or an archive whose files are all inside one folder: that folder's name.
 * - An archive with files at its top level: the archive's name without .zip or .textpack.
 * - Loose files: no prefix.
 *
 * @param {Object} got   Result of collect().
 * @param {File[]} files What the user chose.
 * @return {{prefix:string, strip:string}} The prefix, and the folder to take off the collected
 *         paths to get paths within the project ('' when they have none).
 */
export function projectRoot( got, files ) {
	const all = [
		...got.markdowns.map( ( m ) => m.path ),
		...got.images.keys(),
	];
	const first =
		all.length && all[ 0 ].includes( '/' )
			? all[ 0 ].split( '/' )[ 0 ]
			: '';
	if ( first && all.every( ( p ) => p.startsWith( `${ first }/` ) ) ) {
		return { prefix: first, strip: first };
	}
	const list = Array.from( files );
	if ( list.length === 1 && ARCHIVE_EXT.test( list[ 0 ].name ) ) {
		return {
			prefix: list[ 0 ].name.replace( ARCHIVE_EXT, '' ),
			strip: '',
		};
	}
	return { prefix: '', strip: '' };
}

/** A collected path without the project folder. */
export function withinProject( root, path ) {
	return root.strip && path.startsWith( `${ root.strip }/` )
		? path.slice( root.strip.length + 1 )
		: path;
}

/** The path stored for a collected Markdown file: project folder name, then path within it. */
export function storedPath( root, path ) {
	return joinPrefix( root.prefix, withinProject( root, path ) );
}

/**
 * What was dropped, read while the drop event runs: the browser empties the DataTransfer as
 * soon as the handler returns, so call this first and await filesFromEntries() afterwards.
 *
 * @param {DataTransfer} dataTransfer From the drop event.
 * @return {{entries: Object[], files: File[]}} File system entries (for folders) and plain files.
 */
export function readDrop( dataTransfer ) {
	const entries = Array.from( dataTransfer?.items || [] )
		.filter( ( item ) => item.kind === 'file' )
		.map( ( item ) =>
			item.webkitGetAsEntry ? item.webkitGetAsEntry() : null
		)
		.filter( Boolean );
	return { entries, files: Array.from( dataTransfer?.files || [] ) };
}

/**
 * The files in dropped folders and files, each with its path from the dropped item down (in
 * ppmdRelativePath, which collect() reads), as a chosen folder would give them.
 *
 * @param {{entries: Object[], files: File[]}} drop Result of readDrop().
 * @return {Promise<File[]>} Files.
 */
export async function filesFromEntries( { entries, files } ) {
	if ( ! entries.length ) {
		return files;
	}
	const out = [];
	const walk = async ( entry ) => {
		if ( entry.isFile ) {
			const file = await new Promise( ( resolve, reject ) =>
				entry.file( resolve, reject )
			);
			file.ppmdRelativePath = cleanPath( entry.fullPath || file.name );
			out.push( file );
		} else if ( entry.isDirectory ) {
			const reader = entry.createReader();
			// readEntries() returns the folder's contents in batches, then an empty list.
			for (;;) {
				const batch = await new Promise( ( resolve, reject ) =>
					reader.readEntries( resolve, reject )
				);
				if ( ! batch.length ) {
					break;
				}
				for ( const child of batch ) {
					await walk( child );
				}
			}
		}
	};
	for ( const entry of entries ) {
		await walk( entry );
	}
	return out;
}
