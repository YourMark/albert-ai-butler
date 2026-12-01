/**
 * A modal on the native `<dialog>`, styled by the primitives' `.albert-dialog`
 * as Approvals' dialogs are. `showModal()` makes the page behind inert and
 * traps focus; Escape asks to close; focus goes back to what opened it.
 */
import { useEffect, useRef } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * Render the dialog.
 *
 * @param {Object}   props               Props.
 * @param {string}   props.titleId       Id of the title element.
 * @param {string}   [props.descId]      Id of the description element.
 * @param {string}   props.title         Title.
 * @param {Element}  [props.description] Line under the title.
 * @param {Function} props.onClose       Close request.
 * @param {Element}  props.children      Body.
 * @param {Element}  props.footer        Footer buttons.
 * @param {string}   [props.className]   Extra class, e.g. `albert-dialog--wide`.
 * @param {boolean}  [props.status]      Announce the heading as a status (a result).
 * @param {string}   [props.returnFocus] Id to focus on close when the opener is gone.
 * @return {Element} The dialog.
 */
export default function Dialog( {
	titleId,
	descId,
	title,
	description,
	onClose,
	children,
	footer,
	className = '',
	status = false,
	returnFocus,
} ) {
	const ref = useRef( null );

	useEffect( () => {
		const doc = ref.current?.ownerDocument;
		const opener = doc?.activeElement;
		ref.current?.showModal?.();
		return () => {
			// The opener may be gone after the list reloaded: fall back to the
			// thing's row, then to the page heading.
			const target = [
				opener,
				returnFocus && doc?.getElementById( returnFocus ),
				doc?.querySelector( '.albert-changes .albert-page__title' ),
			].find( ( el ) => el && el.isConnected && el !== doc.body );
			target?.focus();
		};
	}, [ returnFocus ] );

	return (
		<dialog
			ref={ ref }
			className={ `albert-dialog ${ className }` }
			aria-labelledby={ titleId }
			aria-describedby={ descId }
			onCancel={ ( event ) => {
				event.preventDefault();
				onClose();
			} }
		>
			<header className="albert-dialog__header">
				<div
					className="albert-dialog__heading"
					role={ status ? 'status' : undefined }
				>
					<h2 className="albert-dialog__title" id={ titleId }>
						{ title }
					</h2>
					{ description && (
						<p className="albert-dialog__description" id={ descId }>
							{ description }
						</p>
					) }
				</div>
				<button
					type="button"
					className="albert-dialog__close"
					aria-label={ __( 'Close', 'albert-ai-butler' ) }
					onClick={ onClose }
				>
					<span
						className="dashicons dashicons-no-alt"
						aria-hidden="true"
					/>
				</button>
			</header>
			<div className="albert-dialog__body">{ children }</div>
			<footer className="albert-dialog__footer">{ footer }</footer>
		</dialog>
	);
}
