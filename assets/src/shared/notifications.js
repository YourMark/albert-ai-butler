/**
 * Tell the notification center that this screen changed whether an item applies.
 *
 * The bell and its panel are rendered with the page; without this they keep
 * an item the screen just resolved until the next load. Handled in
 * assets/js/admin-notifications.js, and a no-op where it is not loaded.
 *
 * @since 1.7.0
 *
 * @param {string}  id       Item id, or an id prefix such as `skill-updated:<slug>`.
 * @param {boolean} resolved False when the item applies again, as after an Undo.
 * @return {void}
 */
export function notifyNotification( id, resolved = true ) {
	document.dispatchEvent(
		new window.CustomEvent( 'albert:notification', {
			detail: { id, resolved },
		} )
	);
}
