import { __ } from '@wordpress/i18n';
import { registerPlugin } from '@wordpress/plugins';
import {
	PluginMoreMenuItem,
	PluginSidebar,
	PluginSidebarMoreMenuItem,
} from '@wordpress/editor';
import { SVG, Path } from '@wordpress/primitives';
import { useDispatch, useSelect } from '@wordpress/data';
import './block';
import { cfg } from './config';
import EditModal from './EditModal';
import ImportModal from './ImportModal';
import PreviewModal from './PreviewModal';
import SidebarBody from './Sidebar';
import { uiStore } from './store';
import './editor.css';

/** A document with a down arrow: "Markdown" import. */
const icon = (
	<SVG xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24">
		<Path d="M4 6.5A2.5 2.5 0 0 1 6.5 4h11A2.5 2.5 0 0 1 20 6.5v11a2.5 2.5 0 0 1-2.5 2.5h-11A2.5 2.5 0 0 1 4 17.5v-11Zm2.5-1a1 1 0 0 0-1 1v11a1 1 0 0 0 1 1h11a1 1 0 0 0 1-1v-11a1 1 0 0 0-1-1h-11ZM7 15.5v-7h1.6l1.9 2.7 1.9-2.7H14v7h-1.5v-4.6l-2 2.7-2-2.7v4.6H7Zm8.5-3h1.2V10h1.5l-2.1 3.2-2.1-3.2h1.5v2.5Z" />
	</SVG>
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
