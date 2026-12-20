import { useState } from 'react';
import { render, screen, fireEvent } from '@testing-library/react';
import type { ResultColumn, SchemaColumn } from '../../../../../types/search';
import ReplaceKeyValue from '../keyvalue';

type Items = Parameters< typeof ReplaceKeyValue >[ 0 ][ 'replacement' ];

describe( 'ReplaceKeyValue', () => {
	it( 'restores the complete value after an item is deleted and restored', async () => {
		const long = 'x'.repeat( 300 );
		let latest: Items = { items: [] };

		function Editor() {
			const [ replacement, setReplacement ] = useState< Items >( { items: [] } );
			latest = replacement;

			return (
				<ReplaceKeyValue
					schema={ {} as SchemaColumn }
					column={ { contexts: [ { value: { context: 'xxx' } } ] } as unknown as ResultColumn }
					replacement={ replacement }
					setReplacement={ setReplacement }
					disabled={ false }
					loadColumn={ () => Promise.resolve( { items: [ { id: 1, key: 'long', value: long } ] } ) }
					fetchData={ () => Promise.resolve() }
					context={ null }
				/>
			);
		}

		render( <Editor /> );
		fireEvent.change( await screen.findByDisplayValue( long ), { target: { value: 'edited' } } );
		fireEvent.click( screen.getByRole( 'checkbox', { checked: true } ) );
		fireEvent.click( screen.getByRole( 'checkbox', { checked: false } ) );

		expect( latest.items ).toEqual( [ expect.objectContaining( { value: long, type_value: 'value' } ) ] );
	} );
	it( 'keeps the database ID of an item when it is changed or deleted', async () => {
		const loaded = {
			items: [
				{ id: 12, key: 'colour', value: 'red' },
				{ id: 15, key: 'size', value: 'big' },
			],
		};
		let latest: Items = { items: [] };

		function Editor() {
			const [ replacement, setReplacement ] = useState< Items >( { items: [] } );
			latest = replacement;

			return (
				<ReplaceKeyValue
					schema={ {} as SchemaColumn }
					column={ { contexts: [] } as unknown as ResultColumn }
					replacement={ replacement }
					setReplacement={ setReplacement }
					disabled={ false }
					loadColumn={ () => Promise.resolve( loaded ) }
					fetchData={ () => Promise.resolve() }
					context={ null }
				/>
			);
		}

		render( <Editor /> );
		fireEvent.change( await screen.findByDisplayValue( 'colour' ), { target: { value: 'tint' } } );
		fireEvent.click( screen.getAllByRole( 'checkbox', { checked: true } )[ 1 ] as HTMLElement );

		expect( latest.items ).toEqual( [
			expect.objectContaining( { id: 12, key: 'tint', type: 'replace' } ),
			expect.objectContaining( { id: 15, key: 'size', type: 'delete' } ),
		] );
	} );
} );
