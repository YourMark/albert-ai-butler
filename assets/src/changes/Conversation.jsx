/**
 * A conversation in a fly-in: every change one chat made, newest first,
 * with how many can be reverted, and "Revert this conversation".
 */
import { Spinner } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import FlyInShell from '../shared/FlyInShell';
import Badge from './Badge';
import Dialog from './Dialog';
import Outcomes, { grouped } from './Outcomes';
import {
	fetchConversation,
	previewConversation,
	revertConversation,
} from './api';
import { timeOf, whenOf } from './format';
import { byline, stateBadge, thingType } from './words';

/**
 * The badge for one line's outcome.
 *
 * @param {Object} line A conversation line.
 * @return {Object|null} The badge.
 */
function lineBadge( line ) {
	const state = {
		back: 'revertable',
		stays: 'stays',
		cannot: 'cannot',
	}[ line.outcome ];
	return stateBadge( { state, reason: line.reason } );
}

/**
 * The coverage sentence and its breakdown by reason.
 *
 * @param {Object} props      Props.
 * @param {Object} props.data The conversation.
 * @return {Element} The section.
 */
function Coverage( { data } ) {
	const { coverage } = data;
	const reasons = new Map();
	data.changes
		.filter( ( line ) => line.outcome !== 'back' && line.message )
		.forEach( ( line ) => {
			const key = `${ line.outcome }|${ line.message }`;
			reasons.set( key, ( reasons.get( key ) || 0 ) + 1 );
		} );

	return (
		<section className="albert-coverage" aria-labelledby="albert-coverage">
			<p className="albert-coverage__headline" id="albert-coverage">
				{ sprintf(
					/* translators: 1: changes that can be reverted, 2: all changes. */
					_n(
						'%1$d of %2$d change can be reverted',
						'%1$d of %2$d changes can be reverted',
						coverage.total,
						'albert-ai-butler'
					),
					coverage.back,
					coverage.total
				) }
			</p>
			{ reasons.size > 0 && (
				<ul className="albert-coverage__breakdown">
					{ [ ...reasons ].map( ( [ key, count ] ) => {
						const [ outcome, message ] = key.split( '|' );
						return (
							<li key={ key }>
								{ sprintf(
									outcome === 'cannot'
										? /* translators: 1: count, 2: reason. */
										  _n(
												'%1$d can’t be reverted: %2$s',
												'%1$d can’t be reverted: %2$s',
												count,
												'albert-ai-butler'
										  )
										: /* translators: 1: count, 2: reason. */
										  _n(
												'%1$d stays: %2$s',
												'%1$d stay: %2$s',
												count,
												'albert-ai-butler'
										  ),
									count,
									message
								) }
							</li>
						);
					} ) }
				</ul>
			) }
		</section>
	);
}

/**
 * Confirm reverting the whole conversation: what will be reverted and what
 * stays, newest first, and that this is not a site backup.
 *
 * @param {Object}   props         Props.
 * @param {Object}   props.data    The conversation.
 * @param {Function} props.onClose Close.
 * @param {Function} props.onDone  Called with the result.
 * @return {Element} The dialog.
 */
function RevertConversationDialog( { data, onClose, onDone } ) {
	const [ plan, setPlan ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );

	useEffect( () => {
		previewConversation( data.change_id )
			.then( setPlan )
			.catch( ( e ) => setError( e.message ) );
	}, [ data.change_id ] );

	const labels = Object.fromEntries(
		data.changes
			.filter( ( line ) => line.thing )
			.map( ( line ) => [ line.thing.key, line.thing.label ] )
	);
	const groups = grouped( plan?.parts, labels );
	const backChanges = new Set(
		( plan?.parts || [] )
			.filter( ( p ) => p.outcome === 'back' )
			.map( ( p ) => p.change_id )
	).size;

	const submit = () => {
		setBusy( true );
		revertConversation( data.change_id, plan.token )
			.then( ( result ) => onDone( result, labels ) )
			.catch( ( e ) => {
				if (
					e.code === 'albert_changes_plan_changed' &&
					e.data?.plan
				) {
					setPlan( e.data.plan );
					setError(
						__(
							'Something changed since you looked. This is the new preview.',
							'albert-ai-butler'
						)
					);
				} else {
					setError( e.message );
				}
			} )
			.finally( () => setBusy( false ) );
	};

	return (
		<Dialog
			titleId="albert-rc-title"
			descId="albert-rc-desc"
			className="albert-dialog--wide"
			title={ __( 'Revert this conversation?', 'albert-ai-butler' ) }
			description={ sprintf(
				/* translators: 1: the connection, 2: from, 3: until. */
				__( '%1$s, %2$s to %3$s. Newest first.', 'albert-ai-butler' ),
				byline( data.actor ),
				whenOf( data.from ),
				timeOf( data.to )
			) }
			onClose={ onClose }
			footer={
				<>
					<button
						type="button"
						className="button"
						onClick={ onClose }
					>
						{ __( 'Cancel', 'albert-ai-butler' ) }
					</button>
					<button
						type="button"
						className="button button-primary"
						disabled={
							! plan ||
							backChanges === 0 ||
							plan.can?.revert === false ||
							busy
						}
						onClick={ submit }
					>
						{ sprintf(
							/* translators: %d: number of changes. */
							_n(
								'Revert %d change',
								'Revert %d changes',
								backChanges,
								'albert-ai-butler'
							),
							backChanges
						) }
					</button>
				</>
			}
		>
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
			{ plan?.can?.revert === false && (
				<p className="albert-hint albert-hint--warning">
					{ plan.can.message }
				</p>
			) }
			{ plan && (
				<Outcomes
					groups={ {
						...groups,
						stays: [ ...groups.stays, ...groups.cannot ],
					} }
					idBase="albert-rc"
					titles={ {
						/* translators: %d: count. */
						back: __( 'Will be reverted (%d)', 'albert-ai-butler' ),
						/* translators: %d: count. */
						stays: __( 'Stays as it is (%d)', 'albert-ai-butler' ),
					} }
				/>
			) }
			<p className="albert-revert__summary">
				{ __(
					'This takes out what the assistant changed in this conversation. It is not a site backup: people’s edits, other plugins and store orders stay as they are.',
					'albert-ai-butler'
				) }
			</p>
		</Dialog>
	);
}

/**
 * Render the fly-in.
 *
 * @param {Object}   props          Props.
 * @param {number}   props.changeId Any change of the conversation.
 * @param {Function} props.onClose  Close.
 * @param {Function} props.onDone   Called with a revert's result and thing names.
 * @return {Element} The fly-in.
 */
export default function Conversation( { changeId, onClose, onDone } ) {
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ confirming, setConfirming ] = useState( false );

	useEffect( () => {
		fetchConversation( changeId )
			.then( setData )
			.catch( ( e ) => setError( e.message ) );
	}, [ changeId ] );

	const client =
		data?.actor?.connection?.client_name ||
		__( 'an assistant', 'albert-ai-butler' );
	const others = data ? data.coverage.total - data.coverage.back : 0;

	return (
		<>
			<FlyInShell
				titleId="albert-convo-title"
				onRequestClose={ onClose }
				heading={
					<>
						<h2
							id="albert-convo-title"
							className="albert-flyin__title"
						>
							{ sprintf(
								/* translators: %s: assistant name. */
								__(
									'Conversation with %s',
									'albert-ai-butler'
								),
								client
							) }
						</h2>
						{ data && (
							<span className="albert-flyin__category">
								<span className="albert-flyin__category-label">
									{ __( 'Connection', 'albert-ai-butler' ) }
								</span>
								<span className="albert-flyin__category-value">
									{ byline( data.actor ) }
								</span>
							</span>
						) }
					</>
				}
				footer={
					data && (
						<>
							<span className="albert-revert__footnote">
								{ others > 0
									? sprintf(
											/* translators: 1: changes reverted, 2: changes that stay. */
											_n(
												'Reverts the %1$d that can be. The other %2$d stays as it is.',
												'Reverts the %1$d that can be. The other %2$d stay as they are.',
												others,
												'albert-ai-butler'
											),
											data.coverage.back,
											others
									  )
									: '' }
							</span>
							<button
								type="button"
								className="button button-primary"
								disabled={
									data.coverage.back === 0 ||
									data.can?.revert === false
								}
								onClick={ () => setConfirming( true ) }
							>
								{ __(
									'Revert this conversation',
									'albert-ai-butler'
								) }
							</button>
						</>
					)
				}
			>
				{ error && (
					<p className="albert-hint albert-hint--warning">
						{ error }
					</p>
				) }
				{ ! data && ! error && (
					<p>
						<Spinner />{ ' ' }
						{ __(
							'Loading the conversation…',
							'albert-ai-butler'
						) }
					</p>
				) }
				{ data && <Coverage data={ data } /> }
				{ data && (
					<section className="albert-flyin__section">
						<div className="albert-flyin__section-head">
							<h3 className="albert-flyin__section-title">
								{ sprintf(
									/* translators: 1: from, 2: until. */
									__(
										'%1$s to %2$s, newest first',
										'albert-ai-butler'
									),
									whenOf( data.from ),
									timeOf( data.to )
								) }
							</h3>
						</div>
						<ol className="albert-convo">
							{ data.changes.map( ( line ) => (
								<li
									key={ `${ line.change_id }-${ line.thing?.key }` }
									className="albert-convo__item"
								>
									<p className="albert-convo__thing">
										{ line.thing
											? `${ line.thing.label } · ${
													thingType( line.thing )
														.label
											  } · `
											: '' }
										<time dateTime={ line.at }>
											{ timeOf( line.at ) }
										</time>
									</p>
									<p className="albert-change__title">
										{ line.label }
									</p>
									<p className="albert-change__status">
										<Badge badge={ lineBadge( line ) } />
										{ line.outcome !== 'back' &&
											line.message && (
												<span>{ line.message }</span>
											) }
									</p>
									{ line.emails > 0 && (
										<p className="albert-change__emails">
											<span
												className="dashicons dashicons-email-alt"
												aria-hidden="true"
											/>{ ' ' }
											{ sprintf(
												/* translators: %d: number of emails. */
												_n(
													'%d email was sent during this change. Reverting doesn’t take an email back.',
													'%d emails were sent during this change. Reverting doesn’t take an email back.',
													line.emails,
													'albert-ai-butler'
												),
												line.emails
											) }
										</p>
									) }
								</li>
							) ) }
						</ol>
					</section>
				) }
			</FlyInShell>
			{ confirming && data && (
				<RevertConversationDialog
					data={ data }
					onClose={ () => setConfirming( false ) }
					onDone={ ( result, labels ) => {
						setConfirming( false );
						onDone( result, labels );
					} }
				/>
			) }
		</>
	);
}
