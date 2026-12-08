/**
 * Small pieces the Skills fly-ins share.
 */
import { Button } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

const KB_OPTIONS = { minimumFractionDigits: 1, maximumFractionDigits: 1 };

/**
 * The admin's language, as the PHP side's number_format_i18n() uses, not the browser's.
 * Some WordPress locales (pt_PT_ao90) are not valid language tags; those fall back to the browser's.
 *
 * @return {Intl.NumberFormat} The formatter.
 */
function kbFormat() {
	try {
		return new Intl.NumberFormat( document.documentElement.lang || undefined, KB_OPTIONS );
	} catch {
		return new Intl.NumberFormat( undefined, KB_OPTIONS );
	}
}

const KB = kbFormat();

/**
 * A size in KB with one decimal, for every size the Skills screen shows.
 *
 * @param {number} bytes Bytes.
 * @return {string} The size, without the unit.
 */
export function formatKb( bytes ) {
	return KB.format( bytes / 1024 );
}

/**
 * The size of a text in bytes, as the server counts it.
 *
 * @param {string} text The text.
 * @return {number} Bytes.
 */
export function byteLength( text ) {
	return new TextEncoder().encode( text ).length;
}

/**
 * The first sentence of a summary, as the assistant's list of skills shows it
 * (SkillIndex::summary()).
 *
 * @param {string} summary The summary.
 * @return {string} The first sentence.
 */
export function firstSentence( summary ) {
	const trimmed = summary.trim();
	const match = trimmed.match( /^(.+?[.!?])(?:\s|$)/u );
	return match ? match[ 1 ].trim() : trimmed;
}

/**
 * A REST error's message, or a general one.
 *
 * @param {Object} error The error api-fetch rejected with.
 * @return {string} The message.
 */
export function errorMessage( error ) {
	return (
		error?.message ||
		__(
			'Could not save your changes. Please try again.',
			'albert-ai-butler'
		)
	);
}

/**
 * "0.4 KB of 32 KB", and a refusal once the text is over the limit.
 *
 * @param {Object} props          Props.
 * @param {string} props.id       Id for aria-describedby.
 * @param {string} props.text     The text.
 * @param {number} props.maxBytes The limit.
 * @return {Element} The count.
 */
export function SizeCount( { id, text, maxBytes } ) {
	const bytes = byteLength( text );
	const over = bytes > maxBytes;
	return (
		<>
			<p
				className={ `albert-size${ over ? ' albert-size--over' : '' }` }
				id={ id }
			>
				{ sprintf(
					/* translators: 1: size of the text, 2: the limit, both in KB. */
					__( '%1$s KB of %2$s KB', 'albert-ai-butler' ),
					formatKb( bytes ),
					Math.round( maxBytes / 1024 )
				) }
			</p>
			{ over && (
				<p
					className="albert-skill-form__error"
					id={ `${ id }-error` }
					role="alert"
				>
					{ __(
						'This is too long to save. Shorten it, or split it into two skills.',
						'albert-ai-butler'
					) }
				</p>
			) }
		</>
	);
}

/**
 * The note that an app may ask to approve a changed skill again.
 *
 * @return {Element} The note.
 */
export function ReapprovalNote() {
	return (
		<p className="albert-hint">
			<span
				className="dashicons dashicons-info-outline"
				aria-hidden="true"
			/>
			<span>
				{ __(
					'Some apps ask you to approve a skill again after it changes. That is the app checking, not an error.',
					'albert-ai-butler'
				) }
			</span>
		</p>
	);
}

/**
 * Whether a skill can be used now, and if not a short reason; empty when it can.
 *
 * @param {Object} skill The skill row.
 * @return {string} The reason, or ''.
 */
export function unusableReason( skill ) {
	return skill.available ? '' : skill.status;
}

/**
 * A button that asks before it acts, in place: the question and two buttons replace it.
 *
 * Focus moves to the confirm button when the question opens and back to the
 * trigger when the owner keeps things as they are, so it is never lost on
 * an element that has gone.
 *
 * @param {Object}   props               Props.
 * @param {string}   props.label         The trigger's text.
 * @param {string}   props.question      The question, also the group's name.
 * @param {string}   props.confirmLabel  The confirm button's text.
 * @param {Function} props.onConfirm     Called on confirm.
 * @param {boolean}  [props.busy]        Whether the action is running.
 * @param {boolean}  [props.destructive] Style the trigger as destructive.
 * @return {Element} The control.
 */
export function ConfirmButton( {
	label,
	question,
	confirmLabel,
	onConfirm,
	busy = false,
	destructive = false,
} ) {
	const [ open, setOpen ] = useState( false );
	const triggerRef = useRef( null );
	const confirmRef = useRef( null );
	const wasOpen = useRef( false );

	useEffect( () => {
		if ( open ) {
			confirmRef.current?.focus();
		} else if ( wasOpen.current ) {
			triggerRef.current?.focus();
		}
		wasOpen.current = open;
	}, [ open ] );

	if ( ! open ) {
		return (
			<Button
				ref={ triggerRef }
				variant="link"
				isDestructive={ destructive }
				onClick={ () => setOpen( true ) }
			>
				{ label }
			</Button>
		);
	}

	return (
		<span
			className="albert-skill-flyin__confirm"
			role="group"
			aria-label={ question }
		>
			<span>{ question }</span>
			<Button
				ref={ confirmRef }
				variant="secondary"
				isDestructive
				onClick={ onConfirm }
				disabled={ busy }
				accessibleWhenDisabled
			>
				{ confirmLabel }
			</Button>
			<Button variant="tertiary" onClick={ () => setOpen( false ) }>
				{ __( 'Keep it', 'albert-ai-butler' ) }
			</Button>
		</span>
	);
}
