/**
 * A status badge: a Dashicon and a word, the tint only a third cue.
 *
 * @param {Object} props       Props.
 * @param {Object} props.badge `{ icon, label, tone }`.
 * @return {Element|null} The badge.
 */
export default function Badge( { badge } ) {
	if ( ! badge ) {
		return null;
	}
	return (
		<span
			className={ `albert-badge${
				badge.tone ? ` albert-badge--${ badge.tone }` : ''
			}` }
		>
			<span
				className={ `dashicons dashicons-${ badge.icon }` }
				aria-hidden="true"
			/>
			{ badge.label }
		</span>
	);
}
