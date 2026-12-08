/**
 * Dates and times in the site's timezone, as the rest of wp-admin shows them.
 */
import { __ } from '@wordpress/i18n';

const settings = window.albertChanges || {};
const LOCALE = settings.locale || undefined;

/**
 * The site's timezone for Intl. WordPress gives a fixed offset ("+00:00",
 * the default) as such, and Intl takes only names, so an offset becomes UTC
 * plus that shift. Without it the browser's zone would decide which day a
 * change falls on, while the server groups by the site's day.
 *
 * @return {{name: string|undefined, offset: number}} Zone name and shift in ms.
 */
function zone() {
	const tz = settings.timezone;
	const fixed = /^([+-])(\d{2}):(\d{2})$/.exec( tz || '' );
	if ( fixed ) {
		const minutes = Number( fixed[ 2 ] ) * 60 + Number( fixed[ 3 ] );
		return {
			name: 'UTC',
			offset: ( fixed[ 1 ] === '-' ? -1 : 1 ) * minutes * 60000,
		};
	}
	if ( ! tz ) {
		return { name: undefined, offset: 0 };
	}
	try {
		new Intl.DateTimeFormat( 'en', { timeZone: tz } );
		return { name: tz, offset: 0 };
	} catch {
		return { name: undefined, offset: 0 };
	}
}

const { name: TZ, offset: OFFSET } = zone();

/**
 * A moment shifted by a fixed site offset, for formatting in UTC.
 *
 * @param {string|Date} at ISO string or date.
 * @return {Date} The shifted date.
 */
function local( at ) {
	return new Date( new Date( at ).getTime() + OFFSET );
}

/**
 * `YYYY-MM-DD` of a moment in the site's timezone.
 *
 * @param {string|Date} at ISO string or date.
 * @return {string} The day.
 */
export function dayOf( at ) {
	const parts = new Intl.DateTimeFormat( 'en-CA', {
		timeZone: TZ,
		year: 'numeric',
		month: '2-digit',
		day: '2-digit',
	} ).formatToParts( local( at ) );
	const get = ( type ) => parts.find( ( p ) => p.type === type )?.value;
	return `${ get( 'year' ) }-${ get( 'month' ) }-${ get( 'day' ) }`;
}

/**
 * The time of day, e.g. 14:31.
 *
 * @param {string} at ISO string.
 * @return {string} The time.
 */
export function timeOf( at ) {
	return new Intl.DateTimeFormat( LOCALE, {
		timeZone: TZ,
		hour: '2-digit',
		minute: '2-digit',
	} ).format( local( at ) );
}

/**
 * A day as a heading: Today, Yesterday, or the weekday and date.
 *
 * @param {string}  day        `YYYY-MM-DD` in the site's timezone.
 * @param {boolean} inSentence Lower-case "today" and "yesterday", for use mid-sentence.
 * @return {string} The label.
 */
export function dayLabel( day, inSentence = false ) {
	if ( day === dayOf( new Date() ) ) {
		return inSentence
			? __( 'today', 'albert-ai-butler' )
			: __( 'Today', 'albert-ai-butler' );
	}
	if ( day === dayOf( new Date( Date.now() - 86400000 ) ) ) {
		return inSentence
			? __( 'yesterday', 'albert-ai-butler' )
			: __( 'Yesterday', 'albert-ai-butler' );
	}
	// Noon UTC keeps the date the same in every zone.
	return new Intl.DateTimeFormat( LOCALE, {
		timeZone: 'UTC',
		weekday: 'long',
		day: 'numeric',
		month: 'long',
	} ).format( new Date( `${ day }T12:00:00Z` ) );
}

/**
 * When, short: the time today, else the day and time.
 *
 * @param {string} at ISO string.
 * @return {string} The label.
 */
export function whenOf( at ) {
	const day = dayOf( at );
	if ( day === dayOf( new Date() ) ) {
		return timeOf( at );
	}
	return `${ dayLabel( day ) } ${ timeOf( at ) }`;
}
