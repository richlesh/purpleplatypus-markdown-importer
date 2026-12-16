import { __, _n, sprintf } from '@wordpress/i18n';
import { useEffect, useMemo, useState } from '@wordpress/element';
import {
	Button,
	CheckboxControl,
	Notice,
	SelectControl,
	Spinner,
	TextControl,
} from '@wordpress/components';
import { chooseLink, finishImport, importFile, planImport } from './api';
import { pickFiles } from './components';
import { cfg } from './config';
import {
	collect,
	filesFromEntries,
	projectRoot,
	readDrop,
	withinProject,
} from './files';
import LinkTable from './LinkTable';
import { cleanPrefix, joinPrefix } from './paths';
import { planImages, syncImages } from './sync';

const FINISH_CHUNK = 10;

/**
 * Takes the project folder off the collected paths (see projectRoot()). Paths within the project
 * are used to match images; the path stored for each file puts the prefix in front again.
 *
 * @param {Object} got  Result of collect().
 * @param {Object} root Result of projectRoot().
 * @return {Object} The same result with paths within the project.
 */
function insideProject( got, root ) {
	if ( ! root.strip ) {
		return got;
	}
	const images = new Map();
	got.images.forEach( ( file, path ) => {
		file.ppmdPath = withinProject( root, path );
		images.set( file.ppmdPath, file );
	} );
	return {
		...got,
		markdowns: got.markdowns.map( ( m ) => ( {
			...m,
			path: withinProject( root, m.path ),
		} ) ),
		images,
	};
}

/** The links of one imported post that match no file, each with a picker for a post of the site. */
function PostLinks( { post } ) {
	const [ links, setLinks ] = useState( post.links );
	const [ choices, setChoices ] = useState( {} );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );

	const choose = async ( key, target ) => {
		const link = links.find( ( l ) => l.key === key );
		setBusy( true );
		setError( '' );
		try {
			const res = await chooseLink( post.id, link.ref, target );
			setLinks( res.links );
			setChoices( ( c ) => {
				const next = { ...c };
				if ( target ) {
					next[ key ] = target;
				} else {
					delete next[ key ];
				}
				return next;
			} );
		} catch ( e ) {
			setError( e.message || String( e ) );
		}
		setBusy( false );
	};

	// Show the links that need a decision, and those the user decided on.
	const shown = links.filter( ( l ) => ! l.resolved || choices[ l.key ] );
	if ( ! shown.length ) {
		return null;
	}
	return (
		<div className="ppmd-post-links">
			<h4>
				<a href={ post.edit_url }>
					{ post.title ||
						__( '(no title)', 'purpleplatypus-markdown-importer' ) }
				</a>
			</h4>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			<LinkTable
				links={ shown }
				choices={ choices }
				onChoose={ choose }
				disabled={ busy }
			/>
		</div>
	);
}

export default function BulkApp() {
	const types = cfg.postTypes || [ { value: 'post', label: 'Posts' } ];

	const [ stage, setStage ] = useState( 'pick' ); // pick | review | working | done
	const [ pack, setPack ] = useState( null );
	const [ selected, setSelected ] = useState( new Set() );
	// What each file will do, from the server: path => { slug, title, existing, error }.
	const [ plans, setPlans ] = useState( {} );
	// Files that match a post made earlier: path => false to leave that post as it is.
	const [ replace, setReplace ] = useState( {} );
	const [ postType, setPostType ] = useState( types[ 0 ].value );
	// Name of the project folder, put in front of each file's path: project1/docs/setup.md.
	const [ prefix, setPrefix ] = useState( '' );
	const [ fetchRemote, setFetchRemote ] = useState( true );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ progress, setProgress ] = useState( '' );
	const [ report, setReport ] = useState( null );
	const [ dragging, setDragging ] = useState( false );

	// A file dropped next to the drop area would otherwise be opened by the browser, leaving the page.
	useEffect( () => {
		const stop = ( e ) => {
			if ( e.dataTransfer?.types?.includes( 'Files' ) ) {
				e.preventDefault();
			}
		};
		window.addEventListener( 'dragover', stop );
		window.addEventListener( 'drop', stop );
		return () => {
			window.removeEventListener( 'dragover', stop );
			window.removeEventListener( 'drop', stop );
		};
	}, [] );

	const chosen = useMemo(
		() =>
			pack
				? pack.markdowns.filter( ( m ) => selected.has( m.path ) )
				: [],
		[ pack, selected ]
	);

	/** The path stored for a file: the project folder name, then the path within the project. */
	const full = ( path, p = prefix ) => joinPrefix( p, path );

	/** Ask the server for the slug of each file and the post it matches, a few files at a time. */
	const planFiles = async ( markdowns, type, p = prefix ) => {
		const found = {};
		let batch = [];
		let size = 0;
		const flush = async () => {
			if ( ! batch.length ) {
				return;
			}
			const res = await planImport( batch, type );
			for ( const f of res.files ) {
				found[ f.path ] = f;
			}
			batch = [];
			size = 0;
		};
		for ( const md of markdowns ) {
			batch.push( { ...md, path: full( md.path, p ) } );
			size += md.text.length;
			if ( batch.length >= 25 || size > 1024 * 1024 ) {
				await flush();
			}
		}
		await flush();
		return found;
	};

	const changeType = async ( type ) => {
		setPostType( type );
		setBusy( true );
		try {
			setPlans( await planFiles( pack.markdowns, type ) );
		} catch ( e ) {
			setError( e.message || String( e ) );
		}
		setBusy( false );
	};

	/** The prefix was edited: look again at which posts the files match. */
	const applyPrefix = async () => {
		const clean = cleanPrefix( prefix );
		setPrefix( clean );
		setBusy( true );
		try {
			setPlans( await planFiles( pack.markdowns, postType, clean ) );
		} catch ( e ) {
			setError( e.message || String( e ) );
		}
		setBusy( false );
	};

	const onFiles = async ( files ) => {
		setBusy( true );
		setError( '' );
		try {
			const collected = await collect( files );
			const root = projectRoot( collected, files );
			const got = insideProject( collected, root );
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
				return;
			}
			const found = await planFiles(
				got.markdowns,
				postType,
				root.prefix
			);
			setPrefix( root.prefix );
			setPack( got );
			setPlans( found );
			setReplace( {} );
			setSelected( new Set( got.markdowns.map( ( m ) => m.path ) ) );
			setStage( 'review' );
		} catch ( e ) {
			setError( e.message || String( e ) );
		} finally {
			setBusy( false );
		}
	};

	/** A folder, ZIP file or files were dropped on the page. */
	const onDrop = async ( event ) => {
		event.preventDefault();
		setDragging( false );
		if ( busy ) {
			return;
		}
		// Read the drop before the first await: the browser empties it after this handler.
		const drop = readDrop( event.dataTransfer );
		setBusy( true );
		let files;
		try {
			files = await filesFromEntries( drop );
		} catch ( e ) {
			setError( e.message || String( e ) );
			setBusy( false );
			return;
		}
		await onFiles( files );
	};

	const toggle = ( path, on ) => {
		const next = new Set( selected );
		if ( on ) {
			next.add( path );
		} else {
			next.delete( path );
		}
		setSelected( next );
	};

	const run = async () => {
		setStage( 'working' );
		setError( '' );
		const out = {
			files: [],
			failed: [],
			images: { uploaded: 0, reused: 0, failed: [], missing: [] },
			posts: [],
			notes: [ ...pack.notes ],
		};
		try {
			const total = chosen.length;
			let n = 0;
			for ( const md of chosen ) {
				n++;
				const label = sprintf(
					/* translators: 1: number, 2: total, 3: file path */
					__(
						'File %1$d of %2$d: %3$s',
						'purpleplatypus-markdown-importer'
					),
					n,
					total,
					full( md.path )
				);
				setProgress( label );
				let res;
				try {
					res = await importFile( {
						path: full( md.path ),
						markdown: md.text,
						postType,
						existing:
							replace[ md.path ] === false ? 'skip' : 'update',
					} );
				} catch ( e ) {
					out.failed.push( {
						path: full( md.path ),
						message: e.message || String( e ),
					} );
					continue;
				}
				out.files.push( { path: full( md.path ), ...res } );
				out.notes.push( ...res.notes );
				if ( res.status === 'skipped' ) {
					continue;
				}
				const plan = planImages(
					res.images,
					md.path,
					pack.images,
					fetchRemote
				);
				const outcome = await syncImages( {
					postId: res.id,
					plan,
					slug: res.slug,
					onProgress: ( m ) => setProgress( `${ label } – ${ m }` ),
				} );
				out.images.uploaded += outcome.uploaded;
				out.images.reused += outcome.reused;
				out.images.failed.push(
					...outcome.failed.map( ( f ) => ( {
						...f,
						path: full( md.path ),
					} ) )
				);
				out.images.missing.push(
					...outcome.missing.map( ( ref ) => ( {
						ref,
						path: full( md.path ),
					} ) )
				);
			}

			// Every file is in: generate the pages again, with the images and links in place.
			const ids = out.files
				.filter( ( f ) => f.status !== 'skipped' )
				.map( ( f ) => f.id );
			setProgress(
				__( 'Linking the pages…', 'purpleplatypus-markdown-importer' )
			);
			for ( let i = 0; i < ids.length; i += FINISH_CHUNK ) {
				const res = await finishImport( {
					ids: ids.slice( i, i + FINISH_CHUNK ),
				} );
				out.posts.push( ...res.posts );
				out.failed.push(
					...res.failed.map( ( f ) => ( {
						path: String( f.id ),
						message: f.message,
					} ) )
				);
			}
			// Posts imported earlier may have been waiting for one of these files.
			await finishImport( { others: true, skip: ids } );
			setReport( out );
			setStage( 'done' );
		} catch ( e ) {
			setError( e.message || String( e ) );
			setReport( out );
			setStage( 'done' );
		}
	};

	const reset = () => {
		setPack( null );
		setReport( null );
		setError( '' );
		setStage( 'pick' );
	};

	const statusOf = ( f ) => {
		switch ( f.status ) {
			case 'created':
				return __(
					'Created as a draft',
					'purpleplatypus-markdown-importer'
				);
			case 'updated':
				return __( 'Updated', 'purpleplatypus-markdown-importer' );
			default:
				return __( 'Skipped', 'purpleplatypus-markdown-importer' );
		}
	};

	const brokenOf = ( id ) => {
		const post = report.posts.find( ( p ) => p.id === id );
		return post ? post.links.filter( ( l ) => ! l.resolved ).length : 0;
	};

	return (
		<div className="ppmd-bulk-app">
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }

			{ stage === 'pick' && (
				<>
					<p>
						{ __(
							'Import several Markdown files at once. Each file becomes a draft post or page. Links from one file to another are filled in with the address of the page made from that file.',
							'purpleplatypus-markdown-importer'
						) }
					</p>
					<div
						className={ `ppmd-drop${
							dragging ? ' is-dragging' : ''
						}` }
						onDragOver={ ( e ) => {
							e.preventDefault();
							e.dataTransfer.dropEffect = 'copy';
							setDragging( true );
						} }
						onDragLeave={ ( e ) => {
							if (
								! e.currentTarget.contains( e.relatedTarget )
							) {
								setDragging( false );
							}
						} }
						onDrop={ onDrop }
					>
						<p className="ppmd-drop-title">
							{ __(
								'Drop the project folder here',
								'purpleplatypus-markdown-importer'
							) }
						</p>
						<p>
							{ __(
								'Drag the folder that contains the Markdown files and their images from the Finder or File Explorer. A ZIP file, a TextPack or several files work too.',
								'purpleplatypus-markdown-importer'
							) }
						</p>
						{ busy && <Spinner /> }
					</div>
					<p>
						{ __(
							'Or choose them. If the folder button does not let you choose a folder in your browser (DuckDuckGo, for one), drop the folder here instead, or choose a ZIP file.',
							'purpleplatypus-markdown-importer'
						) }
					</p>
					<div className="ppmd-buttons">
						<Button
							variant="primary"
							disabled={ busy }
							onClick={ () =>
								pickFiles( { directory: true }, onFiles )
							}
						>
							{ __(
								'Choose a folder…',
								'purpleplatypus-markdown-importer'
							) }
						</Button>
						<Button
							variant="secondary"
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
								'Choose files or a ZIP…',
								'purpleplatypus-markdown-importer'
							) }
						</Button>
					</div>
				</>
			) }

			{ stage === 'review' && pack && (
				<>
					{ pack.notes.map( ( n ) => (
						<Notice
							key={ n }
							status="warning"
							isDismissible={ false }
						>
							{ n }
						</Notice>
					) ) }
					<div className="ppmd-options">
						<TextControl
							label={ __(
								'Project folder',
								'purpleplatypus-markdown-importer'
							) }
							value={ prefix }
							onChange={ setPrefix }
							onBlur={ applyPrefix }
							onKeyDown={ ( e ) => {
								if ( e.key === 'Enter' ) {
									applyPrefix();
								}
							} }
							help={ __(
								'Starts the path stored for each file, so files with the same name in different projects stay apart. A file matches the post imported before from the same path. If you renamed the folder since then, type its old name.',
								'purpleplatypus-markdown-importer'
							) }
							__next40pxDefaultSize
							__nextHasNoMarginBottom
						/>
					</div>
					<table className="ppmd-table">
						<thead>
							<tr>
								<th>
									<CheckboxControl
										checked={
											selected.size ===
											pack.markdowns.length
										}
										indeterminate={
											selected.size > 0 &&
											selected.size <
												pack.markdowns.length
										}
										onChange={ ( on ) =>
											setSelected(
												new Set(
													on
														? pack.markdowns.map(
																( m ) => m.path
														  )
														: []
												)
											)
										}
										label={ __(
											'File',
											'purpleplatypus-markdown-importer'
										) }
										__nextHasNoMarginBottom
									/>
								</th>
								<th>
									{ __(
										'Slug',
										'purpleplatypus-markdown-importer'
									) }
								</th>
								<th>
									{ __(
										'Matches a post or page already imported',
										'purpleplatypus-markdown-importer'
									) }
								</th>
							</tr>
						</thead>
						<tbody>
							{ pack.markdowns.map( ( m ) => {
								const plan = plans[ full( m.path ) ] || {};
								const match = plan.existing;
								return (
									<tr key={ m.path }>
										<td>
											<CheckboxControl
												checked={ selected.has(
													m.path
												) }
												onChange={ ( on ) =>
													toggle( m.path, on )
												}
												label={ full( m.path ) }
												__nextHasNoMarginBottom
											/>
										</td>
										<td>
											{ plan.error ? (
												<span className="ppmd-warn">
													{ plan.error }
												</span>
											) : (
												<code>{ plan.slug }</code>
											) }
										</td>
										<td>
											{ match ? (
												<>
													{ sprintf(
														/* translators: 1: title of a post, 2: its type (post or page), 3: its status */
														__(
															'“%1$s” (%2$s, %3$s)',
															'purpleplatypus-markdown-importer'
														),
														match.title,
														match.type,
														match.status
													) }
													<CheckboxControl
														checked={
															replace[
																m.path
															] !== false
														}
														onChange={ ( on ) =>
															setReplace( {
																...replace,
																[ m.path ]: on,
															} )
														}
														label={ __(
															'Replace its Markdown (unchecked: skip this file)',
															'purpleplatypus-markdown-importer'
														) }
														__nextHasNoMarginBottom
													/>
												</>
											) : (
												__(
													'No, a new draft is created',
													'purpleplatypus-markdown-importer'
												)
											) }
										</td>
									</tr>
								);
							} ) }
						</tbody>
					</table>

					<div className="ppmd-options">
						{ types.length > 1 && (
							<SelectControl
								label={ __(
									'Create new files as',
									'purpleplatypus-markdown-importer'
								) }
								value={ postType }
								options={ types }
								onChange={ changeType }
								__nextHasNoMarginBottom
							/>
						) }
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
					<p className="description">
						{ sprintf(
							/* translators: %d: number of images */
							_n(
								'%d image file was found.',
								'%d image files were found.',
								pack.images.size,
								'purpleplatypus-markdown-importer'
							),
							pack.images.size
						) }
					</p>
					<div className="ppmd-footer">
						<Button variant="tertiary" onClick={ reset }>
							{ __(
								'Start over',
								'purpleplatypus-markdown-importer'
							) }
						</Button>
						<span className="ppmd-spacer" />
						<Button
							variant="primary"
							onClick={ run }
							disabled={ ! chosen.length || busy }
						>
							{ sprintf(
								/* translators: %d: number of files */
								_n(
									'Import %d file',
									'Import %d files',
									chosen.length,
									'purpleplatypus-markdown-importer'
								),
								chosen.length
							) }
						</Button>
					</div>
				</>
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
				<>
					<Notice status="success" isDismissible={ false }>
						{ sprintf(
							/* translators: %d: number of posts */
							_n(
								'%d file was imported.',
								'%d files were imported.',
								report.files.filter(
									( f ) => f.status !== 'skipped'
								).length,
								'purpleplatypus-markdown-importer'
							),
							report.files.filter(
								( f ) => f.status !== 'skipped'
							).length
						) }
					</Notice>
					{ report.failed.length > 0 && (
						<Notice status="error" isDismissible={ false }>
							<strong>
								{ __(
									'These files could not be imported:',
									'purpleplatypus-markdown-importer'
								) }
							</strong>
							<ul>
								{ report.failed.map( ( f ) => (
									<li key={ f.path }>
										<code>{ f.path }</code>: { f.message }
									</li>
								) ) }
							</ul>
						</Notice>
					) }
					<table className="ppmd-table">
						<thead>
							<tr>
								<th>
									{ __(
										'File',
										'purpleplatypus-markdown-importer'
									) }
								</th>
								<th>
									{ __(
										'Post',
										'purpleplatypus-markdown-importer'
									) }
								</th>
								<th>
									{ __(
										'Result',
										'purpleplatypus-markdown-importer'
									) }
								</th>
							</tr>
						</thead>
						<tbody>
							{ report.files.map( ( f ) => {
								const broken = brokenOf( f.id );
								return (
									<tr key={ f.path }>
										<td>
											<code>{ f.path }</code>
										</td>
										<td>
											<a href={ f.edit_url }>
												{ f.title ||
													__(
														'(no title)',
														'purpleplatypus-markdown-importer'
													) }
											</a>
										</td>
										<td>
											{ statusOf( f ) }
											{ broken > 0 && (
												<span className="ppmd-plan-file">
													{ sprintf(
														/* translators: %d: number of links */
														_n(
															'%d link matches no file',
															'%d links match no file',
															broken,
															'purpleplatypus-markdown-importer'
														),
														broken
													) }
												</span>
											) }
										</td>
									</tr>
								);
							} ) }
						</tbody>
					</table>
					<p>
						{ sprintf(
							/* translators: 1: uploaded count, 2: reused count */
							__(
								'Images: %1$d uploaded, %2$d already in the Media Library.',
								'purpleplatypus-markdown-importer'
							),
							report.images.uploaded,
							report.images.reused
						) }
					</p>
					{ report.images.failed.length > 0 && (
						<Notice status="error" isDismissible={ false }>
							<strong>
								{ __(
									'These images could not be imported:',
									'purpleplatypus-markdown-importer'
								) }
							</strong>
							<ul>
								{ report.images.failed.map( ( f ) => (
									<li key={ `${ f.path } ${ f.ref }` }>
										<code>{ f.path }</code>:{ ' ' }
										<code>{ f.ref }</code>: { f.message }
									</li>
								) ) }
							</ul>
						</Notice>
					) }
					{ report.images.missing.length > 0 && (
						<Notice status="warning" isDismissible={ false }>
							<strong>
								{ __(
									'These images were not found:',
									'purpleplatypus-markdown-importer'
								) }
							</strong>
							<ul>
								{ report.images.missing.map( ( f ) => (
									<li key={ `${ f.path } ${ f.ref }` }>
										<code>{ f.path }</code>:{ ' ' }
										<code>{ f.ref }</code>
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

					{ report.posts.some( ( p ) =>
						p.links.some( ( l ) => ! l.resolved )
					) && (
						<>
							<h3>
								{ __(
									'Links that match no file',
									'purpleplatypus-markdown-importer'
								) }
							</h3>
							<p className="description">
								{ __(
									'These links stay as written. Choose a post or page of the site for each, or import the file they point to later: the links are filled in then.',
									'purpleplatypus-markdown-importer'
								) }
							</p>
							{ report.posts.map( ( p ) => (
								<PostLinks key={ p.id } post={ p } />
							) ) }
						</>
					) }

					<div className="ppmd-footer">
						<Button variant="primary" onClick={ reset }>
							{ __(
								'Import more files',
								'purpleplatypus-markdown-importer'
							) }
						</Button>
					</div>
				</>
			) }
		</div>
	);
}
