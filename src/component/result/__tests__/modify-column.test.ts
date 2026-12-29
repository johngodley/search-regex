import type { ResultColumn, SchemaColumn } from '../../../types/search';
import { getReplacedColumn, hasValue } from '../modify-column';

const column = {
	column_id: 'post_date',
	contexts: [ { context_id: 0, type: 'value', value: '2020-01-01 00:00:00' } ],
} as unknown as ResultColumn;
const schema: SchemaColumn = { column: 'post_date', type: 'date' };

describe( 'getReplacedColumn for categories', () => {
	// The server has already applied "add 7" to this result
	const categories = {
		column_id: 'category',
		contexts: [
			{ context_id: 0, type: 'value', value: '5', value_label: 'Five' },
			{ context_id: 1, type: 'value', value: '6', value_label: 'Six' },
			{ context_id: 2, type: 'add', value: '7', value_label: 'Seven' },
		],
	} as unknown as ResultColumn;
	const category = { column: 'category', type: 'member', options: 'api', join: 'taxonomy' } as SchemaColumn;
	// Changes only have the fields that apply to categories
	const preview = ( change: object ) =>
		getReplacedColumn( categories, change as Parameters< typeof getReplacedColumn >[ 1 ], category ).contexts.map(
			( item ) => {
				const { type, value } = item as unknown as { type: string; value: string };
				return `${ type } ${ value }`;
			}
		);

	it.each( [
		[ 'nothing chosen', [ { values: [] } ], [ 'value 5', 'value 6' ] ],
		[ 'add', [ { operation: 'include', values: [ 7 ] } ], [ 'value 5', 'value 6', 'add 7' ] ],
		[ 'remove', [ { operation: 'exclude', values: [ '5' ] } ], [ 'value 6', 'delete 5' ] ],
		[
			'two changes',
			[
				{ operation: 'exclude', values: [ '5' ] },
				{ operation: 'include', values: [ '8' ] },
			],
			[ 'value 6', 'delete 5', 'add 8' ],
		],
	] )( 'previews %s in a bulk change', ( _name, changes, expected ) => {
		expect( preview( changes ) ).toEqual( expected );
	} );

	it( 'previews removing everything when editing a row', () => {
		expect( preview( { values: [] } ) ).toEqual( [ 'delete 5', 'delete 6' ] );
	} );

	it( 'can be edited when it has no values', () => {
		const empty = { column_id: 'category', contexts: [] } as unknown as ResultColumn;

		const change = { column: 'category', values: [ '5' ] } as object;

		expect( hasValue( change as Parameters< typeof hasValue >[ 0 ], empty, category ) ).toBe( true );
	} );

	it.each( [
		[ 'unchanged', [ '5', '6' ], false ],
		[ 'reordered', [ 6, 5 ], false ],
		[ 'first removed', [ '6' ], true ],
		[ 'second removed', [ '5' ], true ],
		[ 'all removed', [], true ],
		[ 'one added after the others', [ '5', '6', '7' ], true ],
		[ 'one swapped', [ '5', '7' ], true ],
	] )( 'knows if a row has changed when %s', ( _name, values, expected ) => {
		const row = { ...categories, contexts: categories.contexts.slice( 0, 2 ) } as ResultColumn;
		const change = { column: 'category', values } as object;

		expect( hasValue( change as Parameters< typeof hasValue >[ 0 ], row, category ) ).toBe( expected );
	} );
} );

describe( 'getReplacedColumn for a date', () => {
	it( 'previews a date that a preset provides as a string', () => {
		const result = getReplacedColumn( column, { operation: 'set', value: '2026-06-15T12:00:00' }, schema );

		expect( result.contexts[ 0 ] ).toMatchObject( {
			type: 'replace',
			replacement_label: expect.stringContaining( 'Jun 15 2026' ),
		} );
	} );

	it.each( [ 'increment', 'decrement' ] )( 'does not show the amount of an %s as a date', ( operation ) => {
		const result = getReplacedColumn( column, { operation, value: '5' }, schema );

		expect( result.contexts ).toEqual( column.contexts );
	} );
} );
