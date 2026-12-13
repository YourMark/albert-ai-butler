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
	return apiFetch( {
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
	return apiFetch( {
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
	return apiFetch( {
		path: `${ BASE }/unreviewed`,
		method: 'POST',
		data: { abilities },
	} );
}

/**
 * Hide the "new abilities" notice for this user until another ability arrives.
 *
 * @return {Promise<Object>} { dismissed }.
 */
export function dismissReviewNotice() {
	return apiFetch( {
		path: `${ BASE }/dismiss-review-notice`,
		method: 'POST',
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
	return apiFetch( {
		path: `${ BASE }/bulk`,
		method: 'POST',
		data: { ids, enabled },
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
