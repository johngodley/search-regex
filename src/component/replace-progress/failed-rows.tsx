import { __, _n, sprintf } from '@wordpress/i18n';
import { useSearchStore } from '../../stores/search-store';
import './style.scss';

// Enough to work with, without filling the page when every row fails
const MAX_FAILED_ROWS = 100;

function FailedRows(): JSX.Element | null {
	const failedRows = useSearchStore( ( state ) => state.failedRows );
	const count = failedRows.length;

	if ( count === 0 ) {
		return null;
	}

	return (
		<div className="searchregex-replaceall searchregex-replaceall__failed">
			<p>
				{ sprintf(
					/* translators: %s: number of rows */
					_n( '%s row could not be changed:', '%s rows could not be changed:', count, 'search-regex' ),
					new Intl.NumberFormat( SearchRegexi10n.locale ).format( count )
				) }
			</p>
			<ul>
				{ failedRows.slice( 0, MAX_FAILED_ROWS ).map( ( row ) => (
					<li key={ `${ row.source_name }-${ row.row_id }` }>
						<strong>{ `${ row.source_name } #${ row.row_id }` }</strong>
						{ row.title ? ` (${ row.title })` : '' }
						{ `: ${ row.message }` }
					</li>
				) ) }
			</ul>
			{ count > MAX_FAILED_ROWS && (
				<p>
					{ sprintf(
						/* translators: %s: number of rows not shown */
						__( 'And %s more.', 'search-regex' ),
						new Intl.NumberFormat( SearchRegexi10n.locale ).format( count - MAX_FAILED_ROWS )
					) }
				</p>
			) }
		</div>
	);
}

export default FailedRows;
