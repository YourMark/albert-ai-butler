/**
 * One row per changed thing: a disclosure button with its type, name and
 * summary; open, its history.
 */
import { Spinner } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import Badge from './Badge';
import History from './History';
import { timeOf } from './format';
import { stateBadge, thingSummary, thingType, TRASH_BADGE } from './words';

/**
 * Id of a row's disclosure button, where focus goes back after a dialog.
 *
 * @param {string} key Thing key.
 * @return {string} The id.
 */
export function toggleId( key ) {
	return `albert-toggle-${ key.replace( /[^a-z0-9-]/gi, '-' ) }`;
}

/**
 * The badge a collapsed row carries, when its state is not the usual one.
 *
 * @param {Object} thing The thing.
 * @return {Object|null} The badge.
 */
function rowBadge( thing ) {
	if ( thing.status === 'trash' ) {
		return TRASH_BADGE;
	}
	const state = thing.latest?.revert?.state;
	return state === 'cannot' || state === 'reverted'
		? stateBadge( thing.latest.revert )
		: null;
}

/**
 * Render the row.
 *
 * @param {Object}   props                Props.
 * @param {Object}   props.thing          The thing row.
 * @param {boolean}  props.open           Whether its history shows.
 * @param {Function} props.onToggle       Open or close it.
 * @param {Object}   [props.history]      Loaded history, `{ dots }`, or an `error`.
 * @param {Function} props.ctxFor         Seam context for a dot.
 * @param {Function} props.onConversation Open a conversation.
 * @param {Function} props.onEarlier      Load the next page of its history.
 * @return {Element} The row.
 */
export default function ThingRow( {
	thing,
	open,
	onToggle,
	history,
	ctxFor,
	onConversation,
	onEarlier,
} ) {
	const type = thingType( thing );
	const panelId = `albert-thing-${ thing.key.replace(
		/[^a-z0-9-]/gi,
		'-'
	) }`;
	const typeWord = thing.type === 'post' ? type.label.toLowerCase() : '';

	return (
		<li className="albert-thing">
			<h3 className="albert-thing__heading">
				<button
					type="button"
					id={ toggleId( thing.key ) }
					className="albert-thing__toggle"
					aria-expanded={ open }
					aria-controls={ panelId }
					onClick={ onToggle }
				>
					<span className="albert-thing__icon">
						<span
							className={ `dashicons dashicons-${ type.icon }` }
							aria-hidden="true"
						/>
					</span>
					<span className="albert-thing__text">
						<span className="albert-thing__title-row">
							<span className="albert-thing__name">
								{ thing.label }
							</span>
							<span className="albert-thing__type">
								{ type.label }
							</span>
							<Badge badge={ rowBadge( thing ) } />
						</span>
						<span className="albert-thing__summary">
							{ thingSummary( thing ) }
						</span>
					</span>
					<time
						className="albert-thing__time"
						dateTime={ thing.latest_at }
					>
						{ timeOf( thing.latest_at ) }
					</time>
					<span className="albert-thing__chevron">
						<span
							className="dashicons dashicons-arrow-down-alt2"
							aria-hidden="true"
						/>
					</span>
				</button>
			</h3>
			<div
				className="albert-thing__panel"
				id={ panelId }
				hidden={ ! open }
			>
				{ open && ( ! history || history.loading ) && (
					<p className="albert-thing__loading">
						<Spinner />{ ' ' }
						{ __( 'Loading its history…', 'albert-ai-butler' ) }
					</p>
				) }
				{ open && history?.error && (
					<p className="albert-hint albert-hint--warning" role="alert">
						{ history.error }
					</p>
				) }
				{ open && history?.dots && (
					<History
						thing={ thing }
						dots={ history.dots }
						ctxFor={ ( dot ) => ctxFor( dot, thing, history ) }
						onConversation={ onConversation }
					/>
				) }
				{ open && history?.next_before_id && (
					<p className="albert-thing__earlier">
						<button
							type="button"
							className="button"
							disabled={ !! history.loadingMore }
							onClick={ onEarlier }
						>
							{ __( 'Show earlier changes', 'albert-ai-butler' ) }
						</button>
					</p>
				) }
				{ ( thing.links?.edit || thing.links?.view ) && (
					<p className="albert-thing__panel-foot">
						{ thing.links.edit && (
							<a href={ thing.links.edit }>
								{ typeWord
									? /* translators: %s: post type name, lowercase. */
									  sprintf(
											__( 'Edit %s', 'albert-ai-butler' ),
											typeWord
									  )
									: __( 'Edit', 'albert-ai-butler' ) }
							</a>
						) }
						{ thing.links.view && (
							<a href={ thing.links.view }>
								{ typeWord
									? /* translators: %s: post type name, lowercase. */
									  sprintf(
											__( 'View %s', 'albert-ai-butler' ),
											typeWord
									  )
									: __( 'View', 'albert-ai-butler' ) }
							</a>
						) }
					</p>
				) }
			</div>
		</li>
	);
}

/**
 * A call Albert could not record, as a row of its own.
 *
 * @param {Object} props      Props.
 * @param {Object} props.line A `not_recorded` row.
 * @return {Element} The row.
 */
export function NotRecordedRow( { line } ) {
	return (
		<li className="albert-thing albert-thing--unrecorded">
			<article className="albert-thing__static">
				<span className="albert-thing__icon">
					<span
						className="dashicons dashicons-warning"
						aria-hidden="true"
					/>
				</span>
				<span className="albert-thing__text">
					<span className="albert-thing__title-row">
						<span className="albert-thing__name">
							{ line.what || line.ability }
						</span>
						<Badge
							badge={ {
								icon: 'warning',
								label: __( 'Not recorded', 'albert-ai-butler' ),
								tone: 'warning',
							} }
						/>
					</span>
					<span className="albert-thing__summary">
						{ [ line.actor?.connection?.client_name, line.message ]
							.filter( Boolean )
							.join( ' · ' ) }
					</span>
				</span>
				<time className="albert-thing__time" dateTime={ line.at }>
					{ timeOf( line.at ) }
				</time>
			</article>
		</li>
	);
}
