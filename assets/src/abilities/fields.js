/**
 * DataViews field definitions for the Abilities screen.
 *
 * Operation is the read/write/destructive/undeclared value derived server-side from
 * the ability's annotations. Category, Operation, Source and Status are the
 * toolbar's filters; Review is the list the summary line opens. Ability, ID and
 * Description feed global search only.
 */
import {
	Button,
	DropdownMenu,
	FormToggle,
	MenuItem,
	VisuallyHidden,
} from '@wordpress/components';
import { moreVertical } from '@wordpress/icons';
import { __, sprintf } from '@wordpress/i18n';
import { OPERATION_LABELS, operationTitle } from './constants';
import { SINGLE_SELECT } from '../shared/ToolbarControls';

const OPERATION_ELEMENTS = [
	{ value: 'read', label: OPERATION_LABELS.read },
	{ value: 'write', label: OPERATION_LABELS.write },
	{ value: 'destructive', label: OPERATION_LABELS.destructive },
	{ value: 'undeclared', label: OPERATION_LABELS.undeclared },
];

const STATUS_ELEMENTS = [
	{ value: 'enabled', label: __( 'Enabled', 'albert-ai-butler' ) },
	{ value: 'disabled', label: __( 'Disabled', 'albert-ai-butler' ) },
];

/**
 * Render an ability's badges as small pills.
 *
 * Generic row indicators contributed by add-ons through the PHP
 * `albert/abilities/payload_row` filter. Each badge is
 * `{ id, label, tone, title? }`. Renders nothing when the array is empty or
 * missing.
 *
 * @param {Object} props        Render props.
 * @param {Array}  props.badges The row's badges.
 * @return {Element|null} The pills, or null when there are none.
 */
export function Badges( { badges } ) {
	if ( ! Array.isArray( badges ) || badges.length === 0 ) {
		return null;
	}
	return (
		<span className="albert-badges">
			{ badges.map( ( badge ) => (
				<span
					key={ badge.id }
					className={ `albert-badge albert-badge--${ badge.tone }` }
					title={ badge.title }
				>
					{ badge.label }
				</span>
			) ) }
		</span>
	);
}

/**
 * The "Ability" cell: label with its badges, monospace id and a wrapping
 * description.
 *
 * The badges sit inside the open button, after the label: a button is one
 * box, so only inside it can they follow the label's last word when it wraps.
 * They become part of its name ("Find Posts Deprecated"), which says the same.
 *
 * @param {Object}   props            Render props.
 * @param {Object}   props.item       The ability row.
 * @param {Function} props.OpenButton The row's open button, from the layout.
 * @param {Element}  props.after      What the layout shows after the title, such as the grid's operation.
 * @param {boolean}  props.details    False when the table shows the details in a cell of their own.
 * @return {Element} The cell.
 */
function AbilityCell( { item, OpenButton, after = null, details = true } ) {
	return (
		<div className="albert-ability-cell">
			<OpenButton item={ item }>
				<span className="albert-ability-cell__label">
					{ item.label }
				</span>
				{ after }
				<Badges badges={ item.badges } />
			</OpenButton>
			{ details && abilityDetails( item ) }
		</div>
	);
}

/**
 * The ability's id and description, under its name.
 *
 * @param {Object} item The ability row.
 * @return {Element} The details.
 */
function abilityDetails( item ) {
	return (
		<>
			<code className="albert-ability-cell__id">{ item.id }</code>
			<span className="albert-ability-cell__desc">
				{ item.description }
			</span>
		</>
	);
}

/**
 * The colored operation badge (read / write / destructive / not declared).
 *
 * @param {Object} props      Render props.
 * @param {Object} props.item The ability row.
 * @return {Element} The badge.
 */
function OperationBadge( { item } ) {
	return (
		<span
			className={ `albert-op-badge albert-op-badge--${ item.operation }` }
			title={ operationTitle( item ) }
		>
			<span className="albert-op-badge__dot" aria-hidden="true" />
			{ OPERATION_LABELS[ item.operation ] || item.operation }
		</span>
	);
}

/**
 * How the log's three outcomes render in the "Last used" cell.
 *
 * `warning` is the site refusing on purpose — permission denied, or the ability
 * switched off. Nothing broke, so red would be a lie; the call never ran, so
 * green would be one too. It gets amber and its own word.
 *
 * The word is not decoration: with three outcomes the dot's colour alone can no
 * longer carry the state (WCAG 2.2 AA, 1.4.1).
 *
 * @return {Object} Map of log status to `{ modifier, word }`.
 */
function outcomeMeta() {
	return {
		success: {
			modifier: 'success',
			word: __( 'Success', 'albert-ai-butler' ),
		},
		warning: {
			modifier: 'warning',
			word: __( 'Blocked', 'albert-ai-butler' ),
		},
		error: {
			modifier: 'error',
			word: __( 'Failed', 'albert-ai-butler' ),
		},
	};
}

/**
 * The "Last used" cell: status dot + word on one line, the time on the next,
 * or "Never".
 *
 * The time always takes its own line rather than wrapping only when it has to.
 * A cell that reflows at some widths and not others makes the column read as
 * two different things down a single scan.
 *
 * @param {Object} props      Render props.
 * @param {Object} props.item The ability row.
 * @return {Element} The cell.
 */
function LastUsed( { item } ) {
	const last = item.lastUsed;
	if ( ! last ) {
		// "Never used", not "Never". The list layout renders field labels
		// visually hidden, so a bare "Never" sits in a run of metadata with
		// nothing on screen saying what it is answering.
		return (
			<span className="albert-lastused albert-lastused--never">
				{ __( 'Never used', 'albert-ai-butler' ) }
			</span>
		);
	}
	// An unknown status (an add-on writing its own value) degrades to the
	// neutral dot with no word, rather than mislabelling the row.
	const meta = outcomeMeta()[ last.status ];
	return (
		<span className="albert-lastused">
			<span className="albert-lastused__outcome">
				<span
					className={ `albert-lastused__dot albert-lastused__dot--${
						meta ? meta.modifier : 'neutral'
					}` }
					aria-hidden="true"
				/>
				{ meta && (
					<span
						className={ `albert-lastused__status albert-lastused__status--${ meta.modifier }` }
					>
						{ meta.word }
					</span>
				) }
			</span>
			<span className="albert-lastused__time">{ last.human }</span>
		</span>
	);
}

/**
 * The in-row enabled toggle. Stops propagation so it never opens the detail view.
 *
 * @param {Object}   props          Render props.
 * @param {Object}   props.item     The ability row.
 * @param {Function} props.onToggle Called with (item, nextEnabled).
 * @return {Element} The toggle.
 */
function EnabledToggle( { item, onToggle } ) {
	// Name the control after the ability; the checked state conveys on/off (so it
	// doesn't read "Enable X, checked" when X is already enabled).
	const label = sprintf(
		// translators: %s: ability label.
		__( '%s enabled', 'albert-ai-butler' ),
		item.label
	);
	return (
		<FormToggle
			checked={ item.enabled }
			aria-label={ label }
			onClick={ ( event ) => event.stopPropagation() }
			onChange={ () => onToggle( item, ! item.enabled ) }
		/>
	);
}

/**
 * The row's kebab, after the toggle. Only a new ability has one: for the
 * rest it would only repeat the toggle.
 *
 * @param {Object}   props                Render props.
 * @param {Object}   props.item           The ability row.
 * @param {Function} props.onMarkReviewed Marks the row as reviewed.
 * @return {Element} The menu.
 */
function ReviewMenu( { item, onMarkReviewed } ) {
	return (
		<DropdownMenu
			icon={ moreVertical }
			label={ sprintf(
				// translators: %s: ability label.
				__( 'Actions for %s', 'albert-ai-butler' ),
				item.label
			) }
			toggleProps={ { size: 'compact' } }
			popoverProps={ { placement: 'bottom-end' } }
		>
			{ ( { onClose } ) => (
				<MenuItem
					onClick={ () => {
						onMarkReviewed( item );
						onClose();
					} }
				>
					{ __( 'Mark as reviewed', 'albert-ai-butler' ) }
				</MenuItem>
			) }
		</DropdownMenu>
	);
}

/**
 * Build the DataViews fields array.
 *
 * @param {Object}   options                Options.
 * @param {Array}    options.categories     Category filter elements ({ value, label }).
 * @param {Array}    options.sources        Source filter elements ({ value, label }).
 * @param {Function} options.onToggle       Toggle handler (item, nextEnabled).
 * @param {Function} options.onMarkReviewed Marks one new ability as reviewed.
 * @param {Function} options.onSwitch       Opens the Switch dialog for a deprecated ability.
 * @return {Array} DataViews fields.
 */
export function getFields( {
	categories,
	sources,
	onToggle,
	onMarkReviewed,
	onSwitch,
} ) {
	return [
		{
			id: 'label',
			label: __( 'Ability', 'albert-ai-butler' ),
			enableHiding: false,
			enableSorting: true,
			enableGlobalSearch: true,
			filterBy: false,
			getValue: ( { item } ) => item.label,
			render: AbilityCell,
			renderDetails: ( { item } ) => (
				<div className="albert-ability-cell">
					{ abilityDetails( item ) }
				</div>
			),
			detailsHeader: __( 'Description', 'albert-ai-butler' ),
		},
		// identifier + description are search-only: never listed in DEFAULT_VIEW.fields
		// and have no render, so they feed global search but show no column.
		// enableHiding:false keeps them out of the column-visibility menu (a field
		// that can't be hidden isn't offered as a toggle) — the id/description must
		// not become a showable raw-text column.
		{
			id: 'identifier',
			label: __( 'Ability ID', 'albert-ai-butler' ),
			enableHiding: false,
			enableGlobalSearch: true,
			filterBy: false,
			getValue: ( { item } ) => item.id,
		},
		{
			id: 'description',
			label: __( 'Description', 'albert-ai-butler' ),
			enableHiding: false,
			enableGlobalSearch: true,
			filterBy: false,
			getValue: ( { item } ) => item.description,
		},
		{
			id: 'category',
			label: __( 'Category', 'albert-ai-butler' ),
			enableSorting: true,
			elements: categories,
			filterBy: SINGLE_SELECT,
			getValue: ( { item } ) => item.category,
			render: ( { item } ) => item.categoryLabel,
		},
		{
			id: 'operation',
			label: __( 'Operation', 'albert-ai-butler' ),
			enableSorting: true,
			elements: OPERATION_ELEMENTS,
			filterBy: SINGLE_SELECT,
			getValue: ( { item } ) => item.operation,
			render: OperationBadge,
		},
		{
			id: 'source',
			label: __( 'Source', 'albert-ai-butler' ),
			elements: sources,
			filterBy: SINGLE_SELECT,
			getValue: ( { item } ) => item.source,
			render: ( { item } ) => item.sourceLabel,
		},
		// The list the summary line opens: "New, to review" or "Deprecated".
		// `isAny` on an array, so a row can be in both. A row switched on or
		// off on this page load stays in the "New" list until the page
		// reloads; one marked as reviewed leaves it. Deprecated follows the
		// row's badge as it was at page load.
		{
			id: 'review',
			label: __( 'List', 'albert-ai-butler' ),
			enableHiding: false,
			enableSorting: false,
			elements: [
				{
					value: 'new',
					label: __( 'New, to review', 'albert-ai-butler' ),
				},
				{
					value: 'deprecated',
					label: __( 'Deprecated', 'albert-ai-butler' ),
				},
			],
			filterBy: { operators: [ 'isAny' ] },
			getValue: ( { item } ) => {
				const lists =
					item.filterAs?.isNew ?? item.isNew ? [ 'new' ] : [];
				const badges =
					item.filterAs?.badges ??
					( item.badges || [] ).map( ( badge ) => badge.id );
				return badges.includes( 'deprecated' )
					? [ ...lists, 'deprecated' ]
					: lists;
			},
		},
		{
			id: 'lastUsed',
			label: __( 'Last used', 'albert-ai-butler' ),
			enableSorting: true,
			filterBy: false,
			getValue: ( { item } ) => item.lastUsed?.timestamp || 0,
			render: LastUsed,
		},
		{
			id: 'status',
			label: __( 'Enabled', 'albert-ai-butler' ),
			enableHiding: false,
			elements: STATUS_ELEMENTS,
			filterBy: SINGLE_SELECT,
			// Filters and sorts on the state at page load once a row was switched here.
			getValue: ( { item } ) =>
				item.filterAs?.enabled ?? item.enabled ? 'enabled' : 'disabled',
			render: ( { item } ) => (
				<EnabledToggle item={ item } onToggle={ onToggle } />
			),
		},
		// Its own last column, so every kebab lines up whatever the toggle does.
		{
			id: 'rowActions',
			label: __( 'Actions', 'albert-ai-butler' ),
			header: (
				<VisuallyHidden>
					{ __( 'Actions', 'albert-ai-butler' ) }
				</VisuallyHidden>
			),
			enableHiding: false,
			enableSorting: false,
			filterBy: false,
			render: ( { item } ) =>
				item.switch || item.isNew ? (
					// The row opens the detail panel on click.
					// eslint-disable-next-line jsx-a11y/click-events-have-key-events, jsx-a11y/no-static-element-interactions
					<span
						className="albert-row-actions"
						onClick={ ( event ) => event.stopPropagation() }
					>
						{ item.switch && (
							<Button
								variant="tertiary"
								size="compact"
								// Several rows can switch to the same ability: name the row's too.
								aria-label={ sprintf(
									/* translators: 1: label of the ability that replaces this one, 2: this ability's label */
									__(
										'Switch to %1$s, from %2$s',
										'albert-ai-butler'
									),
									item.switch.toLabel,
									item.label
								) }
								onClick={ () => onSwitch( item ) }
							>
								{ sprintf(
									/* translators: %s: label of the ability that replaces this one */
									__( 'Switch to %s', 'albert-ai-butler' ),
									item.switch.toLabel
								) }
							</Button>
						) }
						{ item.isNew && (
							<ReviewMenu
								item={ item }
								onMarkReviewed={ onMarkReviewed }
							/>
						) }
					</span>
				) : null,
		},
	];
}
