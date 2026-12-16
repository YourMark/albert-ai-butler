/**
 * One count in the Abilities summary line: a link that shows just those
 * abilities in place, or, while its list shows, the same element without
 * `href` and with aria-current. One element in both states, so React does not
 * swap it and focus has one place to land.
 */

/**
 * @param {Object}   props          Props.
 * @param {number}   props.count    The number.
 * @param {string}   props.label    What it counts, after the number.
 * @param {boolean}  props.isActive Whether the list shows just these now.
 * @param {string}   props.href     The same list as a URL, for a new tab.
 * @param {Function} props.onSelect Sets the filter in place.
 * @return {Element} The count.
 */
export default function SummaryCount( {
	count,
	label,
	isActive,
	href,
	onSelect,
} ) {
	const content = (
		<>
			<strong>{ count }</strong> { label }
		</>
	);

	if ( isActive ) {
		return (
			<a
				className="albert-abilities__summary-current"
				aria-current="true"
			>
				{ content }
			</a>
		);
	}

	return (
		<a
			className="albert-abilities__summary-link"
			href={ href }
			onClick={ ( event ) => {
				// A modified or middle click opens the link as the browser would.
				if (
					event.button !== 0 ||
					event.metaKey ||
					event.ctrlKey ||
					event.shiftKey ||
					event.altKey
				) {
					return;
				}
				event.preventDefault();
				onSelect();
			} }
		>
			{ content }
		</a>
	);
}
