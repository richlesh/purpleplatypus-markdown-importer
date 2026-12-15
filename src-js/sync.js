import { __, sprintf } from '@wordpress/i18n';
import { fetchRemoteImage, uploadImage } from './api';
import { isRemote, matchImage, normalizeRef } from './paths';

/**
 * What will happen to each image the Markdown refers to.
 *
 * @param {Object[]}            refs   Entries from the render response: {ref,key,remote,resolved,url}.
 * @param {string}              mdPath Path of the Markdown file, to resolve relative image paths.
 * @param {Map<string,File>}    images Files the user supplied.
 * @param {boolean}             remote Whether remote images will be downloaded.
 * @param {Set<File>=}          preferred Files added with Add image files (see matchImage()).
 * @return {Object[]} The same entries with `file` and `plan`: upload | download | library | link | missing.
 */
export function planImages( refs, mdPath, images, remote, preferred ) {
	return refs.map( ( r ) => {
		const file = isRemote( r.ref )
			? null
			: matchImage( r.ref, mdPath, images, preferred );
		let plan;
		if ( file ) {
			plan = 'upload';
		} else if ( r.resolved ) {
			plan = 'library';
		} else if ( isRemote( r.ref ) ) {
			plan = remote ? 'download' : 'link';
		} else if ( /^(data:|mailto:|#)/i.test( r.ref ) ) {
			plan = 'link';
		} else {
			plan = 'missing';
		}
		return { ...r, file, plan };
	} );
}

export function planLabel( plan ) {
	switch ( plan ) {
		case 'upload':
			return __( 'Will be uploaded', 'purpleplatypus-markdown-importer' );
		case 'download':
			return __(
				'Will be downloaded',
				'purpleplatypus-markdown-importer'
			);
		case 'library':
			return __(
				'Already in the Media Library',
				'purpleplatypus-markdown-importer'
			);
		case 'link':
			return __( 'Left as it is', 'purpleplatypus-markdown-importer' );
		default:
			return __( 'File not found', 'purpleplatypus-markdown-importer' );
	}
}

/**
 * Upload or download the images in a plan, one at a time.
 *
 * @param {Object}   o
 * @param {number}   o.postId     Post ID.
 * @param {Object[]} o.plan       Output of planImages().
 * @param {string}   o.slug       Folder name, or '' to use the post's slug.
 * @param {Function} o.onProgress Called with a message before each image.
 * @return {Promise<{uploaded:number,reused:number,failed:{ref:string,message:string}[],missing:string[]}>} Outcome.
 */
export async function syncImages( { postId, plan, slug, onProgress } ) {
	const out = { uploaded: 0, reused: 0, failed: [], missing: [] };
	const jobs = plan.filter(
		( p ) => p.plan === 'upload' || p.plan === 'download'
	);
	out.missing = plan
		.filter( ( p ) => p.plan === 'missing' )
		.map( ( p ) => p.ref );

	let n = 0;
	for ( const job of jobs ) {
		n++;
		onProgress?.(
			sprintf(
				/* translators: 1: number, 2: total, 3: image path */ __(
					'Image %1$d of %2$d: %3$s',
					'purpleplatypus-markdown-importer'
				),
				n,
				jobs.length,
				job.ref
			)
		);
		try {
			const res =
				job.plan === 'upload'
					? await uploadImage( {
							postId,
							path: normalizeRef( job.ref ),
							file: job.file,
							slug,
					  } )
					: await fetchRemoteImage( { postId, url: job.ref, slug } );
			if ( res.status === 'reused' ) {
				out.reused++;
			} else {
				out.uploaded++;
			}
		} catch ( e ) {
			out.failed.push( {
				ref: job.ref,
				message: e.message || String( e ),
			} );
		}
	}
	return out;
}
