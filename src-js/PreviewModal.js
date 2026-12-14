import { __ } from '@wordpress/i18n';
import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useState } from '@wordpress/element';
import { store as editorStore } from '@wordpress/editor';
import { Modal, Notice, Spinner } from '@wordpress/components';
import { currentSource, titleOptions } from './apply';
import { renderMarkdown } from './api';
import PreviewFrame from './PreviewFrame';
import { uiStore } from './store';

/** Preview of the post's Markdown as it will be saved. */
export default function PreviewModal() {
	const { close } = useDispatch( uiStore );
	const postId = useSelect(
		( select ) => select( editorStore ).getCurrentPostId(),
		[]
	);
	const [ result, setResult ] = useState( null );
	const [ error, setError ] = useState( '' );

	useEffect( () => {
		renderMarkdown( currentSource(), postId, undefined, titleOptions() )
			.then( setResult )
			.catch( ( e ) => setError( e.message || String( e ) ) );
	}, [ postId ] );

	return (
		<Modal
			title={ __( 'Preview', 'purpleplatypus-markdown-importer' ) }
			onRequestClose={ close }
			size="fill"
			className="ppmd-modal ppmd-preview-modal"
		>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ ! result && ! error && <Spinner /> }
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
		</Modal>
	);
}
