/**
 * Shared state for the data-views sub-components, as DataViews' own context
 * lets its sub-components be composed in any order.
 */
import { createContext, useContext } from '@wordpress/element';

export const DataViewsContext = createContext( null );

/**
 * @return {Object} The nearest DataViews state.
 */
export function useDataViews() {
	return useContext( DataViewsContext );
}
