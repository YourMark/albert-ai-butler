/**
 * REST data layer for the Abilities screen.
 *
 * Thin wrappers over @wordpress/api-fetch. The REST root URL and wp_rest nonce
 * are wired automatically by WordPress when the wp-api-fetch handle is enqueued,
 * so no nonce plumbing is needed here.
 */
import apiFetch from '@wordpress/api-fetch';

// REST base injected by PHP (Plugin::rest_namespace()); fall back to the default
// namespace so the module still works if the inline script is ever absent.
const BASE = `/${ window.albertAbilities?.restBase || 'albert/v1/abilities' }`;

/**
 * Send a change, then tell the notification center it may have changed too.
 *
 * @param {Object} options apiFetch options.
 * @return {Promise<Object>} The response.
 */
function change( options ) {
	return apiFetch( options ).then( ( response ) => {
		document.dispatchEvent(
			new window.CustomEvent( 'albert:notifications-changed' )
		);
		return response;
	} );
}

/**
 * Fetch the full abilities dataset (abilities, categories, sources, counts).
 *
 * @return {Promise<Object>} The payload.
 */
export function fetchAbilities() {
	return apiFetch( { path: BASE } );
}

/**
 * Toggle a single ability's enabled state.
 *
 * @param {string}  id      Ability id, e.g. 'albert/create-post'.
 * @param {boolean} enabled Desired enabled state.
 * @return {Promise<Object>} The updated ability row.
 */
export function setAbilityEnabled( id, enabled ) {
	return change( {
		path: `${ BASE }/${ id }`,
		method: 'POST',
		data: { enabled },
	} );
}

/**
 * Take abilities off the review list, leaving them switched off.
 *
 * @param {string[]} ids Ability ids.
 * @return {Promise<Object>} { reviewed }.
 */
export function markAbilitiesReviewed( ids ) {
	return change( {
		path: `${ BASE }/reviewed`,
		method: 'POST',
		data: { ids },
	} );
}

/**
 * Undo a review: put abilities back on the review list.
 *
 * @param {Object<string, number>} abilities Ability id => Unix time first seen.
 * @return {Promise<Object>} { restored }.
 */
export function restoreUnreviewed( abilities ) {
	return change( {
		path: `${ BASE }/unreviewed`,
		method: 'POST',
		data: { abilities },
	} );
}

/**
 * Enable or disable many abilities in one request.
 *
 * @param {string[]} ids     Ability ids.
 * @param {boolean}  enabled Desired enabled state.
 * @return {Promise<Object>} { updated, enabled }.
 */
export function setAbilitiesEnabledBulk( ids, enabled ) {
	return change( {
		path: `${ BASE }/bulk`,
		method: 'POST',
		data: { ids, enabled },
	} );
}

/**
 * What the Switch dialog shows for a deprecated ability, as it stands now.
 *
 * @param {string} from The deprecated ability.
 * @return {Promise<Object>} { to, toLabel, from, items, rulesNotCopied }.
 */
export function fetchSwitchOffer( from ) {
	return apiFetch( {
		path: `${ BASE }/switch?from=${ encodeURIComponent( from ) }`,
	} );
}

/**
 * Switch from a deprecated ability to its replacement.
 *
 * The server works out the replacement and every ability it takes over.
 *
 * @param {string}                  from    The deprecated ability.
 * @param {Object<string, boolean>} choices The dialog's checkboxes, by item id; one left out counts as unticked.
 * @return {Promise<Object>} `abilities` (the rows of the replacement and the abilities switched off), `wasOn` (the replacement, before) and `notCarried` (labels of ticked items that failed).
 */
export function switchToReplacement( from, choices ) {
	return change( {
		path: `${ BASE }/switch`,
		method: 'POST',
		data: { from, choices },
	} );
}

// The Skills screen's routes share the namespace.
const SKILLS = BASE.replace( /abilities$/, 'skills' );

/**
 * Link one of the owner's skills to an ability, or unlink it.
 *
 * @param {string}  slug    The owner's skill.
 * @param {string}  ability Ability id.
 * @param {boolean} linked  Whether it is linked.
 * @return {Promise<Object>} `{ skill, abilitySkills }`.
 */
export function linkSkill( slug, ability, linked ) {
	return apiFetch( {
		path: `${ SKILLS }/${ encodeURIComponent( slug ) }/abilities`,
		method: 'POST',
		data: { ability, linked },
	} );
}
