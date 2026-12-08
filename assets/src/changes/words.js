/**
 * The screen's fixed vocabulary: each state and outcome has one Dashicon and
 * one word, so status never rests on colour alone.
 */
import { __, _n, sprintf } from '@wordpress/i18n';

const settings = window.albertChanges || {};

/**
 * Badge for a change's revert state.
 *
 * @param {Object} revert The dot's `revert`.
 * @return {{icon: string, label: string, tone: string}|null} The badge.
 */
export function stateBadge( revert ) {
	switch ( revert?.state ) {
		case 'revertable':
			return {
				icon: 'yes',
				label: __( 'Can be reverted', 'albert-ai-butler' ),
				tone: 'success',
			};
		case 'partial':
			return {
				icon: 'yes',
				label: __( 'Partly revertable', 'albert-ai-butler' ),
				tone: 'warning',
			};
		case 'stays':
			if ( revert.reason === 'no_permission' ) {
				return {
					icon: 'lock',
					label: __( 'Not yours to revert', 'albert-ai-butler' ),
					tone: '',
				};
			}
			return revert.reason === 'already_back'
				? {
						icon: 'yes',
						label: __( 'Already as it was', 'albert-ai-butler' ),
						tone: '',
				  }
				: {
						icon: 'edit',
						label: __( 'Changed since', 'albert-ai-butler' ),
						tone: 'warning',
				  };
		case 'cannot':
			return revert.reason === 'expired'
				? {
						icon: 'clock',
						label: __( 'Expired', 'albert-ai-butler' ),
						tone: '',
				  }
				: {
						icon: 'dismiss',
						label: __( 'Can’t be reverted', 'albert-ai-butler' ),
						tone: '',
				  };
		case 'reverted':
			return {
				icon: 'undo',
				label: __( 'Reverted', 'albert-ai-butler' ),
				tone: 'info',
			};
		default:
			return null;
	}
}

export const TRASH_BADGE = {
	icon: 'trash',
	label: __( 'In the trash', 'albert-ai-butler' ),
	tone: '',
};

export const NOT_RECORDED_BADGE = {
	icon: 'warning',
	label: __( 'Not recorded', 'albert-ai-butler' ),
	tone: 'warning',
};

/**
 * Icon for one part's outcome in a plan or result.
 *
 * @param {Object} part The part.
 * @return {{group: string, icon: string}} Its group and icon.
 */
export function outcomeOf( part ) {
	if ( part.outcome === 'back' ) {
		return { group: 'back', icon: 'yes' };
	}
	if (
		[ 'verify_failed', 'write_failed' ].includes( part.reason ) ||
		part.code === 'albert_changes_put_back_failed'
	) {
		return { group: 'failed', icon: 'warning' };
	}
	if ( part.outcome === 'cannot' ) {
		return { group: 'cannot', icon: 'dismiss' };
	}
	return { group: 'stays', icon: 'edit' };
}

/**
 * The thing's type in words and its Dashicon: a post type's own menu icon.
 *
 * @param {Object} thing The thing row.
 * @return {{label: string, icon: string}} Type and icon.
 */
export function thingType( thing ) {
	const types = settings.types || { post: {}, term: {} };
	const icons = settings.typeIcons || {};

	if ( thing.type === 'post' && types.post[ thing.subtype ] ) {
		return types.post[ thing.subtype ];
	}
	if ( thing.type === 'term' && types.term[ thing.subtype ] ) {
		return types.term[ thing.subtype ];
	}

	const labels = {
		post: __( 'Post', 'albert-ai-butler' ),
		term: __( 'Term', 'albert-ai-butler' ),
		user: __( 'User', 'albert-ai-butler' ),
		comment: __( 'Comment', 'albert-ai-butler' ),
		option: __( 'Site option', 'albert-ai-butler' ),
		custom: __( 'Item', 'albert-ai-butler' ),
	};

	return {
		label: labels[ thing.type ] || labels.custom,
		icon: icons[ thing.type ] || 'admin-generic',
	};
}

/**
 * The connection's name as the owner knows it: the app's own name, the
 * owner's label beside it, and who authorised it.
 *
 * @param {Object} actor The dot's actor.
 * @return {string} The byline.
 */
export function byline( actor ) {
	if ( ! actor || actor.type !== 'assistant' ) {
		return '';
	}
	const bits = [
		actor.connection?.client_name ||
			__( 'An assistant', 'albert-ai-butler' ),
	];
	if ( actor.connection?.label ) {
		bits.push(
			sprintf(
				/* translators: %s: the owner's label for a connection. */
				__( '“%s”', 'albert-ai-butler' ),
				actor.connection.label
			)
		);
	}
	if ( actor.authorised_by?.name ) {
		bits.push(
			sprintf(
				/* translators: %s: user name. */
				__( 'authorised by %s', 'albert-ai-butler' ),
				actor.authorised_by.name
			)
		);
	}
	if ( actor.approved_by?.name ) {
		bits.push(
			sprintf(
				/* translators: %s: user name. */
				__( 'approved by %s', 'albert-ai-butler' ),
				actor.approved_by.name
			)
		);
	}
	return bits.join( ' · ' );
}

/**
 * The button that reverts one change. On a revert it undoes that revert.
 *
 * @param {Object} dot The dot.
 * @return {string} The label.
 */
export function undoLabel( dot ) {
	return dot?.kind === 'revert'
		? __( 'Undo this revert', 'albert-ai-butler' )
		: __( 'Revert this change', 'albert-ai-butler' );
}

/**
 * A list of names, "Claude and ChatGPT".
 *
 * @param {string[]} names Names.
 * @return {string} The list.
 */
export function listOf( names ) {
	if ( names.length <= 1 ) {
		return names[ 0 ] || '';
	}
	return sprintf(
		/* translators: 1: names, comma separated, 2: the last name. */
		__( '%1$s and %2$s', 'albert-ai-butler' ),
		names.slice( 0, -1 ).join( ', ' ),
		names[ names.length - 1 ]
	);
}

/**
 * "Changed the title" as "Claude changed the title".
 *
 * @param {string} who   Who.
 * @param {string} label Albert's label, starting with a capital verb.
 * @return {string} The sentence.
 */
export function whoDid( who, label ) {
	if ( ! who ) {
		return label;
	}
	return sprintf(
		/* translators: 1: an assistant's name, 2: what it did, starting lowercase. */
		__( '%1$s %2$s', 'albert-ai-butler' ),
		who,
		label.charAt( 0 ).toLowerCase() + label.slice( 1 )
	);
}

/**
 * What a collapsed row says under the name.
 *
 * @param {Object} thing The thing row.
 * @return {string} The summary.
 */
export function thingSummary( thing ) {
	const count = thing.changes?.assistant || 0;
	const clients = thing.changes?.last_clients || [];
	const latest = thing.latest;
	const bits = [];
	const personRevert =
		latest?.kind === 'revert' && latest?.actor?.type === 'person';

	if ( count === 1 && latest && ! personRevert ) {
		bits.push( whoDid( clients[ 0 ], latest.label ) );
	} else {
		bits.push(
			sprintf(
				/* translators: 1: number of changes, 2: assistant names. */
				_n(
					'%1$d change by %2$s',
					'%1$d changes by %2$s',
					count,
					'albert-ai-butler'
				),
				count,
				listOf( clients ) || __( 'an assistant', 'albert-ai-butler' )
			)
		);
	}

	const revert = latest?.revert;
	if ( personRevert ) {
		bits.push(
			latest.actor.name
				? sprintf(
						/* translators: %s: user name. */
						__( 'Reverted by %s', 'albert-ai-butler' ),
						latest.actor.name
				  )
				: __( 'Reverted', 'albert-ai-butler' )
		);
	} else if (
		revert?.state === 'revertable' ||
		revert?.state === 'partial'
	) {
		bits.push( __( 'Can be reverted', 'albert-ai-butler' ) );
	} else if ( revert?.state === 'reverted' ) {
		bits.push(
			revert.reverted_by?.name
				? sprintf(
						/* translators: %s: user name. */
						__( 'Reverted by %s', 'albert-ai-butler' ),
						revert.reverted_by.name
				  )
				: __( 'Reverted', 'albert-ai-butler' )
		);
	} else if ( revert?.state === 'cannot' ) {
		bits.push(
			revert.message
				? sprintf(
						/* translators: %s: the reason. */
						__( 'Can’t be reverted: %s', 'albert-ai-butler' ),
						lowerFirst( revert.message )
				  )
				: __( 'Can’t be reverted', 'albert-ai-butler' )
		);
	}

	if ( latest?.emails > 0 ) {
		bits.push(
			sprintf(
				/* translators: %d: number of emails. */
				_n(
					'%d email was sent',
					'%d emails were sent',
					latest.emails,
					'albert-ai-butler'
				),
				latest.emails
			)
		);
	}

	return bits.join( ' · ' );
}

/**
 * A sentence with its first letter lowercased, to follow a colon.
 *
 * @param {string} text The sentence.
 * @return {string} Lowercased first letter, final full stop dropped.
 */
export function lowerFirst( text ) {
	return ( text.charAt( 0 ).toLowerCase() + text.slice( 1 ) ).replace(
		/\.$/,
		''
	);
}

/**
 * What to say after a revert that all came back, with its notes.
 *
 * @param {Object} result The revert result.
 * @return {string} The notice.
 */
export function revertedMessage( result ) {
	const reverted =
		( result.trashed || [] ).length > 0
			? __(
					'Reverted. It is in the trash, so you can still bring it back. WordPress empties the trash after 30 days.',
					'albert-ai-butler'
			  )
			: __(
					'Reverted. Albert checked afterwards: it is back as it was.',
					'albert-ai-butler'
			  );

	return [
		reverted,
		...( result.notes || [] ).map( ( note ) => note.message ),
	].join( ' ' );
}
