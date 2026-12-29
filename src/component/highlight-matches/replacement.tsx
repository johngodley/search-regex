import { useState } from 'react';
import clsx from 'clsx';
import { __ } from '@wordpress/i18n';
import { Dropdown } from '@wp-plugin-components';
import ReplaceForm from '../replace-form';
import ReplacementPhrase from './replacement-phrase';
import { regexReplace, getMatchReplacement, getTypeOfReplacement } from './highlight-tools';
import { getNewActionFromResult } from '../../lib/search-utils';
import type { Schema } from '../../types/search';

interface SpecificReplacement {
	replaceValue: string;
	operation: string;
	[ key: string ]: unknown;
}

interface ReplacementProps {
	match: string;
	captures: string[];
	replacement: string;
	rowId: number;
	canReplace: boolean;
	column: string;
	schema: Schema;
	onSave: ( value: SpecificReplacement ) => void;
}

/**
 * A highlighted replacement phrase with dropdown toggle
 * @param props
 */
function Replacement( props: ReplacementProps ): JSX.Element {
	const { match, captures, replacement, rowId, canReplace, column, schema, onSave } = props;
	const [ specific, setSpecific ] = useState< SpecificReplacement | null >( null );
	const matchedPhrase =
		getMatchReplacement( [ specific ? specific.replaceValue : null, replacement, match ] ) || match;
	const typeOfReplacement = getTypeOfReplacement( matchedPhrase, match );

	const reset = ( toggle?: () => void ): void => {
		setSpecific( null );
		if ( toggle ) {
			toggle();
		}
	};

	function toggleIt( toggle: () => void ): void {
		const schemaColumn = schema.columns.find( ( col ) => col.column === column );
		setSpecific( {
			...getNewActionFromResult( column as any, schemaColumn || null, schema.source || '' ),
			replaceValue: match,
			operation: 'replace',
		} );
		toggle();
	}

	function save( toggle: () => void ): void {
		if ( specific ) {
			onSave( specific );
		}
		reset( toggle );
	}

	return (
		<Dropdown
			as="span"
			renderToggle={ ( _isOpen: boolean, toggle: () => void ) => (
				// Not a <button>: browsers don't let its text be selected and copied with the surrounding context
				<span
					role="button"
					tabIndex={ 0 }
					onClick={ ( ev ) => {
						// Ending a drag-select on the match shouldn't open the replace form
						if ( ev.currentTarget.ownerDocument.defaultView?.getSelection()?.isCollapsed !== false ) {
							toggleIt( toggle );
						}
					} }
					onKeyDown={ ( ev ) => {
						if ( ev.key === 'Enter' || ev.key === ' ' ) {
							ev.preventDefault();
							toggleIt( toggle );
						}
					} }
					title={ __( 'Click to replace match', 'search-regex' ) }
					className={ clsx( {
						'searchregex-result__replaced': typeOfReplacement === 'replace',
						'searchregex-result__highlight': typeOfReplacement === 'match',
						'searchregex-result__deleted': typeOfReplacement === 'delete',
					} ) }
				>
					<ReplacementPhrase
						match={
							matchedPhrase
								? regexReplace( matchedPhrase === '' ? match : matchedPhrase, captures )
								: null
						}
						originalMatch={ match }
					/>
				</span>
			) }
			hasArrow
			onClose={ reset }
			align="centre"
			valign="bottom"
			renderContent={ ( toggle: () => void ) => {
				const schemaColumn = schema.columns.find( ( col ) => col.column === column );
				return (
					<ReplaceForm
						setReplacement={ ( details: unknown ) =>
							setSpecific( {
								...( ( specific || {} ) as SpecificReplacement ),
								...( details as Partial< SpecificReplacement > ),
							} )
						}
						replacement={ specific }
						canReplace={ canReplace }
						onCancel={ () => reset( toggle ) }
						onSave={ () => save( toggle ) }
						column={
							{
								column_id: schemaColumn?.column || column,
								column_label: schemaColumn?.column || column,
							} as any
						}
						schema={ schemaColumn || { type: 'string' as const } }
						rowId={ String( rowId ) }
						context={ { value: match, type: 'string', forceSingle: true } }
						className="searchregex-replace__modal inline-edit-row"
						source={ schema.source || '' }
					/>
				);
			} }
		/>
	);
}

export default Replacement;
