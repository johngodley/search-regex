import { parseDateValue } from '../../lib/date';
import type { ResultColumn, SchemaColumn, Match } from '../../types/search';

interface IntegerReplacement {
	label?: string;
	value: string;
}

interface KeyValueReplacement {
	type: string;
	type_value: string;
	key: string;
	value: string;
}

interface StringReplacement {
	replaceValue?: string;
	originalValue?: string;
	matchesOnly?: boolean;
}

interface MemberReplacement {
	values?: Array< string | number >;
	label?: string[];
}

interface DateReplacement {
	// A preset provides the date as a string
	value?: Date | string;
	operation?: string;
}

interface KeyValueItems {
	items?: KeyValueReplacement[];
}

type Replacement = IntegerReplacement &
	StringReplacement &
	MemberReplacement &
	DateReplacement &
	KeyValueItems & {
		column?: string;
	};

interface ContextValue {
	type?: string;
	context?: string;
	value: string;
	value_label?: string;
	value_type?: string;
	value_length?: number;
	matches?: Match[];
}

interface KeyValueContext {
	key: ContextValue;
	value: ContextValue;
	context_id?: number;
	type?: string;
}

interface ReplacedValue {
	type?: string;
	value?: string;
	value_label?: string;
	replacement?: string;
	replacement_value?: string | number;
	replacement_label?: string | number;
	matches?: Match[];
}

function getIntegerReplacement( _context: ContextValue, replacement: IntegerReplacement ): string | number {
	if ( replacement.label ) {
		return replacement.label;
	}

	return parseInt( replacement.value, 10 );
}

function getReplaceValue( type: string, existing: ContextValue, replacement: string ): ReplacedValue {
	if ( type === 'delete' ) {
		return {
			...existing,
			type: 'delete',
		};
	}

	if ( type === 'replace' ) {
		return {
			type: 'replace',
			value: existing.context || existing.value,
			value_label: existing.context || existing.value,
			replacement,
			replacement_label: replacement,
		};
	}

	return existing;
}

function getReplacedKeyvalue( context: KeyValueContext, replacement: KeyValueReplacement ): KeyValueContext {
	return {
		key: getReplaceValue( replacement.type, context.key, replacement.key ) as ContextValue,
		value: getReplaceValue( replacement.type_value, context.value, replacement.value ) as ContextValue,
	};
}

function replaceListColumn( context: ContextValue, replacement: Replacement, schema: SchemaColumn ): ReplacedValue {
	if (
		schema.type === 'integer' &&
		! isNaN( parseInt( replacement.value || '', 10 ) ) &&
		parseInt( context.value, 10 ) !== parseInt( replacement.value || '', 10 )
	) {
		return {
			type: 'replace',
			replacement_value: parseInt( replacement.value || '', 10 ),
			replacement_label: getIntegerReplacement( context, replacement as IntegerReplacement ),
		};
	}

	// Columns with several values, such as categories, are handled as a list
	if (
		schema.type === 'member' &&
		replacement.values &&
		replacement.values[ 0 ] !== context.value &&
		schema.options !== 'api'
	) {
		const options = Array.isArray( schema.options ) ? schema.options : [];
		const replacementValue = replacement.values?.[ 0 ];
		const option = replacementValue ? options.find( ( item ) => item.value === replacementValue ) : undefined;

		return {
			type: 'replace',
			replacement_value: replacementValue || '',
			replacement_label: option?.label || replacementValue || '',
		};
	}

	if ( schema.type === 'date' && replacement.value ) {
		// An increment or decrement is an amount, so the new date isn't known here
		if ( replacement.operation === 'increment' || replacement.operation === 'decrement' ) {
			return {};
		}

		const date = parseDateValue( replacement.value );
		const label = date.toDateString() + ' ' + date.toLocaleTimeString();

		return {
			type: 'replace',
			replacement_value: label,
			replacement_label: label,
		};
	}

	if ( schema.type === 'string' && replacement.replaceValue !== undefined ) {
		if ( context.type === 'string' && ! replacement.matchesOnly ) {
			return {};
		}

		if (
			replacement.originalValue &&
			replacement.originalValue.replace( /\r\n/g, '\n' ).trim() ===
				replacement.replaceValue.replace( /\r\n/g, '\n' ).trim()
		) {
			return {};
		}

		if ( context.value === replacement.replaceValue ) {
			return {};
		}

		if ( replacement.matchesOnly ) {
			const matches = context.matches?.map( ( match ) => ( {
				...match,
				replacement: replacement.replaceValue || '',
			} ) );
			const result: ReplacedValue = {
				value: context.value,
			};
			if ( context.type !== undefined ) {
				result.type = context.type;
			}
			if ( context.value_label !== undefined ) {
				result.value_label = context.value_label;
			}
			if ( matches !== undefined ) {
				result.matches = matches;
			}
			return result;
		}

		if ( replacement.replaceValue === '' ) {
			return {
				type: 'delete',
			};
		}

		return {
			...context,
			type: 'replace',
			replacement: replacement.replaceValue,
			replacement_label: replacement.replaceValue,
		};
	}

	return {};
}

/**
 * Preview a column with several values. The result may already contain changes, so these are worked out again from the
 * values it has now.
 *
 * @param contexts    Values of the column.
 * @param replacement A list of bulk changes, or the new list of values from editing a row.
 * @return Values to keep, remove, and add.
 */
function getMemberContexts( contexts: any[], replacement: Replacement | Replacement[] ): any[] {
	const existing = contexts.filter( ( item ) => item.type !== 'empty' );
	const original = existing.filter( ( item ) => item.type !== 'add' ).map( ( item ) => String( item.value ) );
	const labels = new Map< string, string >();

	for ( const item of existing ) {
		labels.set( String( item.value ), item.value_label );
		if ( item.replacement !== undefined ) {
			labels.set( String( item.replacement ), item.replacement_label );
		}
	}

	let final = original;
	for ( const change of Array.isArray( replacement ) ? replacement : [ replacement ] ) {
		const values = ( change.values ?? [] ).map( String );
		values.forEach( ( value, pos ) => {
			const label = change.label?.[ pos ];
			if ( label ) {
				labels.set( value, label );
			}
		} );

		if ( change.operation === 'include' ) {
			final = [ ...final, ...values.filter( ( value ) => ! final.includes( value ) ) ];
		} else if ( change.operation === 'exclude' ) {
			final = final.filter( ( value ) => ! values.includes( value ) );
		} else if ( values.length > 0 || ! Array.isArray( replacement ) ) {
			// In a bulk change an empty list means nothing is chosen. When editing a row it removes everything
			final = values;
		}
	}

	const item = ( type: string, value: string ) => ( { type, value, value_label: labels.get( value ) || value } );

	return [
		...original.filter( ( value ) => final.includes( value ) ).map( ( value ) => item( 'value', value ) ),
		...original.filter( ( value ) => ! final.includes( value ) ).map( ( value ) => item( 'delete', value ) ),
		...final.filter( ( value ) => ! original.includes( value ) ).map( ( value ) => item( 'add', value ) ),
	].map( ( context, pos ) => ( { ...context, context_id: pos } ) );
}

function replaceListContext( contexts: any[], replacement: Replacement, schema: SchemaColumn ): any[] {
	if ( schema.type === 'keyvalue' && replacement.items ) {
		const items = replacement.items || [];

		const value = contexts
			.map( ( context, pos ) => {
				const item = items[ pos ];
				return {
					...context,
					...( items.length === 0 || ! item ? {} : getReplacedKeyvalue( context, item ) ),
				};
			} )
			.concat(
				items.slice( contexts.length ).map( ( item, pos ) => ( {
					type: 'keyvalue',
					context_id: contexts.length + pos,
					key: {
						type: 'add',
						value: item.key,
						value_label: item.key,
					},
					value: {
						type: 'add',
						value: item.value,
						value_label: item.value,
					},
				} ) )
			);

		return value;
	}

	if (
		schema.type === 'string' &&
		! replacement.matchesOnly &&
		contexts.length > 0 &&
		contexts[ 0 ].type === 'string'
	) {
		const originalContext = contexts[ 0 ];
		const value = replacement.originalValue ? replacement.originalValue : originalContext.context;

		// Preserve the original 'string' type and match information
		// Only convert to 'value' if we're replacing the entire value (not just matches)
		const newContext = {
			type: 'string', // Keep as 'string' type to preserve match information
			context: value,
			value,
			value_label: value,
			context_id: originalContext.context_id ?? contexts.length,
			hasMultiple: true,
			value_type: originalContext.value_type,
			value_length: value.length + 1,
			// Preserve match information if it exists
			...( originalContext.matches ? { matches: originalContext.matches } : {} ),
			...( originalContext.match_count !== undefined ? { match_count: originalContext.match_count } : {} ),
			...( originalContext.crop ? { crop: originalContext.crop } : {} ),
			...( originalContext.search ? { search: originalContext.search } : {} ),
		};

		return [
			{
				...newContext,
				...replaceListColumn( newContext, replacement, schema ),
			},
		];
	}

	return contexts;
}

export function getReplacedColumn(
	column: ResultColumn,
	replacement: Replacement | Replacement[] | null,
	columnSchema: SchemaColumn
): ResultColumn {
	if ( ! replacement ) {
		return column;
	}

	let newContexts;

	if ( columnSchema.type === 'member' && columnSchema.options === 'api' ) {
		newContexts = getMemberContexts( column.contexts as any[], replacement );
	} else {
		// Only the first bulk change to a column with a single value is made
		const single = Array.isArray( replacement ) ? replacement[ 0 ]! : replacement;
		newContexts = replaceListContext(
			( column.contexts as any[] ).map( ( context ) => ( {
				...context,
				...replaceListColumn( context, single, columnSchema ),
			} ) ),
			single,
			columnSchema
		);
	}

	return {
		...column,
		context_count: newContexts.length,
		contexts: newContexts,
	};
}

function isReplaceKeyvalue( item: KeyValueReplacement ): boolean {
	if ( item.type !== 'value' || item.type_value !== 'value' ) {
		return true;
	}

	return false;
}

export function hasValue( replacement: Replacement | null, column: ResultColumn, columnSchema: SchemaColumn ): boolean {
	if ( replacement === null || replacement.column !== column.column_id ) {
		return false;
	}

	if ( columnSchema.type === 'integer' ) {
		return (
			! isNaN( parseInt( replacement.value || '', 10 ) ) &&
			parseInt( ( column.contexts[ 0 ] as any )?.value, 10 ) !== parseInt( replacement.value || '', 10 )
		);
	}

	if ( columnSchema.type === 'member' ) {
		if ( ! replacement.values ) {
			return false;
		}

		// The whole list is compared, as any value can be removed. There may also be no values yet
		const current = ( column.contexts as ContextValue[] )
			.filter( ( item ) => item.type !== 'empty' && item.type !== 'add' )
			.map( ( item ) => String( item.value ) );
		const next = replacement.values.map( String );

		return next.length !== current.length || next.some( ( value ) => ! current.includes( value ) );
	}

	if ( columnSchema.type === 'keyvalue' && replacement.items ) {
		return !! replacement.items.find( ( item ) => isReplaceKeyvalue( item ) );
	}

	if ( columnSchema.type === 'string' ) {
		if ( column.contexts.length === 0 ) {
			return replacement.replaceValue !== undefined && replacement.replaceValue !== '';
		}

		if ( replacement.originalValue && replacement.originalValue === replacement.replaceValue ) {
			return false;
		}

		return (
			replacement.replaceValue !== undefined &&
			replacement.replaceValue !==
				( ( column.contexts[ 0 ] as any ).value || ( column.contexts[ 0 ] as any ).search )
		);
	}

	if ( columnSchema.type === 'date' ) {
		return replacement.value !== undefined;
	}

	return false;
}
