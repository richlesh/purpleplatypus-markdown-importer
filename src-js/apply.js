import { dispatch, select } from '@wordpress/data';
import { store as editorStore } from '@wordpress/editor';
import { createBlock } from '@wordpress/blocks';
import { store as blockEditorStore } from '@wordpress/block-editor';
import { asObject, renderMarkdown } from './api';
import { resolveTerms } from './terms';

export const META = {
	source: '_ppmd_source',
	file: '_ppmd_file',
	imported: '_ppmd_imported',
	dropTitle: '_ppmd_drop_title',
	path: '_ppmd_path',
	links: '_ppmd_links',
};

export function currentMeta() {
	return select( editorStore ).getEditedPostAttribute( 'meta' ) || {};
}

/** The Markdown currently in the editor (edited, not necessarily saved). */
export function currentSource() {
	return currentMeta()[ META.source ] || '';
}

/**
 * What rendering needs besides the Markdown: the post title, whether a first heading that repeats
 * it is left out, and where the Markdown file is and which posts the user chose for links.
 */
export function titleOptions() {
	const meta = currentMeta();
	return {
		title: select( editorStore ).getEditedPostAttribute( 'title' ) || '',
		dropTitle: meta[ META.dropTitle ] !== false,
		path: meta[ META.path ],
		links: asObject( meta[ META.links ] ),
	};
}

/** Show the current Markdown's generated HTML in the block, after a setting or the title changed. */
export async function refreshBlock( postId ) {
	const res = await renderMarkdown(
		currentSource(),
		postId,
		undefined,
		titleOptions()
	);
	const block = select( blockEditorStore )
		.getBlocks()
		.find( ( b ) => b.name === 'ppmd/markdown' );
	if ( block && block.attributes.html !== res.html ) {
		dispatch( blockEditorStore ).updateBlockAttributes( block.clientId, {
			html: res.html,
		} );
	}
	return res;
}

/**
 * Put Markdown and its generated HTML into the editor. Nothing is saved: the author reviews the
 * post and saves it, and the server renders the HTML again from the Markdown at that point.
 *
 * @param {Object}  o
 * @param {string}  o.markdown Markdown source, exactly as read.
 * @param {string}  o.html     Rendered HTML to show in the block.
 * @param {string=} o.file     File name, when imported from a file.
 * @param {Object=} o.fields   Post fields to set: title, slug, excerpt, date, tags (names), categories (names), featured_media (attachment ID), author_id (user ID).
 * @param {boolean=} o.dropTitle Whether a first heading that repeats the title is left out of the page.
 * @param {string=}  o.path      Path of the Markdown file within the import, to resolve links to other files.
 * @param {Object=}  o.links     The user's choices for links, link key => post ID.
 * @return {Promise<string[]>} Notes about fields that could not be applied.
 */
export async function applyMarkdown( {
	markdown,
	html,
	file,
	fields = {},
	dropTitle,
	path,
	links,
} ) {
	const notes = [];
	const edits = {};

	const meta = { ...currentMeta(), [ META.source ]: markdown };
	if ( file !== undefined ) {
		meta[ META.file ] = file;
		meta[ META.imported ] = Math.floor( Date.now() / 1000 );
	}
	if ( dropTitle !== undefined ) {
		meta[ META.dropTitle ] = dropTitle;
	}
	if ( path !== undefined ) {
		meta[ META.path ] = path;
	}
	if ( links !== undefined ) {
		meta[ META.links ] = links;
	}
	edits.meta = meta;

	for ( const key of [ 'title', 'slug', 'excerpt', 'date' ] ) {
		if ( fields[ key ] ) {
			edits[ key ] = fields[ key ];
		}
	}
	if ( fields.author_id ) {
		edits.author = fields.author_id;
	}
	if ( fields.featured_media ) {
		edits.featured_media = fields.featured_media;
	}
	if ( fields.tags && fields.tags.length ) {
		const r = await resolveTerms( 'tags', fields.tags, true );
		edits.tags = r.ids;
		notes.push( ...r.notes );
	}
	if ( fields.categories && fields.categories.length ) {
		const r = await resolveTerms( 'categories', fields.categories, false );
		if ( r.ids.length ) {
			edits.categories = r.ids;
		}
		notes.push( ...r.notes );
	}

	dispatch( editorStore ).editPost( edits );
	await showHtml( html );
	return notes;
}

/**
 * Show generated HTML in the post's Markdown block. When the post consists of that block, it is
 * updated in place, the editor's normal path for an edit. Otherwise the post's blocks are replaced
 * by a Markdown block, and this waits until the editor shows it: a save started before that would
 * be followed by the late update and leave the post marked as unsaved.
 *
 * @param {string} html Generated HTML.
 */
async function showHtml( html ) {
	const blocks = select( blockEditorStore ).getBlocks();
	if ( blocks.length === 1 && blocks[ 0 ].name === 'ppmd/markdown' ) {
		if ( blocks[ 0 ].attributes.html !== html ) {
			dispatch( blockEditorStore ).updateBlockAttributes(
				blocks[ 0 ].clientId,
				{ html }
			);
		}
		return;
	}
	dispatch( editorStore ).resetEditorBlocks( [
		createBlock( 'ppmd/markdown', { html } ),
	] );
	const shown = () => {
		const now = select( blockEditorStore ).getBlocks();
		return (
			now.length === 1 &&
			now[ 0 ].name === 'ppmd/markdown' &&
			now[ 0 ].attributes.html === html
		);
	};
	for ( let i = 0; i < 100 && ! shown(); i++ ) {
		await new Promise( ( resolve ) => setTimeout( resolve, 20 ) );
	}
}

/** Offer the stored Markdown as a file download. */
export function downloadSource( fileName ) {
	const blob = new window.Blob( [ currentSource() ], {
		type: 'text/markdown;charset=utf-8',
	} );
	const url = URL.createObjectURL( blob );
	const a = document.createElement( 'a' );
	a.href = url;
	a.download = fileName || 'post.md';
	document.body.appendChild( a );
	a.click();
	a.remove();
	setTimeout( () => URL.revokeObjectURL( url ), 1000 );
}
