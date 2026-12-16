/**
 * Path helpers. normalizeRef() must stay in step with PPMD\Support\ImageRefs::normalize().
 */

export const IMAGE_EXT = /\.(png|jpe?g|gif|webp|svg)$/i;
export const MD_EXT = /\.(md|markdown|txt)$/i;
export const ARCHIVE_EXT = /\.(zip|textpack)$/i;

export function isRemote( ref ) {
	return /^https?:\/\//i.test( ref );
}

/** Key for an image path as written in the Markdown. */
export function normalizeRef( ref ) {
	let r = ( ref || '' ).trim();
	try {
		r = decodeURIComponent( r );
	} catch ( e ) {
		// Not valid percent-encoding: keep as written.
	}
	r = r.replace( /\\/g, '/' );
	if ( /^[a-z][a-z0-9+.-]*:\/\//i.test( r ) ) {
		return r;
	}
	r = r.replace( /[?#].*$/, '' );
	r = r.replace( /^(\.\/)+/, '' );
	return r.replace( /^\/+/, '' );
}

/** Path of a file the user supplied: forward slashes, no leading ./ */
export function cleanPath( path ) {
	return ( path || '' )
		.replace( /\\/g, '/' )
		.replace( /^(\.\/)+/, '' )
		.replace( /^\/+/, '' );
}

export function dirname( path ) {
	const i = path.lastIndexOf( '/' );
	return i < 0 ? '' : path.slice( 0, i );
}

export function basename( path ) {
	return path.slice( path.lastIndexOf( '/' ) + 1 );
}

/** Join dir and rel, resolving "." and ".." segments. Returns '' when rel escapes dir's root. */
export function resolvePath( dir, rel ) {
	const out = dir ? dir.split( '/' ) : [];
	for ( const part of rel.split( '/' ) ) {
		if ( part === '' || part === '.' ) {
			continue;
		}
		if ( part === '..' ) {
			if ( ! out.length ) {
				return '';
			}
			out.pop();
		} else {
			out.push( part );
		}
	}
	return out.join( '/' );
}

/**
 * The file the user supplied for an image path in the Markdown, or null.
 *
 * @param {string}           ref       Image path as written in the Markdown.
 * @param {string}           mdPath    Path of the Markdown file.
 * @param {Map<string,File>} images    Supplied files by path.
 * @param {Set<File>=}       preferred Files the user added on purpose afterwards: when several
 *                                     supplied files have the same name, one of these wins.
 */
export function matchImage( ref, mdPath, images, preferred ) {
	if ( ! ref || isRemote( ref ) ) {
		return null;
	}
	const key = normalizeRef( ref );
	const dir = dirname( mdPath || '' );
	for ( const candidate of [ resolvePath( dir, key ), key ] ) {
		if ( candidate && images.has( candidate ) ) {
			return images.get( candidate );
		}
	}
	// Different letter case in the path.
	const lowerKey = key.toLowerCase();
	const lowerResolved = resolvePath( dir, key ).toLowerCase();
	for ( const [ path, file ] of images ) {
		const p = path.toLowerCase();
		if ( p === lowerKey || p === lowerResolved ) {
			return file;
		}
	}
	// Same file name, and only one such file was supplied.
	const base = basename( key ).toLowerCase();
	const hits = [ ...images ].filter(
		( [ path ] ) => basename( path ).toLowerCase() === base
	);
	if ( hits.length === 1 ) {
		return hits[ 0 ][ 1 ];
	}
	const chosen = preferred
		? hits.filter( ( [ , file ] ) => preferred.has( file ) )
		: [];
	return chosen.length ? chosen[ chosen.length - 1 ][ 1 ] : null;
}

/** A path prefix as typed: forward slashes, no empty, "." or ".." parts. */
export function cleanPrefix( prefix ) {
	return ( prefix || '' )
		.replace( /\\/g, '/' )
		.split( '/' )
		.map( ( part ) => part.trim() )
		.filter( ( part ) => part && part !== '.' && part !== '..' )
		.join( '/' );
}

/** prefix/rel, or rel without a prefix. */
export function joinPrefix( prefix, rel ) {
	const clean = cleanPrefix( prefix );
	return clean ? `${ clean }/${ rel }` : rel;
}
