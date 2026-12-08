/**
 * Revert one change: offers the later changes on the same parts with it
 * (never silently), shows the page now and after reverting, then reverts
 * with the preview's token.
 */
import { Spinner } from '@wordpress/components';
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import Dialog from './Dialog';
import Outcomes, { grouped } from './Outcomes';
import { previewRevert, revertChange } from './api';
import { whenOf } from './format';
import { undoLabel } from './words';

/**
 * Render the dialog.
 *
 * @param {Object}   props                Props.
 * @param {Object}   props.thing          The thing.
 * @param {Object}   props.dot            The change.
 * @param {boolean}  props.includeLater   Start with the later changes included.
 * @param {string}   [props.returnFocus] Id to focus on close when the opener is gone.
 * @param {Function} props.onClose        Close without reverting; ignored while reverting.
 * @param {Function} props.onDone         Called with the result after reverting.
 * @return {Element} The dialog.
 */
export default function RevertDialog( {
	thing,
	dot,
	includeLater,
	returnFocus,
	onClose,
	onDone,
} ) {
	const [ later, setLater ] = useState( includeLater );
	const [ plan, setPlan ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ moved, setMoved ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const [ view, setView ] = useState( 'page' );

	// A revert under way finishes before the dialog may close.
	const close = () => {
		if ( ! busy ) {
			onClose();
		}
	};

	const load = useCallback( () => {
		setPlan( null );
		setError( '' );
		previewRevert( dot.change_id, thing.key, later )
			.then( setPlan )
			.catch( ( e ) => setError( e.message ) );
	}, [ dot.change_id, thing.key, later ] );

	useEffect( load, [ load ] );

	const laterCount = dot.revert?.later_count || 0;
	const firstLater = dot.revert?.later?.[ 0 ];
	const count = plan ? plan.changes.length : 1;
	const comesBack = plan && [ 'back', 'partial' ].includes( plan.outcome );
	const allowed = plan?.can?.revert !== false;

	const submit = ( event ) => {
		event.preventDefault();
		setBusy( true );
		setError( '' );
		revertChange( dot.change_id, thing.key, later, plan.token )
			.then( ( result ) => onDone( result, plan ) )
			.catch( ( e ) => {
				if (
					e.code === 'albert_changes_plan_changed' &&
					e.data?.plan
				) {
					setPlan( e.data.plan );
					setMoved( true );
				} else {
					setError( e.message );
				}
			} )
			.finally( () => setBusy( false ) );
	};

	const labels = { [ thing.key ]: '' };
	const groups = grouped( plan?.parts, labels );
	const rendered = plan?.preview;

	return (
		<Dialog
			titleId="albert-revert-title"
			descId="albert-revert-desc"
			className="albert-dialog--revert"
			title={
				dot.kind === 'revert'
					? __( 'Undo this revert?', 'albert-ai-butler' )
					: __( 'Revert this change?', 'albert-ai-butler' )
			}
			description={ sprintf(
				/* translators: 1: what changed, 2: the thing's name, 3: assistant, 4: when. */
				__( '%1$s on %2$s. %3$s, %4$s.', 'albert-ai-butler' ),
				dot.label,
				thing.label,
				dot.actor?.connection?.client_name ||
					dot.actor?.name ||
					__( 'An assistant', 'albert-ai-butler' ),
				whenOf( dot.at )
			) }
			onClose={ close }
			returnFocus={ returnFocus }
			footer={
				<>
					<span className="albert-revert__footnote">
						{ __(
							'Albert checks afterwards and tells you if anything didn’t come back.',
							'albert-ai-butler'
						) }
					</span>
					<button
						type="button"
						className="button"
						disabled={ busy }
						onClick={ close }
					>
						{ __( 'Cancel', 'albert-ai-butler' ) }
					</button>
					<button
						type="button"
						className="button button-primary"
						disabled={ ! comesBack || ! allowed || busy }
						onClick={ submit }
					>
						{ count > 1
							? sprintf(
									/* translators: %d: number of changes. */
									_n(
										'Revert %d change',
										'Revert %d changes',
										count,
										'albert-ai-butler'
									),
									count
							  )
							: undoLabel( dot ) }
					</button>
				</>
			}
		>
			{ laterCount > 0 && (
				<fieldset className="albert-revert__choice albert-field-fieldset">
					<legend className="albert-revert__legend">
						{ sprintf(
							/* translators: 1: assistant name, 2: when. */
							__(
								'%1$s changed this again at %2$s',
								'albert-ai-butler'
							),
							firstLater?.client_name ||
								__( 'An assistant', 'albert-ai-butler' ),
							firstLater ? whenOf( firstLater.at ) : ''
						) }
					</legend>
					<div className="albert-radio-cards">
						<label className="albert-radio-card">
							<input
								type="radio"
								name="albert-revert-scope"
								checked={ later }
								onChange={ () => setLater( true ) }
							/>
							<span className="albert-radio-card__body">
								<span className="albert-radio-card__title">
									{ _n(
										'This change and the later one',
										'This change and the later ones',
										laterCount,
										'albert-ai-butler'
									) }
								</span>
								<span className="albert-radio-card__description">
									{ __(
										'Everything this change did comes back, including what was changed again later.',
										'albert-ai-butler'
									) }
								</span>
							</span>
						</label>
						<label className="albert-radio-card">
							<input
								type="radio"
								name="albert-revert-scope"
								checked={ ! later }
								onChange={ () => setLater( false ) }
							/>
							<span className="albert-radio-card__body">
								<span className="albert-radio-card__title">
									{ __(
										'Only this change',
										'albert-ai-butler'
									) }
								</span>
								<span className="albert-radio-card__description">
									{ __(
										'What was changed again later stays as it is now.',
										'albert-ai-butler'
									) }
								</span>
							</span>
						</label>
					</div>
				</fieldset>
			) }

			{ moved && (
				<p className="albert-hint albert-hint--warning" role="alert">
					{ __(
						'Something changed since you looked. This is the new preview.',
						'albert-ai-butler'
					) }
				</p>
			) }
			{ error && (
				<p className="albert-hint albert-hint--warning" role="alert">
					{ error }
				</p>
			) }
			{ ! plan && ! error && (
				<p>
					<Spinner />{ ' ' }
					{ __( 'Working out what comes back…', 'albert-ai-butler' ) }
				</p>
			) }

			{ plan && ! allowed && (
				<p className="albert-hint albert-hint--warning">
					{ plan.can.message }
				</p>
			) }

			{ plan && rendered && (
				<ul
					className="albert-revert__views"
					aria-label={ __( 'Show the change', 'albert-ai-butler' ) }
				>
					<li>
						<button
							type="button"
							className="albert-revert__view"
							aria-pressed={ view === 'page' }
							onClick={ () => setView( 'page' ) }
						>
							{ __( 'On the page', 'albert-ai-butler' ) }
						</button>
					</li>
					<li>
						<button
							type="button"
							className="albert-revert__view"
							aria-pressed={ view === 'text' }
							onClick={ () => setView( 'text' ) }
						>
							{ __( 'As text', 'albert-ai-butler' ) }
						</button>
					</li>
				</ul>
			) }

			{ plan && rendered && view === 'page' && (
				<div className="albert-render">
					{ [
						[ 'now', __( 'Now', 'albert-ai-butler' ) ],
						[
							'after',
							__( 'After reverting', 'albert-ai-butler' ),
						],
					].map( ( [ side, caption ] ) => (
						<figure key={ side } className="albert-render__side">
							<figcaption className="albert-render__caption">
								{ caption }
							</figcaption>
							<iframe
								className="albert-render__frame"
								title={ sprintf(
									/* translators: 1: Now or After reverting, 2: page title. */
									__( '%1$s: %2$s', 'albert-ai-butler' ),
									caption,
									rendered[ side ].title
								) }
								sandbox=""
								referrerPolicy="no-referrer"
								srcDoc={ `<!doctype html><html lang="${ escapeHtml(
									window.albertChanges?.siteLanguage || 'en'
								) }"><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="default-src 'none'; img-src https: data:; style-src 'unsafe-inline'"><style>body{font:16px/1.5 system-ui,sans-serif;margin:16px;color:#1e1e1e}img{max-width:100%;height:auto}</style><h1>${ escapeHtml(
									rendered[ side ].title
								) }</h1>${ rendered[ side ].html }` }
							/>
						</figure>
					) ) }
				</div>
			) }

			{ plan && ( ! rendered || view === 'text' ) && (
				<Outcomes
					groups={ groups }
					idBase="albert-revert"
					titles={ {
						/* translators: %d: count. */
						back: __( 'Comes back (%d)', 'albert-ai-butler' ),
						/* translators: %d: count. */
						stays: __( 'Stays as it is (%d)', 'albert-ai-butler' ),
						/* translators: %d: count. */
						cannot: __(
							'Can’t be reverted (%d)',
							'albert-ai-butler'
						),
					} }
				/>
			) }

			{ plan && comesBack && (
				<p className="albert-revert__summary">
					{ __(
						'Only what this change did comes back. Everything else stays as it is now, including people’s edits.',
						'albert-ai-butler'
					) }
				</p>
			) }
		</Dialog>
	);
}

/**
 * Escape text for the preview frame.
 *
 * @param {string} text Text.
 * @return {string} Escaped.
 */
function escapeHtml( text ) {
	return String( text ?? '' ).replace(
		/[&<>"']/g,
		( c ) => `&#${ c.charCodeAt( 0 ) };`
	);
}
