import { __, _n, sprintf } from '@wordpress/i18n';
import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useMemo, useState } from '@wordpress/element';
import { store as editorStore } from '@wordpress/editor';
import {
	Button,
	CheckboxControl,
	Modal,
	Notice,
	SelectControl,
	Spinner,
	TextControl,
} from '@wordpress/components';
import { applyMarkdown } from './apply';
import { asObject, getInfo, renderMarkdown } from './api';
import { collect, projectRoot, storedPath, toDataUrl } from './files';
import { ImageTable, pickFiles } from './components';
import LinkTable from './LinkTable';
import PreviewFrame from './PreviewFrame';
import { basename, cleanPrefix, normalizeRef } from './paths';
import { planImages, syncImages } from './sync';
import { uiStore } from './store';

const FIELD_LABELS = {
	title: __( 'Title', 'purpleplatypus-markdown-importer' ),
	slug: __( 'Slug', 'purpleplatypus-markdown-importer' ),
	excerpt: __( 'Excerpt', 'purpleplatypus-markdown-importer' ),
	date: __( 'Date', 'purpleplatypus-markdown-importer' ),
	tags: __( 'Tags', 'purpleplatypus-markdown-importer' ),
	categories: __( 'Categories', 'purpleplatypus-markdown-importer' ),
	author: __( 'Author', 'purpleplatypus-markdown-importer' ),
	featured_image: __( 'Featured image', 'purpleplatypus-markdown-importer' ),
};

const show = ( v ) => ( Array.isArray( v ) ? v.join( ', ' ) : String( v ) );

/** Same HTML with the images that are not uploaded yet replaced by data URLs, for the preview. */
async function inlineLocalImages( html, plan ) {
	const files = new Map();
	for ( const p of plan ) {
		if ( p.plan === 'upload' && p.file ) {
			files.set( normalizeRef( p.ref ), p.file );
		}
	}
	if ( ! files.size ) {
		return html;
	}
	const doc = new window.DOMParser().parseFromString(
		`<body>${ html }</body>`,
		'text/html'
	);
	for ( const img of doc.body.querySelectorAll( 'img[src]' ) ) {
		const file = files.get( normalizeRef( img.getAttribute( 'src' ) ) );
		if ( file ) {
			const url = await toDataUrl( file );
			if ( url ) {
				img.setAttribute( 'src', url );
				img.removeAttribute( 'srcset' );
			}
		}
	}
	return doc.body.innerHTML;
}

export default function ImportModal() {
	const { close, bump } = useDispatch( uiStore );
	const current = useSelect( ( select ) => {
		const ed = select( editorStore );
		const meta = ed.getEditedPostAttribute( 'meta' ) || {};
		return {
			postId: ed.getCurrentPostId(),
			title: ed.getEditedPostAttribute( 'title' ) || '',
			slug: ed.getEditedPostAttribute( 'slug' ) || '',
			excerpt: ed.getEditedPostAttribute( 'excerpt' ) || '',
			tags: ed.getEditedPostAttribute( 'tags' ) || [],
			categories: ed.getEditedPostAttribute( 'categories' ) || [],
			featuredMedia: ed.getEditedPostAttribute( 'featured_media' ) || 0,
			managed: !! meta._ppmd_source,
			links: asObject( meta._ppmd_links ),
			dropTitle: meta._ppmd_drop_title !== false,
			hasOtherContent:
				! meta._ppmd_source && ed.getEditedPostContent().trim() !== '',
			type: ed.getCurrentPostType(),
		};
	}, [] );

	const [ stage, setStage ] = useState( 'pick' ); // pick | review | working | done
	const [ pack, setPack ] = useState( null );
	const [ mdIndex, setMdIndex ] = useState( 0 );
	const [ analysis, setAnalysis ] = useState( null );
	const [ images, setImages ] = useState( new Map() );
	// Files added with "Add image files…", as { path, file }, in the order they were added.
	const [ added, setAdded ] = useState( [] );
	const [ addNotice, setAddNotice ] = useState( null );
	const [ fetchRemote, setFetchRemote ] = useState( true );
	const [ dropTitle, setDropTitle ] = useState( current.dropTitle );
	const [ use, setUse ] = useState( {} );
	// The user's choice of post for links that match no file: link key => post ID.
	const [ choices, setChoices ] = useState( current.links );
	// The project folder of the selection (see projectRoot()), and the path stored for the file.
	const [ root, setRoot ] = useState( { prefix: '', strip: '' } );
	const [ docPath, setDocPath ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ progress, setProgress ] = useState( '' );
	const [ report, setReport ] = useState( null );
	const [ preview, setPreview ] = useState( null );

	const md = pack ? pack.markdowns[ mdIndex ] : null;
	const addedFiles = useMemo(
		() => new Set( added.map( ( a ) => a.file ) ),
		[ added ]
	);
	const plan = useMemo(
		() =>
			analysis && md
				? planImages(
						analysis.images,
						md.path,
						images,
						fetchRemote,
						addedFiles
				  )
				: [],
		[ analysis, md, images, fetchRemote, addedFiles ]
	);
	// Added files that no image in the Markdown uses.
	const unmatched = useMemo( () => {
		const used = new Set( plan.map( ( p ) => p.file ).filter( Boolean ) );
		return added.filter( ( a ) => ! used.has( a.file ) );
	}, [ added, plan ] );

	const isEmpty = ( field ) => {
		switch ( field ) {
			case 'title':
				return ! current.title.trim();
			case 'slug':
				return ! current.slug;
			case 'excerpt':
				return ! current.excerpt.trim();
			case 'tags':
				return ! current.tags.length;
			case 'categories':
				return current.categories.length <= 1;
			case 'featured_image':
				return ! current.featuredMedia;
			case 'author':
				return true;
			default:
				return false;
		}
	};

	const analyse = async ( chosen, index, projectFolder = root ) => {
		setBusy( true );
		setError( '' );
		try {
			const text = chosen.markdowns[ index ].text;
			const path = storedPath(
				projectFolder,
				chosen.markdowns[ index ].path
			);
			setDocPath( path );
			const res = await renderMarkdown( text, current.postId, undefined, {
				title: current.title,
				dropTitle,
				path,
				links: choices,
			} );
			setAnalysis( res );
			const fields = Object.keys( res.suggested || {} ).filter(
				( f ) =>
					current.type === 'post' ||
					! [ 'tags', 'categories' ].includes( f )
			);
			setUse(
				Object.fromEntries( fields.map( ( f ) => [ f, isEmpty( f ) ] ) )
			);
			setStage( 'review' );
		} catch ( e ) {
			setError( e.message || String( e ) );
			setStage( 'pick' );
		} finally {
			setBusy( false );
		}
	};

	const onFiles = async ( files ) => {
		setBusy( true );
		setError( '' );
		const got = await collect( files );
		if ( ! got.markdowns.length ) {
			setError(
				[
					__(
						'No Markdown file was found in the selection.',
						'purpleplatypus-markdown-importer'
					),
					...got.notes,
				].join( ' ' )
			);
			setBusy( false );
			return;
		}
		const folder = projectRoot( got, files );
		setPack( got );
		setRoot( folder );
		setImages( got.images );
		setAdded( [] );
		setAddNotice( null );
		setMdIndex( 0 );
		await analyse( got, 0, folder );
	};

	/**
	 * "Add image files…": add images to the import, as often as needed. Only images are taken,
	 * also from ZIP files and TextPacks; a Markdown file in the selection does not replace the
	 * one being imported.
	 *
	 * @param {File[]} files Chosen files.
	 */
	const onAddImages = async ( files ) => {
		setBusy( true );
		try {
			await addImages( files );
		} catch ( e ) {
			setAddNotice( {
				status: 'error',
				text: sprintf(
					/* translators: %s: error message */
					__(
						'The files could not be added: %s',
						'purpleplatypus-markdown-importer'
					),
					e.message || String( e )
				),
				notes: [],
			} );
		} finally {
			setBusy( false );
		}
	};

	const addImages = async ( files ) => {
		const got = await collect( files );
		const merged = new Map( images );
		const fresh = [];
		got.images.forEach( ( file, path ) => {
			merged.set( path, file );
			fresh.push( { path, file } );
		} );
		const nextAdded = [
			...added.filter( ( a ) => ! got.images.has( a.path ) ),
			...fresh,
		];
		const nextPlan = planImages(
			analysis.images,
			md.path,
			merged,
			fetchRemote,
			new Set( nextAdded.map( ( a ) => a.file ) )
		);
		const used = new Set( nextPlan.map( ( p ) => p.file ) );
		const matched = fresh.filter( ( a ) => used.has( a.file ) ).length;
		setImages( merged );
		setAdded( nextAdded );
		const notes = [ ...got.notes ];
		if ( got.markdowns.length ) {
			notes.push(
				__(
					'Markdown files in the selection were not used. To import a different Markdown file, close this dialog and import again.',
					'purpleplatypus-markdown-importer'
				)
			);
		}
		let text;
		if ( ! fresh.length ) {
			text = __(
				'No image files were found in the selection.',
				'purpleplatypus-markdown-importer'
			);
		} else if ( fresh.length === 1 ) {
			text = matched
				? __(
						'Added 1 image file. It matches an image in the Markdown.',
						'purpleplatypus-markdown-importer'
				  )
				: __(
						'Added 1 image file. It does not match any image in the Markdown.',
						'purpleplatypus-markdown-importer'
				  );
		} else {
			text = sprintf(
				/* translators: 1: number of files added (2 or more), 2: how many of them match */
				_n(
					'Added %1$d image file; %2$d of them match images in the Markdown.',
					'Added %1$d image files; %2$d of them match images in the Markdown.',
					fresh.length,
					'purpleplatypus-markdown-importer'
				),
				fresh.length,
				matched
			);
		}
		setAddNotice( {
			status:
				fresh.length && matched === fresh.length
					? 'success'
					: 'warning',
			text,
			notes,
		} );
	};

	const chooseMd = async ( i ) => {
		setMdIndex( i );
		await analyse( pack, i );
	};

	useEffect( () => {
		setPreview( null );
	}, [ analysis ] );

	/** The title the post will have after the import, for deciding whether to leave out a first heading. */
	const effectiveTitle = () =>
		use.title && analysis?.suggested?.title
			? analysis.suggested.title
			: current.title;

	const openPreview = async () => {
		setBusy( true );
		try {
			// The title that will be saved decides whether the first heading shows.
			const res = await renderMarkdown(
				md.text,
				current.postId,
				undefined,
				{
					title: effectiveTitle(),
					dropTitle,
					path: docPath,
					links: choices,
				}
			);
			setPreview( {
				html: await inlineLocalImages( res.html, plan ),
				features: res.features,
			} );
		} catch ( e ) {
			setError( e.message || String( e ) );
		}
		setBusy( false );
	};

	const runImport = async () => {
		setStage( 'working' );
		setError( '' );
		try {
			const fields = {};
			Object.entries( use ).forEach( ( [ k, on ] ) => {
				if ( on && analysis.suggested[ k ] !== undefined ) {
					fields[ k ] = analysis.suggested[ k ];
				}
			} );
			const slug = fields.slug || current.slug || '';
			const outcome = await syncImages( {
				postId: current.postId,
				plan,
				slug,
				onProgress: setProgress,
			} );
			const authorNotes = [];
			if ( fields.author ) {
				if ( analysis.author?.id ) {
					fields.author_id = analysis.author.id;
				} else if ( analysis.author?.note ) {
					authorNotes.push( analysis.author.note );
				}
				delete fields.author;
			}
			// The featured image is one of the uploaded images: find it in the Media Library.
			const featuredNotes = [];
			if ( fields.featured_image ) {
				const key = normalizeRef( fields.featured_image );
				const info = await getInfo( current.postId );
				const hit = ( info.images || [] ).find(
					( i ) => i.ref === key
				);
				if ( hit && hit.id ) {
					fields.featured_media = hit.id;
				} else {
					featuredNotes.push(
						sprintf(
							/* translators: %s: image path */
							__(
								'Featured image "%s" was not found and was not set.',
								'purpleplatypus-markdown-importer'
							),
							fields.featured_image
						)
					);
				}
				delete fields.featured_image;
			}

			setProgress(
				__( 'Generating the page…', 'purpleplatypus-markdown-importer' )
			);
			const final = await renderMarkdown(
				md.text,
				current.postId,
				undefined,
				{
					title: effectiveTitle(),
					dropTitle,
					path: docPath,
					links: choices,
				}
			);
			// Keep only the choices for links this Markdown has.
			const keys = new Set( final.links.map( ( l ) => l.key ) );
			const kept = Object.fromEntries(
				Object.entries( choices ).filter( ( [ k ] ) => keys.has( k ) )
			);
			const notes = await applyMarkdown( {
				markdown: md.text,
				html: final.html,
				file: basename( md.path ),
				fields,
				dropTitle,
				path: docPath,
				links: kept,
			} );
			bump();
			setReport( {
				...outcome,
				notes: [
					...pack.notes,
					...featuredNotes,
					...authorNotes,
					...notes,
				],
			} );
			setStage( 'done' );
		} catch ( e ) {
			setError( e.message || String( e ) );
			setStage( 'review' );
		}
	};

	const missing = plan.filter( ( p ) => p.plan === 'missing' ).length;
	const brokenLinks = ( analysis?.links || [] ).filter(
		( l ) => ! l.resolved
	).length;

	/** Remember the user's choice of post for a link, and look again at what the links go to. */
	const chooseLinkTarget = async ( key, postId ) => {
		const next = { ...choices };
		if ( postId ) {
			next[ key ] = postId;
		} else {
			delete next[ key ];
		}
		setChoices( next );
		await refreshLinks( next, docPath );
	};

	/** Look again at what the links go to, after a choice or the path changed. */
	const refreshLinks = async ( next, path ) => {
		setBusy( true );
		try {
			const res = await renderMarkdown(
				md.text,
				current.postId,
				undefined,
				{
					title: current.title,
					dropTitle,
					path,
					links: next,
				}
			);
			setAnalysis( ( a ) => ( { ...a, links: res.links } ) );
		} catch ( e ) {
			setError( e.message || String( e ) );
		}
		setBusy( false );
	};

	return (
		<Modal
			title={
				current.managed
					? __(
							'Re-import Markdown',
							'purpleplatypus-markdown-importer'
					  )
					: __(
							'Import Markdown',
							'purpleplatypus-markdown-importer'
					  )
			}
			onRequestClose={ close }
			className="ppmd-modal"
			size="large"
			shouldCloseOnClickOutside={ false }
		>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }

			{ stage === 'pick' && (
				<div className="ppmd-pick">
					<p>
						{ __(
							'Choose a Markdown file. To upload its images as well, choose the folder that contains them, or a ZIP file or TextPack.',
							'purpleplatypus-markdown-importer'
						) }
					</p>
					<div className="ppmd-buttons">
						<Button
							variant="primary"
							disabled={ busy }
							onClick={ () =>
								pickFiles(
									{
										accept: '.md,.markdown,.txt,.zip,.textpack,.png,.jpg,.jpeg,.gif,.webp,.svg',
									},
									onFiles
								)
							}
						>
							{ __(
								'Choose files…',
								'purpleplatypus-markdown-importer'
							) }
						</Button>
						<Button
							variant="secondary"
							disabled={ busy }
							onClick={ () =>
								pickFiles( { directory: true }, onFiles )
							}
						>
							{ __(
								'Choose folder…',
								'purpleplatypus-markdown-importer'
							) }
						</Button>
						{ busy && <Spinner /> }
					</div>
					{ current.hasOtherContent && (
						<Notice status="warning" isDismissible={ false }>
							{ __(
								'This post already has content. Importing replaces it.',
								'purpleplatypus-markdown-importer'
							) }
						</Notice>
					) }
					{ current.managed && (
						<Notice status="warning" isDismissible={ false }>
							{ __(
								'The imported Markdown for this post will be replaced. The previous version stays in the post revisions once you save.',
								'purpleplatypus-markdown-importer'
							) }
						</Notice>
					) }
				</div>
			) }

			{ stage === 'review' && analysis && md && (
				<div className="ppmd-review">
					{ pack.markdowns.length > 1 ? (
						<SelectControl
							label={ __(
								'Markdown file',
								'purpleplatypus-markdown-importer'
							) }
							value={ String( mdIndex ) }
							options={ pack.markdowns.map( ( m, i ) => ( {
								label: m.path,
								value: String( i ),
							} ) ) }
							onChange={ ( v ) => chooseMd( Number( v ) ) }
							__nextHasNoMarginBottom
						/>
					) : (
						<p>
							<strong>{ md.path }</strong>
						</p>
					) }
					{ pack.notes.map( ( n ) => (
						<Notice
							key={ n }
							status="warning"
							isDismissible={ false }
						>
							{ n }
						</Notice>
					) ) }

					<TextControl
						label={ __(
							'Path in the project',
							'purpleplatypus-markdown-importer'
						) }
						value={ docPath }
						onChange={ setDocPath }
						onBlur={ () => {
							const clean = cleanPrefix( docPath );
							setDocPath( clean );
							refreshLinks( choices, clean );
						} }
						help={ __(
							'Links from other imported files find this post by its path, starting with the project folder name, such as project1/docs/setup.md. Bulk import uses the same paths.',
							'purpleplatypus-markdown-importer'
						) }
						__next40pxDefaultSize
						__nextHasNoMarginBottom
					/>

					<CheckboxControl
						checked={ dropTitle }
						onChange={ setDropTitle }
						label={ __(
							'Leave out the first heading when it repeats the post title',
							'purpleplatypus-markdown-importer'
						) }
						help={ __(
							'Most themes show the title above the page. Only a level-1 heading at the very start that has the same text as the title is left out. The Markdown itself is not changed.',
							'purpleplatypus-markdown-importer'
						) }
						__nextHasNoMarginBottom
					/>

					{ Object.keys( use ).length > 0 && (
						<>
							<h3>
								{ __(
									'Front matter',
									'purpleplatypus-markdown-importer'
								) }
							</h3>
							<p className="description">
								{ __(
									'Choose which values to copy into the post.',
									'purpleplatypus-markdown-importer'
								) }
							</p>
							{ Object.keys( use ).map( ( f ) => (
								<CheckboxControl
									key={ f }
									checked={ !! use[ f ] }
									onChange={ ( on ) =>
										setUse( { ...use, [ f ]: on } )
									}
									label={ `${ FIELD_LABELS[ f ] }: ${ show(
										analysis.suggested[ f ]
									) }` }
									help={
										! isEmpty( f ) && f !== 'date'
											? __(
													'This replaces the current value.',
													'purpleplatypus-markdown-importer'
											  )
											: undefined
									}
									__nextHasNoMarginBottom
								/>
							) ) }
						</>
					) }

					<h3>
						{ __( 'Images', 'purpleplatypus-markdown-importer' ) }
					</h3>
					<ImageTable plan={ plan } />
					{ missing > 0 && (
						<Notice status="warning" isDismissible={ false }>
							{ sprintf(
								/* translators: %d: number of images */
								_n(
									'%d image was not found among the files you chose. It stays as written in the Markdown.',
									'%d images were not found among the files you chose. They stay as written in the Markdown.',
									missing,
									'purpleplatypus-markdown-importer'
								),
								missing
							) }
						</Notice>
					) }
					<div className="ppmd-buttons">
						<Button
							variant="secondary"
							onClick={ () =>
								pickFiles(
									{
										accept: '.png,.jpg,.jpeg,.gif,.webp,.svg,.zip,.textpack',
									},
									onAddImages
								)
							}
						>
							{ __(
								'Add image files…',
								'purpleplatypus-markdown-importer'
							) }
						</Button>
						<CheckboxControl
							checked={ fetchRemote }
							onChange={ setFetchRemote }
							label={ __(
								'Download images linked from other websites',
								'purpleplatypus-markdown-importer'
							) }
							__nextHasNoMarginBottom
						/>
					</div>
					{ addNotice && (
						<Notice
							status={ addNotice.status }
							onRemove={ () => setAddNotice( null ) }
						>
							{ addNotice.text }
							{ addNotice.notes.map( ( n ) => (
								<p key={ n }>{ n }</p>
							) ) }
						</Notice>
					) }
					{ unmatched.length > 0 && (
						<div className="ppmd-unmatched">
							<p>
								<strong>
									{ __(
										'Added files that do not match any image in the Markdown (they will not be uploaded):',
										'purpleplatypus-markdown-importer'
									) }
								</strong>
							</p>
							<ul>
								{ unmatched.map( ( a ) => (
									<li key={ a.path }>
										<code>{ a.path }</code>
									</li>
								) ) }
							</ul>
						</div>
					) }

					{ analysis.links?.length > 0 && (
						<>
							<h3>
								{ __(
									'Links to other files',
									'purpleplatypus-markdown-importer'
								) }
							</h3>
							<p className="description">
								{ __(
									'Links to other Markdown files go to the page made from that file. They are filled in as those files are imported. For a link that matches none, you can choose a post or page of this site.',
									'purpleplatypus-markdown-importer'
								) }
							</p>
							<LinkTable
								links={ analysis.links }
								choices={ choices }
								onChoose={ chooseLinkTarget }
								disabled={ busy }
							/>
							{ brokenLinks > 0 && (
								<Notice
									status="warning"
									isDismissible={ false }
								>
									{ sprintf(
										/* translators: %d: number of links */
										_n(
											'%d link matches no file. It stays as written in the page.',
											'%d links match no file. They stay as written in the page.',
											brokenLinks,
											'purpleplatypus-markdown-importer'
										),
										brokenLinks
									) }
								</Notice>
							) }
						</>
					) }

					<div className="ppmd-footer">
						<Button
							variant="tertiary"
							onClick={ openPreview }
							disabled={ busy }
						>
							{ __(
								'Preview',
								'purpleplatypus-markdown-importer'
							) }
						</Button>
						<span className="ppmd-spacer" />
						<Button variant="tertiary" onClick={ close }>
							{ __(
								'Cancel',
								'purpleplatypus-markdown-importer'
							) }
						</Button>
						<Button
							variant="primary"
							onClick={ runImport }
							disabled={ busy }
						>
							{ current.managed
								? __(
										'Replace and import',
										'purpleplatypus-markdown-importer'
								  )
								: __(
										'Import',
										'purpleplatypus-markdown-importer'
								  ) }
						</Button>
					</div>
				</div>
			) }

			{ stage === 'working' && (
				<div className="ppmd-working">
					<Spinner />
					<p>
						{ progress ||
							__(
								'Working…',
								'purpleplatypus-markdown-importer'
							) }
					</p>
				</div>
			) }

			{ stage === 'done' && report && (
				<div className="ppmd-done">
					<Notice status="success" isDismissible={ false }>
						{ __(
							'The Markdown is in the editor. Review the post, then save it to keep the import.',
							'purpleplatypus-markdown-importer'
						) }
					</Notice>
					<p>
						{ sprintf(
							/* translators: 1: uploaded count, 2: reused count */
							__(
								'Images: %1$d uploaded, %2$d already in the Media Library.',
								'purpleplatypus-markdown-importer'
							),
							report.uploaded,
							report.reused
						) }
					</p>
					{ report.failed.length > 0 && (
						<Notice status="error" isDismissible={ false }>
							<strong>
								{ __(
									'These images could not be imported:',
									'purpleplatypus-markdown-importer'
								) }
							</strong>
							<ul>
								{ report.failed.map( ( f ) => (
									<li key={ f.ref }>
										<code>{ f.ref }</code>: { f.message }
									</li>
								) ) }
							</ul>
						</Notice>
					) }
					{ report.missing.length > 0 && (
						<Notice status="warning" isDismissible={ false }>
							<strong>
								{ __(
									'These images were not found:',
									'purpleplatypus-markdown-importer'
								) }
							</strong>
							<ul>
								{ report.missing.map( ( r ) => (
									<li key={ r }>
										<code>{ r }</code>
									</li>
								) ) }
							</ul>
						</Notice>
					) }
					{ report.notes.map( ( n ) => (
						<Notice
							key={ n }
							status="warning"
							isDismissible={ false }
						>
							{ n }
						</Notice>
					) ) }
					<div className="ppmd-footer">
						<span className="ppmd-spacer" />
						<Button variant="primary" onClick={ close }>
							{ __(
								'Close',
								'purpleplatypus-markdown-importer'
							) }
						</Button>
					</div>
				</div>
			) }

			{ preview && (
				<Modal
					title={ __(
						'Preview',
						'purpleplatypus-markdown-importer'
					) }
					onRequestClose={ () => setPreview( null ) }
					size="fill"
					className="ppmd-modal ppmd-preview-modal"
				>
					<PreviewFrame
						html={ preview.html }
						features={ preview.features }
						title={ __(
							'Preview',
							'purpleplatypus-markdown-importer'
						) }
					/>
				</Modal>
			) }
		</Modal>
	);
}
