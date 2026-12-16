import apiFetch from '@wordpress/api-fetch';
import { cfg } from './config';

const base = ( path ) => `/${ cfg.restNs }${ path }`;

/** PHP sends an empty map as [], which is not an object in JSON. */
export function asObject( value ) {
	return value && ! Array.isArray( value ) ? value : {};
}

/**
 * Render Markdown on the server, as saving would.
 *
 * @param {string}       markdown Markdown source.
 * @param {number}       postId   Post ID.
 * @param {AbortSignal=} signal   To cancel the request.
 * @param {Object=}      options
 * @param {string=}      options.title     The post title.
 * @param {boolean=}     options.dropTitle Leave out a first heading that repeats the title.
 * @param {string=}      options.path      Path of the Markdown file, to resolve links to other files.
 * @param {Object=}      options.links     The user's choices for links, link key => post ID.
 */
export function renderMarkdown(
	markdown,
	postId,
	signal,
	{ title = '', dropTitle = false, path, links } = {}
) {
	return apiFetch( {
		path: base( '/render' ),
		method: 'POST',
		data: {
			markdown,
			post_id: postId,
			title,
			drop_title: dropTitle,
			// Left out when unknown: the server then uses what is stored for the post.
			path: path ?? undefined,
			links: links ? asObject( links ) : undefined,
		},
		signal,
	} );
}

export function getInfo( postId ) {
	return apiFetch( { path: base( `/posts/${ postId }` ) } );
}

export function uploadImage( { postId, path, file, slug } ) {
	const body = new window.FormData();
	body.append( 'path', path );
	body.append( 'slug', slug || '' );
	body.append( 'file', file, file.name );
	return apiFetch( {
		path: base( `/posts/${ postId }/images` ),
		method: 'POST',
		body,
	} );
}

export function fetchRemoteImage( { postId, url, slug } ) {
	return apiFetch( {
		path: base( `/posts/${ postId }/images` ),
		method: 'POST',
		data: { path: url, remote: true, slug: slug || '' },
	} );
}

/**
 * Posts and pages of the site whose title matches, drafts included, as options for a combo box.
 *
 * @param {string} term Search text.
 * @return {Promise<{value:string,label:string}[]>} Options.
 */
export async function searchPosts( term ) {
	const query = `search=${ encodeURIComponent(
		term
	) }&per_page=10&context=edit&status=publish,future,draft,pending,private&orderby=${
		term ? 'relevance' : 'modified'
	}&_fields=id,title,status,type`;
	const lists = await Promise.all(
		[ 'posts', 'pages' ].map( ( type ) =>
			apiFetch( { path: `/wp/v2/${ type }?${ query }` } ).catch(
				() => []
			)
		)
	);
	return lists.flat().map( ( p ) => ( {
		value: String( p.id ),
		label: `${ p.title?.raw || p.title?.rendered || '(no title)' } (${
			p.type
		}${ p.status === 'publish' ? '' : `, ${ p.status }` })`,
	} ) );
}

/**
 * Choose the post a link goes to, for a post that is saved, and generate its page again.
 *
 * @param {number} postId Post ID.
 * @param {string} ref    The link as written.
 * @param {number} target Post ID to link to, or 0 to clear the choice.
 */
export function chooseLink( postId, ref, target ) {
	return apiFetch( {
		path: base( `/posts/${ postId }/links` ),
		method: 'POST',
		data: { ref, target },
	} );
}

/**
 * For each file, the slug it will use and the post already made from it, if any.
 *
 * @param {{path:string,text:string}[]} files    Markdown files.
 * @param {string}                      postType post or page.
 */
export function planImport( files, postType ) {
	return apiFetch( {
		path: base( '/import/plan' ),
		method: 'POST',
		data: {
			files: files.map( ( f ) => ( { path: f.path, markdown: f.text } ) ),
			post_type: postType,
		},
	} );
}

/** Create or update a post from one Markdown file. */
export function importFile( { path, markdown, postType, existing } ) {
	return apiFetch( {
		path: base( '/import' ),
		method: 'POST',
		data: { path, markdown, post_type: postType, existing },
	} );
}

/** Generate imported posts again, with their images and links in place. */
export function finishImport( { ids = [], others = false, skip = [] } ) {
	return apiFetch( {
		path: base( '/import/finish' ),
		method: 'POST',
		data: { ids, others, skip },
	} );
}
