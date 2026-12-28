import { render, fireEvent } from '@testing-library/react';
import type { ModifyIntegerColumn, SchemaColumn } from '../../../../../types/search';
import ModifyInteger from '../integer';

describe( 'ModifyInteger', () => {
	it( 'clears the value when a chosen item is removed', () => {
		const onChange = jest.fn();
		const { container } = render(
			<ModifyInteger
				schema={ { column: 'post_author', options: 'api' } as unknown as SchemaColumn }
				item={ { column: 'post_author', value: '5' } as unknown as ModifyIntegerColumn }
				disabled={ false }
				onChange={ onChange }
				fetchData={ () => Promise.resolve( [] ) }
			/>
		);

		const remove = container.querySelector( '.wpl-badge__close' );
		fireEvent.click( remove as Element );

		expect( onChange ).toHaveBeenCalledWith( { value: '' }, '' );
	} );
} );
