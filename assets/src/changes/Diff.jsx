/**
 * Before and after of one field or block, as text, with the words that
 * differ struck through or underlined as well as tinted.
 */
import { __, sprintf } from '@wordpress/i18n';
import { wordDiff } from './wordDiff';

/**
 * One side's text, its changed runs marked.
 *
 * @param {Object}  props        Props.
 * @param {Array}   props.runs   Runs from wordDiff.
 * @param {string}  props.tag    `del` or `ins`.
 * @return {Element} The text.
 */
function Runs( { runs, tag: Tag } ) {
	return runs.map( ( run, i ) =>
		run.changed ? (
			<Tag key={ i } className={ `albert-diff__${ Tag }` }>
				{ run.text }
			</Tag>
		) : (
			<span key={ i }>{ run.text }</span>
		)
	);
}

/**
 * Render one line of a change.
 *
 * @param {Object} props          Props.
 * @param {Object} props.line     `{ label, block, was, now }`.
 * @param {string} [props.after]  Heading of the after side.
 * @return {Element} The figure.
 */
export default function Diff( { line, after } ) {
	const caption = line.block
		? /* translators: %s: block type title, such as "Paragraph". */
		  sprintf( __( '%s block', 'albert-ai-butler' ), line.block.title )
		: line.label;
	const was = line.was ?? '';
	const now = line.now ?? '';
	const runs = was && now ? wordDiff( was, now ) : null;

	return (
		<figure className="albert-diff">
			<figcaption className="albert-diff__part">{ caption }</figcaption>
			<div className="albert-diff__sides">
				<div className="albert-diff__side">
					<span className="albert-diff__label">
						{ __( 'Before', 'albert-ai-butler' ) }
					</span>
					<p
						className={ `albert-diff__text${
							was ? '' : ' albert-diff__text--empty'
						}` }
					>
						{ runs && <Runs runs={ runs.was } tag="del" /> }
						{ ! runs &&
							( was && now === '' ? (
								<del className="albert-diff__del">{ was }</del>
							) : (
								was || __( 'Not there', 'albert-ai-butler' )
							) ) }
					</p>
				</div>
				<div className="albert-diff__side">
					<span className="albert-diff__label">
						{ after ||
							__( 'After this change', 'albert-ai-butler' ) }
					</span>
					<p
						className={ `albert-diff__text${
							now ? '' : ' albert-diff__text--empty'
						}` }
					>
						{ runs && <Runs runs={ runs.now } tag="ins" /> }
						{ ! runs &&
							( now ? (
								<ins className="albert-diff__ins">{ now }</ins>
							) : (
								__( 'Taken out', 'albert-ai-butler' )
							) ) }
					</p>
				</div>
			</div>
		</figure>
	);
}
