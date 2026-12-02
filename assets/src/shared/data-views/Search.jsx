/**
 * Global search, debounced into `view.search` like DataViews' search.
 */
import { SearchControl } from '@wordpress/components';
import { useDebouncedInput } from '@wordpress/compose';
import { useEffect, useRef } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { useDataViews } from './context';

/**
 * @param {Object} props       Props.
 * @param {string} props.label Accessible label and placeholder.
 * @return {Element} The search field.
 */
export default function Search( { label } ) {
	const { view, onChangeView } = useDataViews();
	const [ search, setSearch, debouncedSearch ] = useDebouncedInput(
		view.search
	);

	// The debounced write below runs later than the render that scheduled it,
	// so it reads the view and setter as they are then, not as captured.
	const latest = useRef( { view, onChangeView, debouncedSearch } );
	latest.current = { view, onChangeView, debouncedSearch };

	// Follow a search set from outside, but not the echo of our own write,
	// which would undo whatever was typed since.
	useEffect( () => {
		if ( ( view.search ?? '' ) !== latest.current.debouncedSearch ) {
			setSearch( view.search ?? '' );
		}
	}, [ view.search, setSearch ] );

	useEffect( () => {
		const current = latest.current.view;
		if ( debouncedSearch !== current.search ) {
			latest.current.onChangeView( {
				...current,
				page: 1,
				search: debouncedSearch,
			} );
		}
	}, [ debouncedSearch ] );

	const searchLabel = label || __( 'Search', 'albert-ai-butler' );
	return (
		<SearchControl
			__nextHasNoMarginBottom
			className="albert-data-views__search"
			label={ searchLabel }
			placeholder={ searchLabel }
			value={ search }
			onChange={ setSearch }
			size="compact"
		/>
	);
}
