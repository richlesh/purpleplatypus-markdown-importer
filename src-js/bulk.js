import { createRoot } from '@wordpress/element';
import BulkApp from './BulkApp';
import './bulk.css';

const root = document.getElementById( 'ppmd-bulk-root' );
if ( root ) {
	createRoot( root ).render( <BulkApp /> );
}
