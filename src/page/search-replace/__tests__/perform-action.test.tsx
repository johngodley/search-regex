import { render, screen, fireEvent, waitFor, act } from '@testing-library/react';
import { QueryClient, QueryClientProvider, onlineManager } from '@tanstack/react-query';
import { apiFetch } from '@wp-plugin-lib';
import { STATUS_COMPLETE, STATUS_FAILED } from '../../../lib/constants';
import { useMessageStore } from '../../../stores/message-store';
import { useSearchStore } from '../../../stores/search-store';
import SearchReplace from '../index';

jest.mock( '../../../wp-plugin-lib/api-fetch', () => ( { __esModule: true, default: jest.fn() } ) );
jest.mock( '../search-form', () => () => null );
jest.mock( '../../../lib/export', () => ( { saveExport: jest.fn() } ) );

const getButton = ( name: string ) => screen.getByRole( 'button', { name } ) as HTMLButtonElement;

describe( 'Performing an action over several requests', () => {
	it( 'counts the rows of every request, and continues from the cursor', async () => {
		const page = ( rows: number, progress: object ) => ( {
			results: [],
			totals: { matched_rows: 0, rows: 30 },
			progress: { rows, previous: false, ...progress },
		} );
		jest.mocked( apiFetch )
			.mockReset()
			.mockResolvedValueOnce( page( 25, { current: 0, next: 25, cursor: '0:25:30' } ) )
			.mockResolvedValueOnce( page( 5, { current: 25, next: false } ) );

		useSearchStore.getState().clearResults();
		useSearchStore.getState().setMode( 'advanced' );
		useSearchStore
			.getState()
			.setSearch( { searchPhrase: 'c.t', searchFlags: [ 'regex' ], replacement: 'dog', action: 'replace' } );

		render(
			<QueryClientProvider client={ new QueryClient() }>
				<SearchReplace />
			</QueryClientProvider>
		);
		fireEvent.click( getButton( 'Replace All' ) );

		await waitFor( () => expect( useSearchStore.getState().status ).toBe( STATUS_COMPLETE ), { timeout: 3000 } );
		expect( screen.queryByText( '30 rows.' ) ).not.toBeNull();
		expect( JSON.stringify( jest.mocked( apiFetch ).mock.calls[ 1 ] ) ).toContain( '0:25:30' );
		fireEvent.click( getButton( 'Finished!' ) );
	} );
} );

describe( 'Ending a bulk action', () => {
	const response = ( next: number | false, rows = 25 ) => ( {
		results: [],
		totals: { matched_rows: 30, rows: 30 },
		progress: { current: 0, rows, next, previous: false },
	} );

	function start() {
		useSearchStore.getState().clearResults();
		useSearchStore.getState().setReplaceAll( false );
		useSearchStore.getState().setIsSaving( false );
		useSearchStore.getState().setCanCancel( false );
		useSearchStore.getState().setMode( 'advanced' );
		useSearchStore.getState().setSearch( { searchPhrase: 'cat', replacement: 'dog', action: 'replace' } );

		render(
			<QueryClientProvider client={ new QueryClient() }>
				<SearchReplace />
			</QueryClientProvider>
		);
	}

	it( 'removes Cancel after the last of several requests', async () => {
		jest.mocked( apiFetch )
			.mockReset()
			.mockResolvedValueOnce( response( 25 ) )
			.mockResolvedValueOnce( response( false, 5 ) );
		start();
		fireEvent.click( getButton( 'Replace All' ) );

		await waitFor( () => expect( useSearchStore.getState().status ).toBe( STATUS_COMPLETE ), { timeout: 3000 } );
		expect( screen.queryByRole( 'button', { name: 'Cancel' } ) ).toBeNull();
		fireEvent.click( getButton( 'Finished!' ) );
	} );

	it( 'unlocks the form when a later request fails', async () => {
		// Errors are also written to the console
		const log = jest.spyOn( console, 'error' ).mockImplementation( () => {} );
		jest.mocked( apiFetch )
			.mockReset()
			.mockResolvedValueOnce( response( 25 ) )
			.mockRejectedValueOnce( new Error( 'no' ) );
		start();
		fireEvent.click( getButton( 'Replace All' ) );

		await waitFor( () => expect( jest.mocked( apiFetch ) ).toHaveBeenCalledTimes( 2 ), { timeout: 3000 } );
		await waitFor( () => expect( getButton( 'Search' ).disabled ).toBe( false ) );
		expect( screen.queryByRole( 'button', { name: 'Cancel' } ) ).toBeNull();
		log.mockRestore();
	} );

	it( 'does not start another action while a cancelled one is still writing', async () => {
		const answers: Array< ( value: unknown ) => void > = [];
		jest.mocked( apiFetch )
			.mockReset()
			.mockImplementation( () => new Promise( ( resolve ) => answers.push( resolve ) ) );
		start();

		fireEvent.click( getButton( 'Replace All' ) );
		await waitFor( () => expect( answers ).toHaveLength( 1 ) );
		fireEvent.click( getButton( 'Cancel' ) );
		expect( getButton( 'Replace All' ).disabled ).toBe( true );

		await act( async () => answers[ 0 ]!( response( false ) ) );
		await waitFor( () => expect( getButton( 'Replace All' ).disabled ).toBe( false ) );
	} );

	it( 'does not hold a save back while offline, to be sent after it is cancelled', async () => {
		jest.mocked( apiFetch )
			.mockReset()
			.mockImplementation( () => new Promise( () => {} ) );
		start();
		onlineManager.setOnline( false );

		fireEvent.click( getButton( 'Replace All' ) );
		await waitFor( () => expect( jest.mocked( apiFetch ) ).toHaveBeenCalledTimes( 1 ) );
		expect( useSearchStore.getState().pendingWrites ).toBe( 1 );

		onlineManager.setOnline( true );
		useSearchStore.getState().addPendingWrites( -1 );
		fireEvent.click( getButton( 'Cancel' ) );
	} );

	it( 'still lists failed rows after a later request fails', async () => {
		const log = jest.spyOn( console, 'error' ).mockImplementation( () => {} );
		jest.mocked( apiFetch )
			.mockReset()
			.mockResolvedValueOnce( {
				...response( 25 ),
				errors: [ { row_id: 3, source_name: 'Posts', title: 'Title', message: 'Reason' } ],
			} )
			.mockRejectedValueOnce( new Error( 'no' ) );
		start();
		fireEvent.click( getButton( 'Replace All' ) );

		await waitFor( () => expect( useSearchStore.getState().status ).toBe( STATUS_FAILED ), { timeout: 3000 } );
		expect( screen.queryByText( '1 row could not be changed:' ) ).not.toBeNull();
		log.mockRestore();
	} );

	it( 'ignores a cancelled search that replies during a replace', async () => {
		const answers: Array< ( value: unknown ) => void > = [];
		jest.mocked( apiFetch )
			.mockReset()
			.mockImplementation( () => new Promise( ( resolve ) => answers.push( resolve ) ) );
		start();

		fireEvent.click( getButton( 'Search' ) );
		await waitFor( () => expect( answers ).toHaveLength( 1 ) );
		fireEvent.click( getButton( 'Cancel' ) );
		fireEvent.click( getButton( 'Replace All' ) );
		await waitFor( () => expect( answers ).toHaveLength( 2 ) );
		await act( async () => answers[ 0 ]!( response( false ) ) );

		expect( useSearchStore.getState().status ).not.toBe( STATUS_COMPLETE );
		expect( screen.queryByRole( 'button', { name: 'Finished!' } ) ).toBeNull();
		expect( screen.queryByRole( 'button', { name: 'Cancel' } ) ).not.toBeNull();
		fireEvent.click( getButton( 'Cancel' ) );
		// An unanswered save would block the next test from starting one
		await act( async () => answers[ 1 ]!( response( false ) ) );
	} );
} );

describe( 'Rows that cannot be saved', () => {
	it( 'are listed from every request', async () => {
		const page = ( rowId: number, progress: object ) => ( {
			results: [],
			totals: { matched_rows: 0, rows: 30 },
			progress: { rows: 24, previous: false, ...progress },
			errors: [ { row_id: rowId, source_name: 'Posts', title: 'Title', message: `Reason ${ rowId }` } ],
		} );
		jest.mocked( apiFetch )
			.mockReset()
			.mockResolvedValueOnce( page( 3, { current: 0, next: 25, cursor: '0:25:30' } ) )
			.mockResolvedValueOnce( page( 27, { current: 25, next: false } ) );

		useSearchStore.getState().clearResults();
		useSearchStore.getState().setMode( 'advanced' );
		useSearchStore
			.getState()
			.setSearch( { searchPhrase: 'c.t', searchFlags: [ 'regex' ], replacement: 'dog', action: 'replace' } );

		render(
			<QueryClientProvider client={ new QueryClient() }>
				<SearchReplace />
			</QueryClientProvider>
		);
		fireEvent.click( getButton( 'Replace All' ) );

		await waitFor( () => expect( useSearchStore.getState().status ).toBe( STATUS_COMPLETE ), { timeout: 3000 } );
		expect( screen.queryByText( '2 rows could not be changed:' ) ).not.toBeNull();
		expect( screen.getAllByRole( 'listitem' ).map( ( item ) => item.textContent ) ).toEqual( [
			'Posts #3 (Title): Reason 3',
			'Posts #27 (Title): Reason 27',
		] );
		fireEvent.click( getButton( 'Finished!' ) );
		expect( useSearchStore.getState().failedRows ).toEqual( [] );
	} );
} );

describe( 'Performing a simple replacement over several requests', () => {
	it( 'keeps replacing, whatever action was chosen in advanced mode', async () => {
		const page = ( next: number | false ) => ( {
			results: [],
			totals: { matched_rows: 30, rows: 30 },
			progress: { rows: 15, previous: false, current: 0, next },
		} );
		jest.mocked( apiFetch ).mockReset().mockResolvedValueOnce( page( 25 ) ).mockResolvedValueOnce( page( false ) );

		useSearchStore.getState().clearResults();
		useSearchStore.getState().setMode( 'simple' );
		useSearchStore.getState().setSearch( { searchPhrase: 'cat', replacement: 'dog', action: 'delete' } );

		render(
			<QueryClientProvider client={ new QueryClient() }>
				<SearchReplace />
			</QueryClientProvider>
		);
		fireEvent.click( getButton( 'Replace All' ) );

		await waitFor( () => expect( useSearchStore.getState().status ).toBe( STATUS_COMPLETE ), { timeout: 3000 } );
		const second = JSON.stringify( jest.mocked( apiFetch ).mock.calls[ 1 ] );
		expect( second ).toContain( 'replace' );
		expect( second ).not.toContain( 'delete' );
		fireEvent.click( getButton( 'Finished!' ) );
	} );
} );

describe( 'Modifying categories and tags', () => {
	it.each( [
		[ 'a category with nothing chosen', [ { column: 'category' } ], true ],
		[ 'a tag with an empty list', [ { column: 'post_tag', values: [] } ], true ],
		[ 'a title, but no category', [ { column: 'post_title' }, { column: 'category', values: [] } ], true ],
		[ 'a chosen category', [ { column: 'category', values: [ '5' ] } ], false ],
		[ 'only a title', [ { column: 'post_title' } ], false ],
	] )( 'checks Replace All for %s', ( _name, actionOption, disabled ) => {
		useSearchStore.getState().clearResults();
		useSearchStore.getState().setReplaceAll( false );
		useSearchStore.getState().setIsSaving( false );
		useSearchStore.getState().setMode( 'advanced' );
		useSearchStore.getState().setSearch( { action: 'modify', actionOption } as object );

		render(
			<QueryClientProvider client={ new QueryClient() }>
				<SearchReplace />
			</QueryClientProvider>
		);

		expect( getButton( 'Replace All' ).disabled ).toBe( disabled );
	} );
} );

describe( 'Performing an action that finishes in one request', () => {
	beforeEach( () => {
		jest.mocked( apiFetch ).mockResolvedValue( {
			results: [],
			totals: { matched_rows: 1, rows: 1 },
			progress: { current: 0, rows: 1, next: false, previous: false },
		} );
	} );

	it.each( [
		[ 'replace', 'Replace All' ],
		[ 'export', 'Export Matches' ],
	] )( 'shows that a %s has finished, and waits for this to be dismissed', async ( action, label ) => {
		useSearchStore.getState().clearResults();
		useSearchStore.getState().setMode( 'advanced' );
		useSearchStore.getState().setSearch( { searchPhrase: 'cat', replacement: 'dog', action } );

		render(
			<QueryClientProvider client={ new QueryClient() }>
				<SearchReplace />
			</QueryClientProvider>
		);
		fireEvent.click( getButton( label ) );

		await waitFor( () => expect( useSearchStore.getState().status ).toBe( STATUS_COMPLETE ) );
		expect( screen.queryByText( /No matching results/ ) ).toBeNull();
		expect( screen.queryByText( '100%' ) ).not.toBeNull();

		// A search from here would be treated as more of the same action, and saved
		expect( getButton( 'Search' ).disabled ).toBe( true );

		fireEvent.click( getButton( 'Finished!' ) );
		expect( getButton( 'Search' ).disabled ).toBe( false );
		expect( screen.queryByText( '100%' ) ).toBeNull();
	} );
} );

describe( 'Cancelling before the first response', () => {
	const response = ( next: number | false, results: unknown[] = [] ) => ( {
		results,
		totals: { matched_rows: 30, rows: 30 },
		progress: { current: 0, rows: 25, next, previous: false },
	} );

	// Each request waits until it is answered
	function holdRequests() {
		const answers: Array< { resolve: ( value: unknown ) => void; reject: ( error: Error ) => void } > = [];

		jest.mocked( apiFetch )
			.mockReset()
			.mockImplementation( () => new Promise( ( resolve, reject ) => answers.push( { resolve, reject } ) ) );

		return answers;
	}

	function start( action: string ) {
		// A failed test must not leave the form busy for the next one
		useSearchStore.getState().clearResults();
		useSearchStore.getState().setReplaceAll( false );
		useSearchStore.getState().setIsSaving( false );
		useSearchStore.getState().setMode( 'advanced' );
		useSearchStore.getState().setSearch( { searchPhrase: 'cat', replacement: 'dog', action } );

		render(
			<QueryClientProvider client={ new QueryClient() }>
				<SearchReplace />
			</QueryClientProvider>
		);
	}

	async function cancelThenReply( reply: ( answer: ReturnType< typeof holdRequests >[ number ] ) => void ) {
		const answers = holdRequests();
		start( 'replace' );

		fireEvent.click( getButton( 'Replace All' ) );
		await waitFor( () => expect( answers ).toHaveLength( 1 ) );
		fireEvent.click( getButton( 'Cancel' ) );
		await act( async () => reply( answers[ 0 ]! ) );

		expect( useSearchStore.getState().status ).toBeNull();
		expect( getButton( 'Search' ).disabled ).toBe( false );
	}

	it( 'ignores a response that arrives afterwards', async () => {
		await cancelThenReply( ( answer ) => answer.resolve( response( 25 ) ) );
	} );

	it( 'stays unlocked when an error arrives afterwards, and still reports it', async () => {
		// Errors are also written to the console
		const log = jest.spyOn( console, 'error' ).mockImplementation( () => {} );
		const error = new Error( 'no' );

		await cancelThenReply( ( answer ) => answer.reject( error ) );

		expect( useMessageStore.getState().errors ).toContain( error );
		log.mockRestore();
	} );

	it( 'does not add the cancelled rows to the next export', async () => {
		const answers = holdRequests();
		start( 'export' );

		fireEvent.click( getButton( 'Export Matches' ) );
		await waitFor( () => expect( answers ).toHaveLength( 1 ) );
		fireEvent.click( getButton( 'Cancel' ) );
		fireEvent.click( getButton( 'Export Matches' ) );
		await waitFor( () => expect( answers ).toHaveLength( 2 ) );
		await act( async () => answers[ 0 ]!.resolve( response( false, [ 'cancelled' ] ) ) );
		await act( async () => answers[ 1 ]!.resolve( response( false, [ 'wanted' ] ) ) );

		await waitFor( () => expect( useSearchStore.getState().status ).toBe( STATUS_COMPLETE ) );
		expect( useSearchStore.getState().exportData ).toEqual( [ 'wanted' ] );
	} );
} );
