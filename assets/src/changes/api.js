/**
 * REST data layer for the Changes screen, over `albert/v1/changes`.
 *
 * apiFetch carries the wp_rest nonce. Errors keep their `code` and `data`, so
 * a 409 `albert_changes_plan_changed` hands back the fresh plan.
 */
import apiFetch from '@wordpress/api-fetch';

const BASE = `/${ window.albertChanges?.restBase || 'albert/v1/changes' }`;

/**
 * A path with query arguments; empty values are left out.
 *
 * @param {string} path Path.
 * @param {Object} args Arguments.
 * @return {string} The path.
 */
function addQueryArgs( path, args ) {
	const params = new URLSearchParams();
	Object.entries( args ).forEach( ( [ key, value ] ) => {
		if ( value !== undefined && value !== null && value !== '' ) {
			params.set( key, String( value ) );
		}
	} );
	const query = params.toString();
	return query ? `${ path }?${ query }` : path;
}

/**
 * Changed things, newest first.
 *
 * @param {number} page  Page, from 1.
 * @param {Object} query Extra arguments an add-on's toolbar set.
 * @return {Promise<Object>} The list.
 */
export function fetchList( page = 1, query = {} ) {
	return apiFetch( {
		path: addQueryArgs( BASE, { ...query, page, per_page: 20 } ),
	} );
}

/**
 * One thing's history, a page at a time.
 *
 * @param {string} thing      Thing key.
 * @param {number} [beforeId] Cursor: only changes older than this one.
 * @return {Promise<Object>} The history, with `next_before_id` when there is more.
 */
export function fetchHistory( thing, beforeId ) {
	return apiFetch( {
		path: addQueryArgs( `${ BASE }/history`, {
			thing,
			before_id: beforeId,
		} ),
	} );
}

/**
 * What reverting one change would do.
 *
 * @param {number}  id           Change id.
 * @param {string}  thing        Thing key.
 * @param {boolean} includeLater Also the later changes on the same parts.
 * @return {Promise<Object>} The plan, with a rendered preview when there is one.
 */
export function previewRevert( id, thing, includeLater ) {
	return apiFetch( {
		path: `${ BASE }/${ id }/revert/preview`,
		method: 'POST',
		data: { thing, include_later: includeLater, render: true },
	} );
}

/**
 * Revert what a preview showed.
 *
 * @param {number}  id           Change id.
 * @param {string}  thing        Thing key.
 * @param {boolean} includeLater As previewed.
 * @param {string}  token        The preview's token.
 * @return {Promise<Object>} The result.
 */
export function revertChange( id, thing, includeLater, token ) {
	return apiFetch( {
		path: `${ BASE }/${ id }/revert`,
		method: 'POST',
		data: { thing, include_later: includeLater, token },
	} );
}

/**
 * The changes of the conversation a change was made in.
 *
 * @param {number} change Any change of it.
 * @return {Promise<Object>} The conversation with its coverage.
 */
export function fetchConversation( change ) {
	return apiFetch( {
		path: addQueryArgs( `${ BASE }/conversation`, { change } ),
	} );
}

/**
 * What reverting a whole conversation would do.
 *
 * @param {number} change Any change of it.
 * @return {Promise<Object>} The plan.
 */
export function previewConversation( change ) {
	return apiFetch( {
		path: `${ BASE }/conversation/revert/preview`,
		method: 'POST',
		data: { change },
	} );
}

/**
 * Revert a conversation as previewed.
 *
 * @param {number} change Any change of it.
 * @param {string} token  The preview's token.
 * @return {Promise<Object>} The result.
 */
export function revertConversation( change, token ) {
	return apiFetch( {
		path: `${ BASE }/conversation/revert`,
		method: 'POST',
		data: { change, token },
	} );
}

/**
 * A request for an add-on, scoped to Albert's namespaces.
 *
 * @param {string} path Path under `albert/v1` or `albert-premium/v1`.
 * @param {Object} opts apiFetch options.
 * @return {Promise<*>} The response.
 */
export function request( path, opts = {} ) {
	const clean = `/${ String( path ).replace( /^\/+/, '' ) }`;
	if ( ! /^\/albert(-premium)?\/v1\//.test( clean ) ) {
		return Promise.reject( new Error( 'Path outside Albert' ) );
	}
	return apiFetch( { ...opts, path: clean } );
}
