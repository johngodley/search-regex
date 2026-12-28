import { render, fireEvent, screen } from '@testing-library/react';
import type { FilterItem, ModifyDateColumn, SchemaColumn } from '../../../types/search';
import FilterDate from '../filter/types/date';
import ModifyDate from '../modify/types/date';

// Picking 1pm on 15th June, in whatever timezone the browser is in
jest.mock(
	'../../../wp-plugin-components/date-picker',
	() =>
		function MockDatePicker( { onChange }: { onChange: ( date: Date ) => void } ) {
			return <button onClick={ () => onChange( new Date( 2026, 5, 15, 13, 0 ) ) }>Pick</button>;
		}
);

const schema: SchemaColumn = { column: 'post_date', type: 'date' };
const fetchData = () => Promise.resolve();

describe( 'Picking a date', () => {
	it( 'sends the date and time picked, for a change', () => {
		const onChange = jest.fn();
		const item: ModifyDateColumn = { column: 'post_date', source: 'posts', operation: 'set', value: '' };
		render(
			<ModifyDate
				disabled={ false }
				item={ item }
				onChange={ onChange }
				schema={ schema }
				fetchData={ fetchData }
			/>
		);

		fireEvent.click( screen.getByRole( 'button', { name: 'Pick' } ) );

		expect( onChange ).toHaveBeenCalledWith( { value: '2026-06-15T13:00:00' } );
	} );

	it( 'sends the date and time picked, for a filter', () => {
		const onChange = jest.fn();
		const item = { column: 'post_date', logic: 'equals' } as FilterItem;
		render(
			<FilterDate
				disabled={ false }
				item={ item }
				onChange={ onChange }
				schema={ schema }
				fetchData={ fetchData }
			/>
		);

		fireEvent.click( screen.getByRole( 'button', { name: 'Pick' } ) );

		expect( onChange ).toHaveBeenCalledWith( { startValue: '2026-06-15T13:00:00' } );
	} );
} );
