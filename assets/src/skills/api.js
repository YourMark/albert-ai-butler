/**
 * REST data layer for the Skills screen.
 *
 * Thin wrappers over @wordpress/api-fetch, which sends the wp_rest nonce
 * WordPress wires up for the wp-api-fetch handle. Every write needs it.
 */
import apiFetch from '@wordpress/api-fetch';

// REST base injected by PHP (Plugin::rest_namespace()).
const BASE = `/${ window.albertSkills?.restBase || 'albert/v1/skills' }`;

const skillPath = ( slug, part = '' ) =>
	`${ BASE }/${ encodeURIComponent( slug ) }${ part ? `/${ part }` : '' }`;

const post = ( path, data = {} ) => apiFetch( { path, method: 'POST', data } );
const remove = ( path ) => apiFetch( { path, method: 'DELETE' } );

const toRequest = ( { title, usedWhen, body, abilities } ) => ( {
	title,
	used_when: usedWhen,
	body,
	abilities,
} );

/**
 * Every registered skill, plus examples, linkable abilities and the size limit.
 *
 * @return {Promise<Object>} The payload.
 */
export function fetchSkills() {
	return apiFetch( { path: BASE } );
}

/**
 * Switch a skill on or off.
 *
 * @param {string}  slug    The skill.
 * @param {boolean} enabled Whether it is on.
 * @return {Promise<Object>} The skill's row.
 */
export function setSkillEnabled( slug, enabled ) {
	return post( skillPath( slug ), { enabled } );
}

/**
 * Switch several skills on or off.
 *
 * @param {Array}   slugs   The skills.
 * @param {boolean} enabled Whether they are on.
 * @return {Promise<Object>} `{ skills }`, the changed rows.
 */
export function setSkillsEnabled( slugs, enabled ) {
	return apiFetch( {
		path: BASE,
		method: 'PATCH',
		data: { slugs, enabled },
	} );
}

/**
 * Add a skill of the owner's.
 *
 * @param {Object} fields `{ title, usedWhen, body, abilities }`.
 * @return {Promise<Object>} The new skill's row.
 */
export function createSkill( fields ) {
	return post( BASE, toRequest( fields ) );
}

/**
 * Save a skill, the owner's or their edit of Albert's or an add-on's.
 *
 * @param {string} slug   The skill.
 * @param {Object} fields `{ title, usedWhen, body, abilities }`.
 * @return {Promise<Object>} The skill's row.
 */
export function saveSkill( slug, fields ) {
	return post( skillPath( slug, 'content' ), toRequest( fields ) );
}

/**
 * Go back to the maker's version. The owner's stays in History.
 *
 * @param {string} slug The skill.
 * @return {Promise<Object>} The skill's row.
 */
export function restoreSkill( slug ) {
	return remove( skillPath( slug, 'content' ) );
}

/**
 * Keep the owner's text after its maker changed theirs.
 *
 * @param {string} slug The skill.
 * @return {Promise<Object>} The skill's row.
 */
export function keepEdit( slug ) {
	return post( skillPath( slug, 'keep' ) );
}

/**
 * Read an uploaded `.md` file, or add it as an owner skill.
 *
 * @param {string}  file   The file's text.
 * @param {boolean} dryRun Only read it.
 * @return {Promise<Object>} What was read, or the new skill's row.
 */
export function uploadSkill( file, dryRun ) {
	return post( BASE, { file, dry_run: dryRun } );
}

/**
 * Delete an owner skill.
 *
 * @param {string} slug The skill.
 * @return {Promise<Object>} `{ deleted, slug, row }`; `row` is the registered skill it shadowed, or null.
 */
export function deleteOwnSkill( slug ) {
	return remove( skillPath( slug, 'owner' ) );
}

/**
 * The saved versions of a skill.
 *
 * @param {string} slug The skill.
 * @return {Promise<Object>} `{ versions }`.
 */
export function fetchHistory( slug ) {
	return apiFetch( { path: skillPath( slug, 'history' ) } );
}

/**
 * The owner's text compared with its maker's.
 *
 * @param {string} slug The skill.
 * @return {Promise<Object>} `{ diff }`, an HTML table; empty when the texts are the same.
 */
export function compareSkill( slug ) {
	return apiFetch( { path: skillPath( slug, 'compare' ) } );
}

/**
 * Save a skill as a `.md` file in the browser.
 *
 * @param {string} slug The skill.
 * @return {Promise<void>}
 */
export function downloadSkill( slug ) {
	return apiFetch( { path: skillPath( slug, 'download' ) } ).then(
		( { filename, content } ) => {
			const url = URL.createObjectURL(
				new Blob( [ content ], { type: 'text/markdown' } )
			);
			const link = document.createElement( 'a' );
			link.href = url;
			link.download = filename;
			document.body.append( link );
			link.click();
			link.remove();
			URL.revokeObjectURL( url );
		}
	);
}
