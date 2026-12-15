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

/** Open a hidden file input and call back with the chosen files. */
export function pickFiles(
	{ accept, multiple = true, directory = false },
	onFiles
) {
	const input = document.createElement( 'input' );
	input.type = 'file';
	input.multiple = multiple;
	if ( accept ) {
		input.accept = accept;
	}
	if ( directory ) {
		input.setAttribute( 'webkitdirectory', '' );
	}
	input.addEventListener( 'change', () => {
		if ( input.files && input.files.length ) {
			onFiles( Array.from( input.files ) );
		}
	} );
	input.click();
}
