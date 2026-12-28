import Options from '../options';
import Support from '../support';
import PresetManagement from '../preset-management';
import SearchReplace from '../search-replace';
import { useSearchStore } from '../../stores/search-store';

interface PageContentProps {
	page: string;
}

function PageContent( { page }: PageContentProps ) {
	const isRunning = useSearchStore( ( state ) => state.isSaving || state.isBusy );
	const isSearch = ! [ 'support', 'options', 'presets' ].includes( page );

	return (
		<>
			{ page === 'support' && <Support /> }
			{ page === 'options' && <Options /> }
			{ page === 'presets' && <PresetManagement /> }

			{ /* Stays mounted while running, or replies would be lost, leaving it locked or repeating changes */ }
			{ ( isSearch || isRunning ) && (
				<div hidden={ ! isSearch }>
					<SearchReplace />
				</div>
			) }
		</>
	);
}

export default PageContent;
