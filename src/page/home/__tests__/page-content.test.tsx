import { render, act } from '@testing-library/react';
import { useSearchStore } from '../../../stores/search-store';
import { STATUS_COMPLETE, STATUS_IN_PROGRESS } from '../../../lib/constants';
import PageContent from '../page-content';

const mockMounted = jest.fn();
const mockUnmounted = jest.fn();

jest.mock( '../../options', () => () => null );
jest.mock( '../../support', () => () => null );
jest.mock( '../../preset-management', () => () => null );
jest.mock( '../../search-replace', () => {
	const { useEffect } = jest.requireActual( 'react' );

	return function MockSearchReplace() {
		useEffect( () => {
			mockMounted();
			return () => {
				mockUnmounted();
			};
		}, [] );

		return null;
	};
} );

describe( 'PageContent', () => {
	it( 'keeps a bulk action mounted while another tab is shown, until it is finished', () => {
		useSearchStore.getState().setIsSaving( true );
		const { rerender } = render( <PageContent page="search" /> );

		rerender( <PageContent page="options" /> );
		rerender( <PageContent page="search" /> );
		expect( mockMounted ).toHaveBeenCalledTimes( 1 );
		expect( mockUnmounted ).not.toHaveBeenCalled();

		rerender( <PageContent page="options" /> );
		act( () => useSearchStore.getState().setIsSaving( false ) );
		expect( mockUnmounted ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'keeps a search mounted while another tab is shown', () => {
		mockUnmounted.mockClear();
		useSearchStore.getState().setStatus( STATUS_IN_PROGRESS );
		const { rerender } = render( <PageContent page="search" /> );

		rerender( <PageContent page="options" /> );
		expect( mockUnmounted ).not.toHaveBeenCalled();

		act( () => useSearchStore.getState().setStatus( STATUS_COMPLETE ) );
		expect( mockUnmounted ).toHaveBeenCalledTimes( 1 );
	} );
} );
