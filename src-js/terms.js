import apiFetch from '@wordpress/api-fetch';
import { __, sprintf } from '@wordpress/i18n';

const same = ( a, b ) => a.trim().toLowerCase() === b.trim().toLowerCase();

/**
 * Turn names from front matter into term IDs.
 *
 * @param {string}   restBase 'tags' or 'categories'.
 * @param {string[]} names    Term names.
 * @param {boolean}  create   Create missing terms (tags only).
 * @return {Promise<{ids:number[], notes:string[]}>} IDs and messages about terms that could not be used.
 */
export async function resolveTerms( restBase, names, create ) {
	const ids = [];
	const notes = [];
	for ( const name of names ) {
		try {
			const found = await apiFetch( {
				path: `/wp/v2/${ restBase }?per_page=100&search=${ encodeURIComponent(
					name
				) }&_fields=id,name,slug`,
			} );
			const hit = found.find(
				( t ) => same( t.name, name ) || same( t.slug, name )
			);
			if ( hit ) {
				ids.push( hit.id );
				continue;
			}
			if ( create ) {
				const made = await apiFetch( {
					path: `/wp/v2/${ restBase }`,
					method: 'POST',
					data: { name },
				} );
				ids.push( made.id );
				continue;
			}
			/* translators: %s: category name */
			const message = __(
				'Category "%s" does not exist and was not added.',
				'purpleplatypus-markdown-importer'
			);
			notes.push( sprintf( message, name ) );
		} catch ( e ) {
			/* translators: %s: term name */
			const message = __(
				'"%s" could not be added.',
				'purpleplatypus-markdown-importer'
			);
			notes.push( sprintf( message, name ) );
		}
	}
	return { ids, notes };
}
