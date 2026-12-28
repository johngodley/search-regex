import type { ResultColumn, SchemaColumn } from '../../../types/search';
import { getReplacedColumn } from '../modify-column';

const column = {
	column_id: 'post_date',
	contexts: [ { context_id: 0, type: 'value', value: '2020-01-01 00:00:00' } ],
} as unknown as ResultColumn;
const schema: SchemaColumn = { column: 'post_date', type: 'date' };

describe( 'getReplacedColumn for a date', () => {
	it( 'previews a date that a preset provides as a string', () => {
		const result = getReplacedColumn( column, { operation: 'set', value: '2026-06-15T12:00:00+00:00' }, schema );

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
