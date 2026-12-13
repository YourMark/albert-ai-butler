/**
 * Small pieces the Skills screen shares.
 */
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
		return new Intl.NumberFormat(
			document.documentElement.lang || undefined,
			KB_OPTIONS
		);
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
 * The size against the limit, shown only once the text gets near it.
 *
 * @param {Object} props          Props.
 * @param {string} props.id       Id for aria-describedby.
 * @param {string} props.text     The text.
 * @param {number} props.maxBytes The limit.
 * @return {Element|null} The count.
 */
export function SizeCount( { id, text, maxBytes } ) {
	const bytes = byteLength( text );
	if ( bytes < maxBytes * 0.8 || bytes > maxBytes ) {
		return null;
	}
	return (
		<p className="albert-skill-form__hint" id={ id }>
			{ sprintf(
				/* translators: 1: size of the text, 2: the limit, both in KB. */
				__( '%1$s KB of %2$s KB used', 'albert-ai-butler' ),
				formatKb( bytes ),
				Math.round( maxBytes / 1024 )
			) }
		</p>
	);
}

/**
 * Why a switched-on skill does not reach assistants, or an empty string.
 *
 * @param {Object} skill The skill row.
 * @return {string} The reason.
 */
export function notOffered( skill ) {
	if ( ! skill.enabled || skill.available ) {
		return '';
	}
	const { status } = skill;
	return sprintf(
		/* translators: %s: why, continuing the sentence, e.g. "requires WooCommerce." */
		__( 'Not offered now: %s', 'albert-ai-butler' ),
		status.charAt( 0 ).toLowerCase() + status.slice( 1 )
	);
}

/**
 * The list's line on when a skill is used.
 *
 * "When it changes a menu." becomes "Used when your assistant changes a menu."
 * Only for sentences in that English form, which Albert's own have; anything
 * else, such as a sentence in the owner's language, is shown as written.
 *
 * @param {string} sentence The skill's sentence.
 * @return {string} The line.
 */
export function usedWhenLine( sentence ) {
	const match = sentence
		.trim()
		.match( /^(when|before|after|while)\s+(.+)$/is );
	return match
		? `Used ${ match[ 1 ].toLowerCase() } ${ match[ 2 ].replace(
				/^it\s/i,
				'your assistant '
		  ) }`
		: sentence;
}
