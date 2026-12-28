import { canDeleteSources, getActions } from '../constants';
import type { Schema } from '../../../../types/search';

const schema: Schema[] = [
	{ name: 'Posts', type: 'posts', columns: [] },
	{ name: 'Users', type: 'user', columns: [], delete: false },
];

describe( 'canDeleteSources', () => {
	test( 'allows sources by default', () => {
		expect( canDeleteSources( [ 'posts' ], schema ) ).toBe( true );
	} );

	test( 'is false if any source does not allow it', () => {
		expect( canDeleteSources( [ 'posts', 'user' ], schema ) ).toBe( false );
	} );
} );

describe( 'getActions', () => {
	test.each( [ true, false ] )( 'disables delete unless the sources allow it: %s', ( canDelete ) => {
		const action = getActions( true, true, canDelete ).find( ( item ) => item.value === 'delete' );

		expect( action?.disabled ).toBe( ! canDelete );
	} );
} );
