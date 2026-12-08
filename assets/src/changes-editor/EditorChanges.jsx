/**
 * The Changes sidebar's content: this post's history with the screen's dots,
 * diffs and Revert, pointing at the block a change touched, and saving the
 * person's own edits before anything is reverted.
 */
import { Spinner } from '@wordpress/components';
import {
	Fragment,
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import Conversation from '../changes/Conversation';
import Dialog from '../changes/Dialog';
import History from '../changes/History';
import ResultDialog, { needsDialog } from '../changes/ResultDialog';
import RevertDialog from '../changes/RevertDialog';
import { fetchHistory, request } from '../changes/api';
import {
	API_VERSION,
	capabilities as resolveCapabilities,
	footerNodes,
} from '../changes/seams';
import { revertedMessage } from '../changes/words';

const settings = window.albertChanges || {};

export const INTRO_ID = 'albert-editor-changes-intro';

/**
 * The first block line of a dot that the editor can find.
 *
 * @param {Object}   dot    The dot.
 * @param {Function} lookup The bridge's `blockFor`.
 * @return {string|null} The block's client id.
 */
function touchedBlock( dot, lookup ) {
	for ( const line of dot.diff || [] ) {
		const clientId = line.block ? lookup( line.block ) : null;
		if ( clientId ) {
			return clientId;
		}
	}
	return null;
}

/**
 * Ask to save the person's own edits before a revert reads the post.
 *
 * @param {Object}   props          Props.
 * @param {Function} props.onSave   Save, then go on to the revert.
 * @param {Function} props.onCancel Close without saving.
 * @param {string}   props.action   The save button's label.
 * @return {Element} The dialog.
 */
function SaveFirstDialog( { onSave, onCancel, action } ) {
	const [ busy, setBusy ] = useState( false );
	const [ failed, setFailed ] = useState( false );

	const save = () => {
		setBusy( true );
		setFailed( false );
		onSave()
			.then( ( saved ) => {
				if ( ! saved ) {
					setFailed( true );
					setBusy( false );
				}
			} )
			.catch( () => {
				setFailed( true );
				setBusy( false );
			} );
	};

	return (
		<Dialog
			titleId="albert-save-first-title"
			descId="albert-save-first-desc"
			title={ __( 'Save your edits first?', 'albert-ai-butler' ) }
			description={ __(
				'Some of your edits are not saved yet.',
				'albert-ai-butler'
			) }
			onClose={ () => ! busy && onCancel() }
			returnFocus={ INTRO_ID }
			footer={
				<>
					<button
						type="button"
						className="button"
						disabled={ busy }
						onClick={ onCancel }
					>
						{ __( 'Cancel', 'albert-ai-butler' ) }
					</button>
					<button
						type="button"
						className="button button-primary"
						disabled={ busy }
						onClick={ save }
					>
						{ busy
							? __( 'Saving…', 'albert-ai-butler' )
							: action }
					</button>
				</>
			}
		>
			<p>
				{ __(
					'Albert saves them first, so nothing you typed is lost. Then you see what reverting would do, before anything is reverted.',
					'albert-ai-butler'
				) }
			</p>
			{ failed && (
				<p className="albert-hint albert-hint--warning" role="alert">
					{ __(
						'Your edits could not be saved, so nothing was reverted. Wait for any upload to finish and try again, or save the post yourself first.',
						'albert-ai-butler'
					) }
				</p>
			) }
		</Dialog>
	);
}

/**
 * Render the panel.
 *
 * @param {Object} props        Props.
 * @param {Object} props.editor The editor bridge ({@see useEditorBridge}).
 * @return {Element} The panel.
 */
export default function EditorChanges( { editor } ) {
	const key = `post:${ editor.postId }`;
	const [ history, setHistory ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ pointed, setPointed ] = useState( null );
	const [ saveFirst, setSaveFirst ] = useState( null );
	const [ reverting, setReverting ] = useState( null );
	const [ result, setResult ] = useState( null );
	const [ conversation, setConversation ] = useState( null );
	const [ notice, setNotice ] = useState( null );
	const [ loadingMore, setLoadingMore ] = useState( false );

	const load = useCallback(
		() =>
			fetchHistory( key )
				.then( ( data ) => {
					setHistory( data );
					setError( '' );
					return data;
				} )
				.catch( ( e ) => {
					if ( e.code === 'albert_changes_not_found' ) {
						setHistory( { dots: [], empty: true } );
						return null;
					}
					setError( e.message );
					return null;
				} ),
		[ key ]
	);

	useEffect( () => {
		load();
	}, [ load ] );

	// A save of the post can add a person's edit to the history.
	const wasSaving = useRef( editor.isSaving );
	useEffect( () => {
		if ( wasSaving.current && ! editor.isSaving ) {
			load();
		}
		wasSaving.current = editor.isSaving;
	}, [ editor.isSaving, load ] );

	// The highlight never outlives the sidebar.
	useEffect( () => () => editor.highlight( null ), [ editor.highlight ] );

	const loadEarlier = () => {
		if ( ! history?.next_before_id || loadingMore ) {
			return;
		}
		setLoadingMore( true );
		fetchHistory( key, history.next_before_id )
			.then( ( data ) =>
				setHistory( ( current ) => {
					const seen = new Set( current.dots.map( ( d ) => d.id ) );
					return {
						...current,
						dots: [
							...current.dots,
							...data.dots.filter( ( d ) => ! seen.has( d.id ) ),
						],
						next_before_id: data.next_before_id,
					};
				} )
			)
			.catch( ( e ) => setError( e.message ) )
			.finally( () => setLoadingMore( false ) );
	};

	const notify = useCallback( ( message, type = 'info' ) => {
		// The live region below announces it.
		setNotice( { message, type } );
	}, [] );

	const caps = useMemo(
		() => resolveCapabilities( history?.capabilities ),
		[ history ]
	);
	const retention = history?.retention || { days: 0 };
	const thing = useMemo(
		() =>
			history?.thing || {
				key,
				type: 'post',
				subtype: editor.postType,
				label: editor.title,
			},
		[ history, key, editor.postType, editor.title ]
	);

	const baseCtx = useMemo(
		() => ( {
			apiVersion: API_VERSION,
			surface: 'editor',
			capabilities: caps,
			retention,
			api: { request, notify },
			i18n: { __ },
		} ),
		[ caps, retention, notify ]
	);

	const ctxFor = ( dot ) => ( {
		...baseCtx,
		thing,
		dot,
		history: { dots: history?.dots || [], reload: load },
		api: {
			...baseCtx.api,
			openRevert: ( dotId, { includeLater = false } = {} ) => {
				const target = history?.dots.find( ( d ) => d.id === dotId );
				if ( ! target ) {
					return;
				}
				if ( editor.isDirty() ) {
					setSaveFirst( { dotId, includeLater } );
				} else {
					setReverting( { dot: target, includeLater } );
				}
			},
		},
	} );

	// The conversation's revert reloads the canvas too, so it waits for a save as well.
	const openConversation = ( changeId ) => {
		if ( editor.isDirty() ) {
			setSaveFirst( { conversation: changeId } );
		} else {
			setConversation( changeId );
		}
	};

	const saveThenRevert = async () => {
		const saved = await editor.save();
		if ( ! saved ) {
			return false;
		}
		if ( saveFirst.conversation ) {
			setConversation( saveFirst.conversation );
			setSaveFirst( null );
			return true;
		}
		const fresh = await load();
		const target =
			fresh?.dots.find( ( d ) => d.id === saveFirst.dotId ) ||
			history.dots.find( ( d ) => d.id === saveFirst.dotId );
		const { includeLater } = saveFirst;
		setSaveFirst( null );
		if ( ! target ) {
			notify(
				__(
					'Your edits are saved, but the change could not be loaded again, so nothing was reverted. Try reverting it once more.',
					'albert-ai-butler'
				),
				'warning'
			);
			return true;
		}
		setReverting( { dot: target, includeLater } );
		return true;
	};

	const afterRevert = async ( outcome, labels ) => {
		setReverting( null );
		setConversation( null );
		let reloaded = ! editor.isDirty();
		try {
			if ( reloaded ) {
				await editor.reload();
			}
		} catch {
			reloaded = false;
		}
		editor.highlight( null );
		setPointed( null );
		load();
		const stale = __(
			'Reverted, but the editor could not load the reverted content. Reload the page to see it before you edit.',
			'albert-ai-butler'
		);
		if ( needsDialog( outcome ) ) {
			setResult( { result: outcome, labels } );
			if ( ! reloaded ) {
				notify( stale, 'warning' );
			}
		} else if ( reloaded ) {
			notify( revertedMessage( outcome ), 'success' );
		} else {
			notify( stale, 'warning' );
		}
	};

	const onPoint = ( dot, how ) => {
		const clientId = dot ? touchedBlock( dot, editor.blockFor ) : null;
		editor.highlight( clientId );
		setPointed( clientId ? dot.id : null );
		if ( clientId && how === 'focus' ) {
			editor.scrollTo( clientId );
		}
	};

	const extra = ( dot ) => {
		const clientId = touchedBlock( dot, editor.blockFor );
		if ( ! clientId ) {
			return null;
		}
		return (
			<p className="albert-editor-changes__show">
				<button
					type="button"
					className="button-link"
					onClick={ () => editor.show( clientId ) }
				>
					{ __( 'Show on the page', 'albert-ai-butler' ) }
				</button>
			</p>
		);
	};

	const typeLabel = (
		settings.types?.post?.[ editor.postType ]?.label ||
		__( 'Post', 'albert-ai-butler' )
	).toLowerCase();
	const footer = history?.dots.length ? footerNodes( baseCtx ) : [];

	return (
		<div className="albert-editor-changes">
			<p
				className="albert-editor-changes__intro"
				id={ INTRO_ID }
				tabIndex={ -1 }
			>
				{ sprintf(
					/* translators: %s: post type name, lowercase, such as "page". */
					__(
						'What assistants changed on this %s. Point at a change, or tab to it, to see its block on the page.',
						'albert-ai-butler'
					),
					typeLabel
				) }
			</p>

			<div aria-live="polite">
				{ notice && (
					<div
						className={ `albert-hint albert-hint--${
							notice.type === 'success' ? 'info' : 'warning'
						} albert-editor-changes__notice` }
					>
						<span
							className={ `dashicons dashicons-${
								notice.type === 'success' ? 'yes' : 'warning'
							}` }
							aria-hidden="true"
						/>
						<p>{ notice.message }</p>
					</div>
				) }
			</div>

			{ error && (
				<p className="albert-hint albert-hint--warning" role="alert">
					{ error }
				</p>
			) }

			{ ! history && ! error && (
				<p>
					<Spinner />{ ' ' }
					{ __( 'Loading its history…', 'albert-ai-butler' ) }
				</p>
			) }

			{ history?.empty && (
				<p className="albert-editor-changes__empty">
					{ sprintf(
						/* translators: %s: post type name, lowercase, such as "page". */
						__(
							'No assistant has changed this %s through Albert recently. When one does, the change shows here and you can revert it.',
							'albert-ai-butler'
						),
						typeLabel
					) }
				</p>
			) }

			{ history?.dots.length > 0 && (
				<History
					thing={ thing }
					dots={ history.dots }
					ctxFor={ ctxFor }
					onConversation={ openConversation }
					selectedId={ pointed }
					onPoint={ onPoint }
					extra={ extra }
					compact
				/>
			) }

			{ history?.next_before_id && (
				<p className="albert-editor-changes__earlier">
					<button
						type="button"
						className="button"
						disabled={ loadingMore }
						onClick={ loadEarlier }
					>
						{ __( 'Show earlier changes', 'albert-ai-butler' ) }
					</button>
				</p>
			) }

			<footer className="albert-editor-changes__footer">
				<p>
					{ __(
						'If you have edits that are not saved, Albert asks to save them before reverting, so nothing you typed is lost.',
						'albert-ai-butler'
					) }{ ' ' }
					{ settings.changesUrl && (
						<a href={ settings.changesUrl }>
							{ __(
								'All changes on this site',
								'albert-ai-butler'
							) }
						</a>
					) }
				</p>
				{ footer.map( ( node ) => (
					<Fragment key={ node.id }>
						{ node.render( baseCtx ) }
					</Fragment>
				) ) }
			</footer>

			{ saveFirst && (
				<SaveFirstDialog
					onSave={ saveThenRevert }
					onCancel={ () => setSaveFirst( null ) }
					action={
						saveFirst.conversation
							? __( 'Save and continue', 'albert-ai-butler' )
							: __( 'Save and revert', 'albert-ai-butler' )
					}
				/>
			) }

			{ reverting && (
				<RevertDialog
					thing={ thing }
					dot={ reverting.dot }
					includeLater={ reverting.includeLater }
					returnFocus={ INTRO_ID }
					onClose={ () => setReverting( null ) }
					onDone={ ( outcome ) =>
						afterRevert( outcome, { [ thing.key ]: '' } )
					}
				/>
			) }

			{ conversation && (
				<Conversation
					changeId={ conversation }
					onClose={ () => setConversation( null ) }
					onDone={ afterRevert }
				/>
			) }

			{ result && (
				<ResultDialog
					result={ result.result }
					labels={ result.labels }
					returnFocus={ INTRO_ID }
					onClose={ () => setResult( null ) }
				/>
			) }
		</div>
	);
}
