/**
 * Word-level difference between two short texts, for the before/now view:
 * what the change took out and what it put in, marked in both columns.
 */

const MAX_WORDS = 400;

/**
 * Split into words, punctuation marks and the spaces between them, so joining
 * gives the text back and "test," still shares "test" with "test".
 *
 * @param {string} text Text.
 * @return {string[]} Tokens.
 */
export function tokens( text ) {
	return text.match( /\s+|[\p{L}\p{N}_'’-]+|[^\s\p{L}\p{N}_'’-]/gu ) || [];
}

/**
 * Mark the words two texts do not share.
 *
 * @param {string} was Text before.
 * @param {string} now Text after.
 * @return {{was: Array<{text: string, changed: boolean}>, now: Array<{text: string, changed: boolean}>}}
 *         Runs of each text, `changed` where it differs from the other.
 */
export function wordDiff( was, now ) {
	const a = tokens( was );
	const b = tokens( now );

	if ( a.length > MAX_WORDS || b.length > MAX_WORDS ) {
		return {
			was: [ { text: was, changed: was !== now } ],
			now: [ { text: now, changed: was !== now } ],
		};
	}

	// Longest common subsequence table, filled from the end.
	const size = Array.from( { length: a.length + 1 }, () =>
		new Array( b.length + 1 ).fill( 0 )
	);
	for ( let i = a.length - 1; i >= 0; i-- ) {
		for ( let j = b.length - 1; j >= 0; j-- ) {
			size[ i ][ j ] =
				a[ i ] === b[ j ]
					? size[ i + 1 ][ j + 1 ] + 1
					: Math.max( size[ i + 1 ][ j ], size[ i ][ j + 1 ] );
		}
	}

	const left = [];
	const right = [];
	const push = ( runs, text, changed ) => {
		const last = runs[ runs.length - 1 ];
		if ( last && last.changed === changed ) {
			last.text += text;
		} else {
			runs.push( { text, changed } );
		}
	};

	let i = 0;
	let j = 0;
	while ( i < a.length || j < b.length ) {
		if ( i < a.length && j < b.length && a[ i ] === b[ j ] ) {
			push( left, a[ i ], false );
			push( right, b[ j ], false );
			i++;
			j++;
		} else if (
			j >= b.length ||
			( i < a.length && size[ i + 1 ][ j ] >= size[ i ][ j + 1 ] )
		) {
			push( left, a[ i ], ! /^\s+$/.test( a[ i ] ) );
			i++;
		} else {
			push( right, b[ j ], ! /^\s+$/.test( b[ j ] ) );
			j++;
		}
	}

	return { was: left, now: right };
}
