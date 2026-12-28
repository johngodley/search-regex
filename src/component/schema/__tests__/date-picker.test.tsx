import { render, fireEvent } from '@testing-library/react';
import DatePicker from '../../../wp-plugin-components/date-picker';
import ReplaceDate from '../replace/types/date';
import type { ResultColumn } from '../../../types/search';

const openPicker = ( onChange = jest.fn() ) => {
	const { container } = render(
		<DatePicker selected={ new Date( 2026, 5, 15, 10, 0 ) } onChange={ onChange } showTimeSelect />
	);
	const input = container.querySelector( 'input' )!;

	// A mouse click focuses the input before it is clicked
	fireEvent.focus( input );
	fireEvent.click( input );

	return container;
};

describe( 'DatePicker', () => {
	it( 'opens on the first click, and changes both the hour and minute', () => {
		const onChange = jest.fn();
		const time = openPicker( onChange ).querySelector( 'input[type="time"]' )!;

		fireEvent.change( time, { target: { value: '13:30' } } );

		expect( onChange ).toHaveBeenLastCalledWith( new Date( 2026, 5, 15, 13, 30 ) );
	} );

	it( 'keeps the calendar inside the row editor, so choosing a day does not close the editor', () => {
		const { container } = render(
			<ReplaceDate
				schema={ { column: 'post_date', type: 'date' } }
				replacement={ { column: 'post_date' } }
				disabled={ false }
				setReplacement={ jest.fn() }
				column={ {} as ResultColumn }
				context={ {} }
				fetchData={ () => Promise.resolve() }
				loadColumn={ () => Promise.resolve() }
			/>
		);

		fireEvent.focus( container.querySelector( 'input' )! );

		expect( container.querySelector( '.wpl-datepicker-popup' ) ).not.toBeNull();
	} );
} );
