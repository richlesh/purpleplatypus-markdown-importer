import { __, _n, sprintf } from '@wordpress/i18n';
import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { store as editorStore } from '@wordpress/editor';
import { Button, Modal, Notice, Spinner } from '@wordpress/components';
import { applyMarkdown, currentSource, titleOptions } from './apply';
import { renderMarkdown } from './api';
import { collect } from './files';
import { pickFiles } from './components';
import PreviewFrame from './PreviewFrame';
import { planImages, syncImages } from './sync';
import { uiStore } from './store';

/** Edit the stored Markdown with a live preview of the generated HTML. */
export default function EditModal() {
	const { close, bump } = useDispatch( uiStore );
	const { postId, slug } = useSelect( ( select ) => {
		const ed = select( editorStore );
		return {
			postId: ed.getCurrentPostId(),
			slug: ed.getEditedPostAttribute( 'slug' ) || '',
		};
	}, [] );

	const original = useRef( currentSource() ).current;
	const [ text, setText ] = useState( original );
	const [ result, setResult ] = useState( null );
	const [ busy, setBusy ] = useState( true );
	const [ error, setError ] = useState( '' );
	const [ images, setImages ] = useState( new Map() );
	const [ message, setMessage ] = useState( '' );
	const [ applying, setApplying ] = useState( false );
	const [ rev, setRev ] = useState( 0 );
	const [ confirming, setConfirming ] = useState( false );

	// Render shortly after typing stops.
	useEffect( () => {
		const controller = new window.AbortController();
		const timer = setTimeout(
			async () => {
				setBusy( true );
				try {
					const res = await renderMarkdown(
						text,
						postId,
						controller.signal,
						titleOptions()
					);
					setResult( { ...res, text } );
					setError( '' );
				} catch ( e ) {
					if ( e.name !== 'AbortError' ) {
						setError( e.message || String( e ) );
					}
				} finally {
					if ( ! controller.signal.aborted ) {
						setBusy( false );
					}
				}
			},
			original === text && result ? 0 : 500
		);
		return () => {
			clearTimeout( timer );
			controller.abort();
		};
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ text, postId, rev ] );

	const plan = useMemo(
		() => ( result ? planImages( result.images, '', images, false ) : [] ),
		[ result, images ]
	);
	const unresolved = plan.filter(
		( p ) => p.plan === 'upload' || p.plan === 'missing'
	);
	const changed = text !== original;

	const addImages = async ( files ) => {
		const got = await collect( files );
		const merged = new Map( images );
		got.images.forEach( ( f, p ) => merged.set( p, f ) );
		setImages( merged );
		const next = planImages( result.images, '', merged, false );
		const hits = next.filter( ( p ) => p.plan === 'upload' ).length;
		if ( ! hits ) {
			setMessage(
				__(
					'None of those files match an image in the Markdown.',
					'purpleplatypus-markdown-importer'
				)
			);
			return;
		}
		setBusy( true );
		setMessage( '' );
		const outcome = await syncImages( {
			postId,
			plan: next,
			slug,
			onProgress: setMessage,
		} );
		setMessage(
			outcome.failed.length
				? sprintf(
						/* translators: %d: number of images */ __(
							'%d images could not be imported.',
							'purpleplatypus-markdown-importer'
						),
						outcome.failed.length
				  )
				: ''
		);
		setRev( ( r ) => r + 1 );
	};

	const apply = async () => {
		setApplying( true );
		try {
			// The live preview has normally rendered exactly this text already.
			const final =
				result && result.text === text
					? result
					: await renderMarkdown(
							text,
							postId,
							undefined,
							titleOptions()
					  );
			await applyMarkdown( { markdown: text, html: final.html } );
			bump();
			close();
		} catch ( e ) {
			setError( e.message || String( e ) );
			setApplying( false );
		}
	};

	const cancel = () => {
		if ( changed ) {
			setConfirming( true );
		} else {
			close();
		}
	};

	return (
		<Modal
			title={ __( 'Edit Markdown', 'purpleplatypus-markdown-importer' ) }
			onRequestClose={ cancel }
			isFullScreen
			className="ppmd-modal ppmd-edit-modal"
			shouldCloseOnClickOutside={ false }
		>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			<div className="ppmd-edit">
				<div className="ppmd-edit-pane">
					<textarea
						className="ppmd-source"
						value={ text }
						onChange={ ( e ) => setText( e.target.value ) }
						spellCheck={ false }
						aria-label={ __(
							'Markdown source',
							'purpleplatypus-markdown-importer'
						) }
					/>
				</div>
				<div className="ppmd-edit-pane">
					{ result && (
						<PreviewFrame
							html={ result.html }
							features={ result.features }
							title={ __(
								'Preview',
								'purpleplatypus-markdown-importer'
							) }
						/>
					) }
				</div>
			</div>
			<div className="ppmd-footer">
				{ unresolved.length > 0 && (
					<span className="ppmd-warn">
						{ sprintf(
							/* translators: %d: number of images */
							_n(
								'%d image is not in the Media Library.',
								'%d images are not in the Media Library.',
								unresolved.length,
								'purpleplatypus-markdown-importer'
							),
							unresolved.length
						) }
					</span>
				) }
				<Button
					variant="secondary"
					onClick={ () =>
						pickFiles(
							{
								accept: '.png,.jpg,.jpeg,.gif,.webp,.svg,.zip,.textpack',
							},
							addImages
						)
					}
					disabled={ ! result }
				>
					{ __(
						'Add image files…',
						'purpleplatypus-markdown-importer'
					) }
				</Button>
				{ ( busy || message ) && (
					<span className="ppmd-status">
						{ busy && <Spinner /> } { message }
					</span>
				) }
				<span className="ppmd-spacer" />
				<Button variant="tertiary" onClick={ cancel }>
					{ __( 'Cancel', 'purpleplatypus-markdown-importer' ) }
				</Button>
				<Button
					variant="primary"
					onClick={ apply }
					disabled={ ! changed || applying || busy || !! error }
				>
					{ __(
						'Apply to post',
						'purpleplatypus-markdown-importer'
					) }
				</Button>
			</div>
			{ confirming && (
				<Modal
					title={ __(
						'Discard changes?',
						'purpleplatypus-markdown-importer'
					) }
					onRequestClose={ () => setConfirming( false ) }
					size="small"
				>
					<p>
						{ __(
							'Your changes to the Markdown have not been applied to the post.',
							'purpleplatypus-markdown-importer'
						) }
					</p>
					<div className="ppmd-footer">
						<span className="ppmd-spacer" />
						<Button
							variant="tertiary"
							onClick={ () => setConfirming( false ) }
						>
							{ __(
								'Keep editing',
								'purpleplatypus-markdown-importer'
							) }
						</Button>
						<Button
							variant="primary"
							isDestructive
							onClick={ close }
						>
							{ __(
								'Discard changes',
								'purpleplatypus-markdown-importer'
							) }
						</Button>
					</div>
				</Modal>
			) }
		</Modal>
	);
}
