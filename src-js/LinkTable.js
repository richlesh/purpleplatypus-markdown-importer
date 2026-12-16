import { __, sprintf } from '@wordpress/i18n';
import { useEffect, useState } from '@wordpress/element';
import { Button, ComboboxControl } from '@wordpress/components';
import { searchPosts } from './api';

/** Post picker: search the site's posts and pages (drafts too) and choose one. */
function PostPicker( { onSelect, onCancel } ) {
	const [ term, setTerm ] = useState( '' );
	const [ options, setOptions ] = useState( [] );

	useEffect( () => {
		let current = true;
		const timer = setTimeout( () => {
			searchPosts( term )
				.then( ( found ) => {
					if ( current ) {
						setOptions( found );
					}
				} )
				.catch( () => {} );
		}, 250 );
		return () => {
			current = false;
			clearTimeout( timer );
		};
	}, [ term ] );

	return (
		<div className="ppmd-picker">
			<ComboboxControl
				label={ __(
					'Link to this post or page',
					'purpleplatypus-markdown-importer'
				) }
				value={ null }
				options={ options }
				onFilterValueChange={ setTerm }
				onChange={ ( value ) => {
					if ( value ) {
						onSelect( Number( value ) );
					}
				} }
				__nextHasNoMarginBottom
			/>
			<Button variant="tertiary" onClick={ onCancel }>
				{ __( 'Cancel', 'purpleplatypus-markdown-importer' ) }
			</Button>
		</div>
	);
}

/**
 * Links from the Markdown to other Markdown files, and what each one goes to. A link that matches
 * no imported file stays as written; the user can pick a post of the site for it instead.
 *
 * @param {Object}   props
 * @param {Object[]} props.links    Entries from the server: {ref,key,resolved,id,title}.
 * @param {Object}   props.choices  The user's choices, link key => post ID.
 * @param {Function} props.onChoose Called with (key, postId); postId 0 clears the choice.
 * @param {boolean=} props.disabled Disable the buttons while something is running.
 */
export default function LinkTable( { links, choices, onChoose, disabled } ) {
	const [ picking, setPicking ] = useState( null );
	if ( ! links.length ) {
		return null;
	}
	return (
		<table className="ppmd-link-table">
			<thead>
				<tr>
					<th>
						{ __( 'Link', 'purpleplatypus-markdown-importer' ) }
					</th>
					<th>
						{ __(
							'What it goes to',
							'purpleplatypus-markdown-importer'
						) }
					</th>
				</tr>
			</thead>
			<tbody>
				{ links.map( ( link ) => {
					const chosen = !! choices[ link.key ] && link.resolved;
					return (
						<tr
							key={ link.ref }
							className={
								link.resolved
									? 'ppmd-plan-library'
									: 'ppmd-plan-missing'
							}
						>
							<td>
								<code>{ link.ref }</code>
							</td>
							<td>
								{ link.resolved
									? sprintf(
											/* translators: %s: title of a post */
											__(
												'Goes to “%s”',
												'purpleplatypus-markdown-importer'
											),
											link.title ||
												__(
													'(no title)',
													'purpleplatypus-markdown-importer'
												)
									  )
									: __(
											'No imported file matches. Stays as written.',
											'purpleplatypus-markdown-importer'
									  ) }
								{ chosen && (
									<span className="ppmd-plan-file">
										{ __(
											'your choice',
											'purpleplatypus-markdown-importer'
										) }
									</span>
								) }
								{ picking === link.key ? (
									<PostPicker
										onSelect={ ( id ) => {
											setPicking( null );
											onChoose( link.key, id );
										} }
										onCancel={ () => setPicking( null ) }
									/>
								) : (
									( ! link.resolved || chosen ) && (
										<div className="ppmd-link-actions">
											<Button
												variant="link"
												disabled={ disabled }
												onClick={ () =>
													setPicking( link.key )
												}
											>
												{ link.resolved
													? __(
															'Change…',
															'purpleplatypus-markdown-importer'
													  )
													: __(
															'Choose a post…',
															'purpleplatypus-markdown-importer'
													  ) }
											</Button>
											{ chosen && (
												<Button
													variant="link"
													disabled={ disabled }
													onClick={ () =>
														onChoose( link.key, 0 )
													}
												>
													{ __(
														'Clear',
														'purpleplatypus-markdown-importer'
													) }
												</Button>
											) }
										</div>
									)
								) }
							</td>
						</tr>
					);
				} ) }
			</tbody>
		</table>
	);
}
