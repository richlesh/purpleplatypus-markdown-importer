import { __ } from '@wordpress/i18n';
import { registerPlugin } from '@wordpress/plugins';
import {
	PluginMoreMenuItem,
	PluginSidebar,
	PluginSidebarMoreMenuItem,
} from '@wordpress/editor';
import { useDispatch, useSelect } from '@wordpress/data';
import './block';
import { cfg } from './config';
import EditModal from './EditModal';
import ImportModal from './ImportModal';
import PreviewModal from './PreviewModal';
import SidebarBody from './Sidebar';
import { uiStore } from './store';
import './editor.css';

/**
 * The PurplePlatypus mascot (assets/images/icon.svg, the same picture as the plugin's
 * WordPress.org icon). Loaded as an image file so the editor script stays small.
 */
const icon = (
	<img
		src={ `${ cfg.assetsUrl }images/icon.svg` }
		alt=""
		width={ 24 }
		height={ 24 }
		className="ppmd-icon"
	/>
);

function Modals() {
	const modal = useSelect( ( select ) => select( uiStore ).getModal(), [] );
	if ( modal === 'import' ) {
		return <ImportModal />;
	}
	if ( modal === 'edit' ) {
		return <EditModal />;
	}
	if ( modal === 'preview' ) {
		return <PreviewModal />;
	}
	return null;
}

function Plugin() {
	const { open } = useDispatch( uiStore );
	return (
		<>
			<PluginSidebarMoreMenuItem target="ppmd-sidebar" icon={ icon }>
				{ __( 'Markdown', 'purpleplatypus-markdown-importer' ) }
			</PluginSidebarMoreMenuItem>
			<PluginSidebar
				name="ppmd-sidebar"
				title={ __( 'Markdown', 'purpleplatypus-markdown-importer' ) }
				icon={ icon }
			>
				<SidebarBody />
			</PluginSidebar>
			{ cfg.canImport && (
				<PluginMoreMenuItem
					icon={ icon }
					onClick={ () => open( 'import' ) }
				>
					{ __(
						'Markdown Import…',
						'purpleplatypus-markdown-importer'
					) }
				</PluginMoreMenuItem>
			) }
			<Modals />
		</>
	);
}

registerPlugin( 'ppmd', { render: Plugin, icon } );
