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
} from '@wordpress/components';
import { applyMarkdown } from './apply';
import { renderMarkdown } from './api';
import { collect, toDataUrl } from './files';
import { ImageTable, pickFiles } from './components';
import PreviewFrame from './PreviewFrame';
import { basename, normalizeRef } from './paths';
import { planImages, syncImages } from './sync';
import { uiStore } from './store';

const FIELD_LABELS = {
	title: __( 'Title', 'purpleplatypus-markdown-importer' ),
	slug: __( 'Slug', 'purpleplatypus-markdown-importer' ),
	excerpt: __( 'Excerpt', 'purpleplatypus-markdown-importer' ),
	date: __( 'Date', 'purpleplatypus-markdown-importer' ),
	tags: __( 'Tags', 'purpleplatypus-markdown-importer' ),
	categories: __( 'Categories', 'purpleplatypus-markdown-importer' ),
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
			managed: !! meta._ppmd_source,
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
	const [ fetchRemote, setFetchRemote ] = useState( true );
	const [ dropTitle, setDropTitle ] = useState( current.dropTitle );
	const [ use, setUse ] = useState( {} );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ progress, setProgress ] = useState( '' );
	const [ report, setReport ] = useState( null );
	const [ preview, setPreview ] = useState( null );

	const md = pack ? pack.markdowns[ mdIndex ] : null;
	const plan = useMemo(
		() =>
			analysis && md
				? planImages( analysis.images, md.path, images, fetchRemote )
				: [],
		[ analysis, md, images, fetchRemote ]
	);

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
			default:
				return false;
		}
	};

	const analyse = async ( chosen, index ) => {
		setBusy( true );
		setError( '' );
		try {
			const text = chosen.markdowns[ index ].text;
			const res = await renderMarkdown( text, current.postId, undefined, {
				title: current.title,
				dropTitle,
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
		// Adding images to something already loaded keeps the Markdown.
		if ( pack && ! got.markdowns.length ) {
			const merged = new Map( images );
			got.images.forEach( ( f, p ) => merged.set( p, f ) );
			setImages( merged );
			setBusy( false );
			return;
		}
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
		setPack( got );
		setImages( got.images );
		setMdIndex( 0 );
		await analyse( got, 0 );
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
				{ title: effectiveTitle(), dropTitle }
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

			setProgress(
				__( 'Generating the page…', 'purpleplatypus-markdown-importer' )
			);
			const final = await renderMarkdown(
				md.text,
				current.postId,
				undefined,
				{ title: effectiveTitle(), dropTitle }
			);
			const notes = await applyMarkdown( {
				markdown: md.text,
				html: final.html,
				file: basename( md.path ),
				fields,
				dropTitle,
			} );
			bump();
			setReport( { ...outcome, notes: [ ...pack.notes, ...notes ] } );
			setStage( 'done' );
		} catch ( e ) {
			setError( e.message || String( e ) );
			setStage( 'review' );
		}
	};

	const missing = plan.filter( ( p ) => p.plan === 'missing' ).length;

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
									onFiles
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
