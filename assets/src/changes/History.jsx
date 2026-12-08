/**
 * One thing's history: a line with a dot per change, newest first. Dots
 * differ in shape as well as fill: an assistant's change, a person's edit
 * (hollow), a change nobody can name (dashed), a revert (square).
 */
import { Fragment } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import Badge from './Badge';
import Diff from './Diff';
import { dotActions } from './seams';
import { dayLabel, dayOf, timeOf, whenOf } from './format';
import { byline, stateBadge } from './words';

const settings = window.albertChanges || {};

/**
 * The status line under a change: its badge and why, in words.
 *
 * @param {Object} props     Props.
 * @param {Object} props.dot The dot.
 * @param {string} props.id  Id for the reason, so a disabled button can point at it.
 * @return {Element|null} The line.
 */
function Status( { dot, id } ) {
	const revert = dot.revert || {};
	const badge = stateBadge( revert );
	if ( ! badge ) {
		return null;
	}

	let why = revert.message || '';
	if ( revert.state === 'revertable' && revert.later_count > 0 ) {
		const first = revert.later[ 0 ];
		why = sprintf(
			/* translators: 1: assistant name, 2: time, 3: number of later changes. */
			_n(
				'%1$s changed this again at %2$s. Reverting offers that change too.',
				'%1$s changed this again, last at %2$s. Reverting offers those %3$d changes too.',
				revert.later_count,
				'albert-ai-butler'
			),
			first?.client_name || __( 'An assistant', 'albert-ai-butler' ),
			first ? whenOf( first.at ) : '',
			revert.later_count
		);
	}
	if ( revert.state === 'reverted' && revert.reverted_by ) {
		why = sprintf(
			/* translators: 1: user name, 2: when. */
			__( 'Reverted by %1$s, %2$s.', 'albert-ai-butler' ),
			revert.reverted_by.name || __( 'someone', 'albert-ai-butler' ),
			whenOf( revert.reverted_by.at )
		);
	}

	return (
		<p className="albert-change__status" id={ id }>
			<Badge badge={ badge } />
			{ why && <span>{ why }</span> }
		</p>
	);
}

/**
 * The actions add-ons and Albert put on a dot.
 *
 * @param {Object} props          Props.
 * @param {Object} props.ctx      Seam context.
 * @param {string} props.reasonId Id of the status line.
 * @return {Element|null} The actions.
 */
function Actions( { ctx, reasonId } ) {
	const actions = dotActions( ctx );
	if ( actions.length === 0 ) {
		return null;
	}
	return (
		<div className="albert-change__actions">
			{ actions.map( ( action ) =>
				action.render ? (
					<Fragment key={ action.id }>
						{ action.render( ctx ) }
					</Fragment>
				) : (
					<button
						key={ action.id }
						type="button"
						className={ `button${
							action.variant === 'primary'
								? ' button-primary'
								: ''
						}` }
						disabled={ !! action.disabled }
						aria-describedby={
							action.disabled ? reasonId : undefined
						}
						onClick={ () => action.onClick?.( ctx ) }
					>
						{ action.label }
					</button>
				)
			) }
		</div>
	);
}

/**
 * Who and what made an assistant's change, and with which ability.
 *
 * @param {Object} props     Props.
 * @param {Object} props.dot The dot.
 * @return {Element} The byline.
 */
function Byline( { dot } ) {
	const who = byline( dot.actor );
	return (
		<p className="albert-change__byline">
			{ who }
			{ dot.ability && (
				<>
					{ who ? ' · ' : '' }
					<code className="albert-change__ability">
						{ dot.ability }
					</code>
				</>
			) }
		</p>
	);
}

/**
 * The title of a dot, by kind.
 *
 * @param {Object} dot The dot.
 * @return {Element|string} The title.
 */
function title( dot ) {
	if ( dot.kind === 'person' ) {
		return dot.actor?.name
			? /* translators: %s: user name. */
			  sprintf(
					__( '%s edited this', 'albert-ai-butler' ),
					dot.actor.name
			  )
			: __( 'Someone edited this', 'albert-ai-butler' );
	}
	if ( dot.kind === 'gap' ) {
		return (
			<>
				{ dot.label }.{ ' ' }
				{ sprintf(
					/* translators: 1: from when, 2: until when. */
					__(
						'Between %1$s and %2$s. No revision says who.',
						'albert-ai-butler'
					),
					whenOf( dot.between?.from || dot.at ),
					whenOf( dot.between?.to || dot.until || dot.at )
				) }
			</>
		);
	}
	if ( dot.kind === 'revert' ) {
		const name = dot.actor?.name || dot.actor?.authorised_by?.name;
		return name
			? /* translators: 1: user name, 2: what was reverted. */
			  sprintf(
					__( '%1$s reverted: %2$s', 'albert-ai-butler' ),
					name,
					dot.label
			  )
			: /* translators: %s: what was reverted. */
			  sprintf( __( 'Reverted: %s', 'albert-ai-butler' ), dot.label );
	}
	return dot.label;
}

/**
 * One dot.
 *
 * @param {Object}   props                Props.
 * @param {Object}   props.dot            The dot.
 * @param {Object}   props.ctx            Seam context for this dot.
 * @param {Function} props.onConversation Open the dot's conversation.
 * @param {boolean}  props.selected       Whether it is the one pointed at.
 * @param {Function} [props.onPoint]      Called with `( dot, how )` on hover or focus, `( null )` on leaving.
 * @param {Function} [props.extra]        More to show under the dot, by the surface.
 * @return {Element} The item.
 */
function Dot( { dot, ctx, onConversation, selected, onPoint, extra } ) {
	const reasonId = `albert-why-${ dot.id.replace( /[^a-z0-9-]/gi, '-' ) }`;
	const isChange = dot.kind === 'assistant' || dot.kind === 'revert';
	const note = dot.note;
	const client = dot.actor?.connection?.client_name;
	const after =
		dot.revert?.state === 'reverted'
			? sprintf(
					/* translators: %s: assistant name. */
					__( '%s’s version, now reverted', 'albert-ai-butler' ),
					client || __( 'The assistant', 'albert-ai-butler' )
			  )
			: undefined;

	const point = onPoint
		? {
				onMouseEnter: () => onPoint( dot, 'hover' ),
				onMouseLeave: () => onPoint( null ),
				onFocus: () => onPoint( dot, 'focus' ),
				onBlur: ( event ) =>
					! event.currentTarget.contains( event.relatedTarget ) &&
					onPoint( null ),
		  }
		: {};

	return (
		<li
			className={ `albert-history__item albert-history__item--${
				dot.kind
			}${ selected ? ' albert-history__item--selected' : '' }` }
			{ ...point }
		>
			<time className="albert-history__time" dateTime={ dot.at }>
				{ timeOf( dot.at ) }
			</time>
			<span className="albert-history__dot" aria-hidden="true" />
			<div className="albert-history__body">
				<p className="albert-change__title">{ title( dot ) }</p>
				{ isChange && <Byline dot={ dot } /> }
				{ isChange && <Status dot={ dot } id={ reasonId } /> }
				{ ( dot.diff || [] ).map( ( line ) => (
					<Diff key={ line.key } line={ line } after={ after } />
				) ) }
				{ note && (
					<figure className="albert-change__note">
						<figcaption className="albert-change__note-label">
							{ sprintf(
								/* translators: %s: the assistant's self-reported name. */
								__( '%s’s note', 'albert-ai-butler' ),
								client || __( 'Assistant', 'albert-ai-butler' )
							) }
						</figcaption>
						<blockquote>
							<p>“{ note }”</p>
						</blockquote>
					</figure>
				) }
				{ dot.emails > 0 && (
					<p className="albert-change__emails">
						<span
							className="dashicons dashicons-email-alt"
							aria-hidden="true"
						/>{ ' ' }
						{ sprintf(
							/* translators: %d: number of emails. */
							_n(
								'WordPress sent %d email during this change. Reverting doesn’t take an email back.',
								'WordPress sent %d emails during this change. Reverting doesn’t take an email back.',
								dot.emails,
								'albert-ai-butler'
							),
							dot.emails
						) }
					</p>
				) }
				{ isChange && <Actions ctx={ ctx } reasonId={ reasonId } /> }
				{ extra?.( dot ) }
				<Links dot={ dot } onConversation={ onConversation } />
			</div>
		</li>
	);
}

/**
 * Whether an add-on's link may be rendered: http, https or relative only.
 *
 * @param {*} url The URL.
 * @return {boolean} True when safe to put in an href.
 */
export function isSafeUrl( url ) {
	if ( typeof url !== 'string' || url === '' ) {
		return false;
	}
	try {
		const parsed = new URL( url, window.location.href );
		return [ 'http:', 'https:' ].includes( parsed.protocol );
	} catch {
		return false;
	}
}

/**
 * Links under a dot: its conversation, a person's revision, add-ons' links.
 *
 * @param {Object}   props                Props.
 * @param {Object}   props.dot            The dot.
 * @param {Function} props.onConversation Open the conversation.
 * @return {Element|null} The links.
 */
function Links( { dot, onConversation } ) {
	const items = [];
	if ( dot.kind === 'assistant' && dot.session && dot.change_id ) {
		items.push(
			<button
				type="button"
				className="button-link"
				onClick={ () => onConversation( dot.change_id ) }
			>
				{ __( 'See the conversation', 'albert-ai-butler' ) }
			</button>
		);
	}
	if ( dot.kind === 'person' && dot.revision_id ) {
		items.push(
			<a
				href={ `${
					settings.adminUrl || '/wp-admin/'
				}revision.php?revision=${ dot.revision_id }` }
			>
				{ __( 'Compare in Revisions', 'albert-ai-butler' ) }
			</a>
		);
	}
	( dot.links || [] ).forEach( ( link ) => {
		if ( link?.label && isSafeUrl( link.url ) ) {
			items.push( <a href={ link.url }>{ link.label }</a> );
		}
	} );
	if ( items.length === 0 ) {
		return null;
	}
	return (
		<ul className="albert-change__links">
			{ items.map( ( item, i ) => (
				<li key={ i }>{ item }</li>
			) ) }
		</ul>
	);
}

/**
 * The history line.
 *
 * @param {Object}   props                Props.
 * @param {Object}   props.thing          The thing.
 * @param {Array}    props.dots           Its dots, newest first.
 * @param {Function} props.ctxFor         Seam context for a dot.
 * @param {Function} props.onConversation Open a conversation.
 * @param {string}   [props.selectedId]   Id of the dot pointed at.
 * @param {Function} [props.onPoint]      Hover and focus of a dot, for the editor's highlight.
 * @param {Function} [props.extra]        More under each dot, by the surface.
 * @param {boolean}  [props.compact]      The narrow layout, for a sidebar.
 * @return {Element} The list.
 */
export default function History( {
	thing,
	dots,
	ctxFor,
	onConversation,
	selectedId,
	onPoint,
	extra,
	compact = false,
} ) {
	let day = dayOf( dots[ 0 ]?.at || new Date() );

	return (
		<ol
			className={ `albert-history${
				compact ? ' albert-history--compact' : ''
			}` }
			aria-label={ sprintf(
				/* translators: %s: the thing's name. */
				__( 'History of %s', 'albert-ai-butler' ),
				thing.label
			) }
		>
			{ dots.map( ( dot ) => {
				const of = dayOf( dot.at );
				const marker = of !== day;
				day = of;
				return (
					<Fragment key={ dot.id }>
						{ marker && (
							<li className="albert-history__item albert-history__item--day">
								<span className="albert-history__time" />
								<span />
								<h4 className="albert-history__day">
									{ dayLabel( of ) }
								</h4>
							</li>
						) }
						<Dot
							dot={ dot }
							ctx={ ctxFor( dot ) }
							onConversation={ onConversation }
							selected={ dot.id === selectedId }
							onPoint={ onPoint }
							extra={ extra }
						/>
					</Fragment>
				);
			} ) }
		</ol>
	);
}
