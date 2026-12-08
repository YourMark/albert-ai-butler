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

/**
 * Every registered skill, plus templates, linkable abilities and the size limit.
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
 * Add an owner skill from the form.
 *
 * @param {Object} fields `{ name, summary, body, abilities }`.
 * @return {Promise<Object>} The new skill's row.
 */
export function createSkill( fields ) {
	return post( BASE, fields );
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
 * Save an owner skill.
 *
 * @param {string} slug   The skill.
 * @param {Object} fields `{ summary, body, abilities }`.
 * @return {Promise<Object>} The skill's row.
 */
export function saveOwnSkill( slug, fields ) {
	return post( skillPath( slug, 'owner' ), fields );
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
 * Save, or with null clear, the owner's lines under a registered skill.
 *
 * @param {string}      slug The skill.
 * @param {string|null} body The lines, or null to remove them.
 * @return {Promise<Object>} The skill's row.
 */
export function saveAdditions( slug, body ) {
	return body === null
		? remove( skillPath( slug, 'additions' ) )
		: post( skillPath( slug, 'additions' ), { body } );
}

/**
 * Save, or with null clear, the owner's text in place of a registered skill's.
 *
 * @param {string}      slug The skill.
 * @param {string|null} body The text, or null to go back to the original.
 * @return {Promise<Object>} The skill's row.
 */
export function saveReplacement( slug, body ) {
	return body === null
		? remove( skillPath( slug, 'replacement' ) )
		: post( skillPath( slug, 'replacement' ), { body } );
}

/**
 * Answer the update notice.
 *
 * @param {string} slug   The skill.
 * @param {string} choice `keep` or `to-additions`.
 * @return {Promise<Object>} The skill's row.
 */
export function resolveUpdate( slug, choice ) {
	return post( skillPath( slug, `replacement/${ choice }` ) );
}

/**
 * The saved versions of a skill's text.
 *
 * @param {string} slug The skill.
 * @return {Promise<Object>} `{ kind, versions }`.
 */
export function fetchHistory( slug ) {
	return apiFetch( { path: skillPath( slug, 'history' ) } );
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
