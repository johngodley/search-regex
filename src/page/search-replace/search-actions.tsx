import { __ } from '@wordpress/i18n';
import { Spinner, Button } from '@wp-plugin-components';
import { STATUS_IN_PROGRESS, STATUS_FAILED, STATUS_COMPLETE } from '../../lib/constants';
import {
	useSearchStore,
	convertToSearchTotals,
	convertToSearchProgress,
	convertToResults,
} from '../../stores/search-store';
import { useSearch } from '../../hooks/use-search';

interface ActionOption {
	length?: number;
	hook?: string;
}

interface ModifyOption {
	column: string;
	values?: string[];
}

// A category or tag change with nothing chosen does nothing
function isMissingTerms( options: ModifyOption[] ): boolean {
	return options.some(
		( { column, values } ) => ( column === 'category' || column === 'post_tag' ) && ! values?.length
	);
}

function isPerformReady( action: string, actionOption: ActionOption, replacement: string | null ): boolean {
	if ( action === 'replace' && replacement === null ) {
		return true;
	}

	if ( action === 'replace' && replacement !== null && replacement.length > 0 ) {
		return true;
	}

	if ( action === 'delete' ) {
		return true;
	}

	if ( action === 'modify' ) {
		return Array.isArray( actionOption ) && actionOption.length > 0 && ! isMissingTerms( actionOption );
	}

	if ( action === 'action' ) {
		return actionOption.hook !== undefined && actionOption.hook.length > 0;
	}

	if ( action === 'export' || action === 'global' ) {
		return true;
	}

	return false;
}

function getPerformButton( action: string ): string {
	if ( action === 'delete' ) {
		return __( 'Delete Matching Rows', 'search-regex' );
	}

	if ( action === 'export' ) {
		return __( 'Export Matches', 'search-regex' );
	}

	if ( action === 'action' ) {
		return __( 'Run Action', 'search-regex' );
	}

	return __( 'Replace All', 'search-regex' );
}

function SearchActions() {
	const search = useSearchStore( ( state ) => state.search );
	const canCancel = useSearchStore( ( state ) => state.canCancel );
	const resultsDirty = useSearchStore( ( state ) => state.resultsDirty );
	const isBusy = useSearchStore( ( state ) => state.isBusy );
	// A cancelled request may still be changing data, and a new action must not overlap it
	const isStillWriting = useSearchStore( ( state ) => state.pendingWrites > 0 && ! state.isBusy );
	const isSavingRow = useSearchStore( ( state ) => state.pendingRowWrites > 0 );
	const setStatus = useSearchStore( ( state ) => state.setStatus );
	const setResults = useSearchStore( ( state ) => state.setResults );
	const clearExportData = useSearchStore( ( state ) => state.clearExportData );
	const addFailedRows = useSearchStore( ( state ) => state.addFailedRows );
	const clearFailedRows = useSearchStore( ( state ) => state.clearFailedRows );
	const setTotals = useSearchStore( ( state ) => state.setTotals );
	const setProgress = useSearchStore( ( state ) => state.setProgress );
	const setIsSaving = useSearchStore( ( state ) => state.setIsSaving );
	const setCanCancel = useSearchStore( ( state ) => state.setCanCancel );
	const setReplaceAll = useSearchStore( ( state ) => state.setReplaceAll );
	const setRunningSearch = useSearchStore( ( state ) => state.setRunningSearch );
	const setShowLoading = useSearchStore( ( state ) => state.setShowLoading );
	const mode = useSearchStore( ( state ) => state.mode );

	const { action: rawAction = '', actionOption = {}, replacement = null } = search;
	const effectiveAction = mode === 'simple' ? 'replace' : rawAction;
	const effectiveActionOption = mode === 'simple' ? {} : ( actionOption as ActionOption );
	const performMutation = useSearch();

	const handlePerform = () => {
		// Show confirmation dialog for destructive delete action
		if ( effectiveAction === 'delete' ) {
			/* eslint-disable no-alert */
			if ( ! confirm( __( 'Are you sure you want to delete all matching rows?', 'search-regex' ) ) ) {
				/* eslint-enable no-alert */
				return;
			}
		}

		setIsSaving( true );
		setCanCancel( true );
		setReplaceAll( true );
		setStatus( STATUS_IN_PROGRESS );
		// Reset progress to initial state for new replace operation
		setProgress( { next: false } );
		setTotals( { matched_rows: 0, rows: 0 } );
		clearExportData();
		clearFailedRows();

		// A new object, so it identifies this run
		const payload = mode === 'simple' ? { ...search, action: 'replace', actionOption: {} } : { ...search };
		setRunningSearch( payload );

		performMutation.mutate(
			{
				...payload,
				page: 0,
				save: true,
			},
			{
				onSuccess: ( data ) => {
					// Cancelled while waiting. Continuing would leave the form locked, with nothing to finish the run
					if ( ! useSearchStore.getState().isSaving ) {
						return;
					}

					// Convert API results (number row_id) to Result[] (string row_id)
					// Export results are accumulated in useSearch and data.results is empty for exports
					setResults( convertToResults( data.results ) );
					setTotals( convertToSearchTotals( data.totals ) );
					addFailedRows( data.errors ?? [] );
					setProgress( { ...convertToSearchProgress( data.progress ), matched: data.progress.rows ?? 0 } );

					// For regex searches, keep status as IN_PROGRESS if there are more pages
					// The sliding window in ReplaceProgress will handle the rest
					const hasMorePages = data.progress.next !== false;
					if ( hasMorePages ) {
						// Keep status as IN_PROGRESS so ReplaceProgress sliding window continues
						setStatus( STATUS_IN_PROGRESS );
					} else {
						// All done. ReplaceProgress stays until the user clicks Finished, which clears the
						// other flags. Until then we are still busy, as a search would be saved
						setStatus( data.status ?? STATUS_COMPLETE );
						setCanCancel( false );
					}
				},
				onError: () => {
					if ( ! useSearchStore.getState().isSaving ) {
						return;
					}

					setStatus( STATUS_FAILED );
					setIsSaving( false );
					setCanCancel( false );
					setReplaceAll( false );
				},
			}
		);
	};

	const handleCancel = () => {
		// Any reply still to come belongs to nothing
		setRunningSearch( null );
		setShowLoading( false );
		setCanCancel( false );
		setIsSaving( false );
		setReplaceAll( false );
		setStatus( null );
	};

	return (
		<div className="searchregex-search__action">
			<Button isPrimary isSubmit disabled={ isBusy } name="search">
				{ resultsDirty ? __( 'Refresh', 'search-regex' ) : __( 'Search', 'search-regex' ) }
			</Button>

			{ effectiveAction !== '' && (
				<Button
					isDestructive
					disabled={
						! isPerformReady( effectiveAction, effectiveActionOption, replacement ) ||
						isBusy ||
						isStillWriting ||
						isSavingRow
					}
					onClick={ handlePerform }
				>
					{ getPerformButton( effectiveAction ) }
				</Button>
			) }

			{ isStillWriting && (
				<>
					&nbsp;
					<span>{ __( 'Waiting for the cancelled action to finish…', 'search-regex' ) }</span>
					<Spinner />
				</>
			) }

			{ isBusy && canCancel && (
				<>
					&nbsp;
					<Button isDestructive onClick={ handleCancel }>
						{ __( 'Cancel', 'search-regex' ) }
					</Button>
					<Spinner />
				</>
			) }
		</div>
	);
}

export default SearchActions;
