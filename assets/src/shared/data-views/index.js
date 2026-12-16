/**
 * Albert's data views: the table, grid and list behind the Abilities screen,
 * and the search and paging on Skills.
 *
 * Mirrors the `@wordpress/dataviews` contract on purpose. It takes the same
 * props, `fields` and `view` objects, and its `filterSortAndPaginate` has the
 * same signature and semantics, so the screens can move back to DataViews by
 * swapping this import once WordPress ships it as a public script. Until then
 * the `/wp` build of that package has to be bundled, and it carries a private
 * copy of `@wordpress/components` and its dependencies: about 2 MB for the
 * handful of features these screens use. This builds the same features on the
 * `wp-components` script WordPress already loads.
 *
 * Only what the screens use is implemented: table, grid and list layouts;
 * global search; `is`, `isNot`, `isAny` and `isNone` filters; sort; pages;
 * bulk actions. No per-row actions menu, filter UI, grouping or infinite scroll.
 */
import DataViewsRoot from './DataViews';
import Layout from './Layout';
import { Footer, BulkActionToolbar } from './Footer';
import { ViewConfig, LayoutSwitcher } from './ViewConfig';
import Search from './Search';

export { filterSortAndPaginate } from './filterSortAndPaginate';
export { focusItem } from './Layout';

export const DataViews = Object.assign( DataViewsRoot, {
	Layout,
	Footer,
	BulkActionToolbar,
	Search,
	ViewConfig,
	LayoutSwitcher,
} );
