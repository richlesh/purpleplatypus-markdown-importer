import { __ } from '@wordpress/i18n';
import { planLabel } from './sync';

/** Table of image paths and what will happen to each. */
export function ImageTable( { plan } ) {
	if ( ! plan.length ) {
		return (
			<p>
				{ __(
					'The Markdown has no images.',
					'purpleplatypus-markdown-importer'
				) }
			</p>
		);
	}
	return (
		<table className="ppmd-table">
			<thead>
				<tr>
					<th>
						{ __(
							'Image path',
							'purpleplatypus-markdown-importer'
						) }
					</th>
					<th>
						{ __(
							'What happens',
							'purpleplatypus-markdown-importer'
						) }
					</th>
				</tr>
			</thead>
			<tbody>
				{ plan.map( ( p ) => (
					<tr key={ p.ref } className={ `ppmd-plan-${ p.plan }` }>
						<td>
							<code>{ p.ref }</code>
						</td>
						<td>
							{ planLabel( p.plan ) }
							{ p.plan === 'upload' && p.file && (
								<span className="ppmd-plan-file">
									{ p.file.ppmdPath || p.file.name }
								</span>
							) }
						</td>
					</tr>
				) ) }
			</tbody>
		</table>
	);
}

/** The file input of the dialog that is open, kept so the browser cannot discard it. */
let pendingInput = null;

/**
 * Open the browser's file dialog and call back with the chosen files.
 *
 * The input is attached to the page, and referenced here, until the dialog closes. A detached
 * input that nothing references can be garbage collected while the dialog is open; its change
 * event then never fires and the selection is lost. Choosing several files keeps the dialog open
 * longer, so that is when it happened.
 *
 * @param {Object}   options
 * @param {string=}  options.accept    File types, as for <input accept>.
 * @param {boolean=} options.multiple  Allow several files.
 * @param {boolean=} options.directory Choose a folder.
 * @param {Function} onFiles           Called with an array of File objects.
 */
export function pickFiles(
	{ accept, multiple = true, directory = false },
	onFiles
) {
	if ( pendingInput ) {
		pendingInput.remove();
	}
	const input = document.createElement( 'input' );
	input.type = 'file';
	input.multiple = multiple;
	input.hidden = true;
	input.className = 'ppmd-file-input';
	if ( accept ) {
		input.accept = accept;
	}
	if ( directory ) {
		input.setAttribute( 'webkitdirectory', '' );
	}
	const done = () => {
		input.remove();
		if ( pendingInput === input ) {
			pendingInput = null;
		}
	};
	input.addEventListener( 'change', () => {
		const files = input.files ? Array.from( input.files ) : [];
		done();
		if ( files.length ) {
			onFiles( files );
		}
	} );
	input.addEventListener( 'cancel', done );
	document.body.appendChild( input );
	pendingInput = input;
	input.click();
}
