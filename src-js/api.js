import apiFetch from '@wordpress/api-fetch';
import { cfg } from './config';

const base = ( path ) => `/${ cfg.restNs }${ path }`;

/**
 * Render Markdown on the server, as saving would.
 *
 * @param {string}       markdown Markdown source.
 * @param {number}       postId   Post ID.
 * @param {AbortSignal=} signal   To cancel the request.
 * @param {Object=}      options
 * @param {string=}      options.title     The post title.
 * @param {boolean=}     options.dropTitle Leave out a first heading that repeats the title.
 */
export function renderMarkdown(
	markdown,
	postId,
	signal,
	{ title = '', dropTitle = false } = {}
) {
	return apiFetch( {
		path: base( '/render' ),
		method: 'POST',
		data: {
			markdown,
			post_id: postId,
			title,
			drop_title: dropTitle,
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
