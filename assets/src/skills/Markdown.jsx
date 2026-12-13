/**
 * Shows a skill's Markdown as readable text.
 *
 * Builds elements, never HTML, so a text from an uploaded file cannot bring
 * markup or scripts along. Covers what skill texts use: headings, lists,
 * tables, code, bold, italic and links. Anything else is shown as written.
 */
import { ExternalLink } from '@wordpress/components';
import { Fragment } from '@wordpress/element';

const FENCE = /^\s*```/;
const HEADING = /^(#{1,6})\s+(.*)$/;
const ITEM = /^(\s*)([-*+]|\d+[.)])\s+(.*)$/;
const TABLE_RULE = /^\s*\|?[\s:|-]*-[\s:|-]*\|[\s:|-]*$/;
const INLINE = /(`[^`]+`|\*\*[^*]+\*\*|\*[^*\s][^*]*\*|\[[^\]]+\]\([^)\s]+\))/;

/**
 * Text with its inline marks.
 *
 * @param {string} text The text.
 * @return {Array} Elements and strings.
 */
function inline( text ) {
	return text.split( INLINE ).map( ( part, index ) => {
		if ( index % 2 === 0 ) {
			return part;
		}
		if ( part.startsWith( '`' ) ) {
			return <code key={ index }>{ part.slice( 1, -1 ) }</code>;
		}
		if ( part.startsWith( '**' ) ) {
			return (
				<strong key={ index }>{ inline( part.slice( 2, -2 ) ) }</strong>
			);
		}
		if ( part.startsWith( '*' ) ) {
			return <em key={ index }>{ part.slice( 1, -1 ) }</em>;
		}
		const [ , label, url ] = part.match( /^\[([^\]]+)\]\(([^)]+)\)$/ );
		return /^https?:\/\//i.test( url ) ? (
			// In a new tab: the form below a preview may hold unsaved text.
			<ExternalLink key={ index } href={ url }>
				{ label }
			</ExternalLink>
		) : (
			label
		);
	} );
}

/**
 * Lines that belong together, keeping the breaks someone typed on purpose.
 *
 * Albert's texts are wrapped at a fixed width, which must not show. A short
 * line followed by a new sentence is a break the writer meant.
 *
 * @param {Array} lines The lines.
 * @return {Array} Elements.
 */
function flow( lines ) {
	return lines.map( ( line, index ) => {
		const next = lines[ index + 1 ];
		const meant =
			next !== undefined &&
			line.length < 60 &&
			/[.:!?\])]$/.test( line.trim() ) &&
			/^[\p{Lu}\d[]/u.test( next.trim() );
		return (
			<Fragment key={ index }>
				{ inline( line.trim() ) }
				{ meant ? <br /> : ' ' }
			</Fragment>
		);
	} );
}

const cells = ( row ) =>
	row
		.trim()
		.replace( /^\||\|$/g, '' )
		.split( '|' )
		.map( ( cell ) => cell.trim() );

/**
 * A list, with deeper-indented items as lists inside the item above them.
 *
 * @param {Array}  items `{ indent, ordered, lines }`.
 * @param {string} key   React key.
 * @return {Element} The list.
 */
function list( items, key ) {
	const base = items[ 0 ].indent;
	const groups = [];
	items.forEach( ( item ) => {
		if ( item.indent > base && groups.length > 0 ) {
			groups[ groups.length - 1 ].children.push( item );
		} else {
			groups.push( { item, children: [] } );
		}
	} );
	const Tag = items[ 0 ].ordered ? 'ol' : 'ul';
	return (
		<Tag key={ key }>
			{ groups.map( ( { item, children }, index ) => (
				<li key={ index }>
					{ flow( item.lines ) }
					{ children.length > 0 && list( children, 'nested' ) }
				</li>
			) ) }
		</Tag>
	);
}

/**
 * Render the text.
 *
 * @param {Object} props      Props.
 * @param {string} props.text Markdown.
 * @return {Element} The text.
 */
export default function Markdown( { text } ) {
	const lines = text.replace( /\r\n?/g, '\n' ).split( '\n' );
	const blocks = [];
	let i = 0;

	const startsBlock = ( index ) =>
		lines[ index ].trim() === '' ||
		FENCE.test( lines[ index ] ) ||
		HEADING.test( lines[ index ] ) ||
		ITEM.test( lines[ index ] ) ||
		( lines[ index ].includes( '|' ) &&
			TABLE_RULE.test( lines[ index + 1 ] || '' ) );

	while ( i < lines.length ) {
		const line = lines[ i ];
		const key = String( i );

		if ( line.trim() === '' ) {
			i++;
		} else if ( FENCE.test( line ) ) {
			const code = [];
			i++;
			while ( i < lines.length && ! FENCE.test( lines[ i ] ) ) {
				code.push( lines[ i++ ] );
			}
			i++;
			blocks.push(
				<pre key={ key }>
					<code>{ code.join( '\n' ) }</code>
				</pre>
			);
		} else if ( HEADING.test( line ) ) {
			const [ , marks, heading ] = line.match( HEADING );
			// The panel's own headings are h2 and h3.
			const Tag = `h${ Math.min( marks.length + 3, 6 ) }`;
			blocks.push( <Tag key={ key }>{ inline( heading ) }</Tag> );
			i++;
		} else if (
			line.includes( '|' ) &&
			TABLE_RULE.test( lines[ i + 1 ] || '' )
		) {
			const head = cells( line );
			const rows = [];
			i += 2;
			while ( i < lines.length && lines[ i ].includes( '|' ) ) {
				rows.push( cells( lines[ i++ ] ) );
			}
			blocks.push(
				<table key={ key }>
					<thead>
						<tr>
							{ head.map( ( cell, index ) => (
								<th key={ index } scope="col">
									{ inline( cell ) }
								</th>
							) ) }
						</tr>
					</thead>
					<tbody>
						{ rows.map( ( row, rowIndex ) => (
							<tr key={ rowIndex }>
								{ row.map( ( cell, index ) => (
									<td key={ index }>{ inline( cell ) }</td>
								) ) }
							</tr>
						) ) }
					</tbody>
				</table>
			);
		} else if ( ITEM.test( line ) ) {
			const items = [];
			const ordered = /\d/.test( line.match( ITEM )[ 2 ] );
			while ( i < lines.length ) {
				const match = lines[ i ].match( ITEM );
				const last = items[ items.length - 1 ];
				if ( match ) {
					const sameKind = /\d/.test( match[ 2 ] ) === ordered;
					if (
						last &&
						match[ 1 ].length <= items[ 0 ].indent &&
						! sameKind
					) {
						break;
					}
					items.push( {
						indent: match[ 1 ].length,
						ordered: /\d/.test( match[ 2 ] ),
						lines: [ match[ 3 ] ],
					} );
				} else if ( startsBlock( i ) ) {
					break;
				} else {
					last.lines.push( lines[ i ] );
				}
				i++;
			}
			blocks.push( list( items, key ) );
		} else {
			const paragraph = [ lines[ i++ ] ];
			while ( i < lines.length && ! startsBlock( i ) ) {
				paragraph.push( lines[ i++ ] );
			}
			blocks.push( <p key={ key }>{ flow( paragraph ) }</p> );
		}
	}

	return <div className="albert-skill-text">{ blocks }</div>;
}
