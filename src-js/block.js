import { __ } from '@wordpress/i18n';
import { registerBlockType } from '@wordpress/blocks';
import { BlockControls, useBlockProps } from '@wordpress/block-editor';
import { RawHTML } from '@wordpress/element';
import { ToolbarButton, ToolbarGroup } from '@wordpress/components';
import { useDispatch } from '@wordpress/data';
import { cfg } from './config';
import PreviewFrame from './PreviewFrame';
import { uiStore } from './store';

function Edit( { attributes } ) {
	// Use the whole width of the editor canvas instead of the theme's content width. Only the
	// editor view: the saved markup is unchanged, so the front end keeps the theme's layout.
	const blockProps = useBlockProps( {
		className: 'ppmd-block',
		style: {
			maxWidth: 'none',
			width: '100%',
			marginLeft: 0,
			marginRight: 0,
		},
	} );
	const { open } = useDispatch( uiStore );
	return (
		<div { ...blockProps }>
			{ cfg.canImport && (
				<BlockControls>
					<ToolbarGroup>
						<ToolbarButton onClick={ () => open( 'edit' ) }>
							{ __(
								'Edit Markdown',
								'purpleplatypus-markdown-importer'
							) }
						</ToolbarButton>
						<ToolbarButton onClick={ () => open( 'import' ) }>
							{ __(
								'Re-import',
								'purpleplatypus-markdown-importer'
							) }
						</ToolbarButton>
					</ToolbarGroup>
				</BlockControls>
			) }
			<PreviewFrame
				html={ attributes.html }
				autoHeight
				title={ __(
					'Markdown preview',
					'purpleplatypus-markdown-importer'
				) }
			/>
		</div>
	);
}

/**
 * The saved markup must match what PPMD\Storage::wrap() writes:
 * <div class="wp-block-ppmd-markdown ppmd-markdown">HTML</div>
 */
registerBlockType( 'ppmd/markdown', {
	apiVersion: 3,
	title: __( 'Markdown', 'purpleplatypus-markdown-importer' ),
	description: __(
		'Content generated from imported Markdown. Edit the Markdown to change it.',
		'purpleplatypus-markdown-importer'
	),
	category: 'text',
	icon: (
		<img
			src={ `${ cfg.assetsUrl }images/icon.svg` }
			alt=""
			width={ 24 }
			height={ 24 }
			className="ppmd-icon"
		/>
	),
	attributes: {
		html: {
			type: 'string',
			source: 'html',
			selector: '.wp-block-ppmd-markdown',
			default: '',
		},
	},
	supports: {
		inserter: false,
		html: false,
		multiple: false,
		reusable: false,
		customClassName: false,
	},
	edit: Edit,
	save: ( { attributes } ) => {
		const props = useBlockProps.save( { className: 'ppmd-markdown' } );
		return (
			<div { ...props }>
				<RawHTML>{ attributes.html }</RawHTML>
			</div>
		);
	},
} );
