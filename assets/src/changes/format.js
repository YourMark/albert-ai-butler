/**
 * Dates and times in the site's timezone, as the rest of wp-admin shows them.
 */
import { __ } from '@wordpress/i18n';

const settings = window.albertChanges || {};
const LOCALE = settings.locale || undefined;

/**
 * The site's timezone for Intl: an IANA name, or a fixed offset as WordPress
 * stores "UTC+2". Intl accepts only names, so an offset falls back to the
 * browser's zone.
 *
 * @return {string|undefined} The zone.
 */
function zone() {
	const tz = settings.timezone;
	if ( ! tz || /^[+-]\d/.test( tz ) ) {
		return undefined;
	}
	try {
		new Intl.DateTimeFormat( 'en', { timeZone: tz } );
		return tz;
	} catch {
		return undefined;
	}
}

const TZ = zone();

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
	} ).formatToParts( new Date( at ) );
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
	} ).format( new Date( at ) );
}

/**
 * A day as a heading: Today, Yesterday, or the weekday and date.
 *
 * @param {string} day `YYYY-MM-DD` in the site's timezone.
 * @return {string} The label.
 */
export function dayLabel( day ) {
	if ( day === dayOf( new Date() ) ) {
		return __( 'Today', 'albert-ai-butler' );
	}
	if ( day === dayOf( new Date( Date.now() - 86400000 ) ) ) {
		return __( 'Yesterday', 'albert-ai-butler' );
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
