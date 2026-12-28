import Options from '../options';
import Support from '../support';
import PresetManagement from '../preset-management';
import SearchReplace from '../search-replace';
import { useSearchStore } from '../../stores/search-store';

interface PageContentProps {
	page: string;
}

function PageContent( { page }: PageContentProps ) {
	const isSaving = useSearchStore( ( state ) => state.isSaving );
	const isSearch = ! [ 'support', 'options', 'presets' ].includes( page );

	return (
		<>
			{ page === 'support' && <Support /> }
			{ page === 'options' && <Options /> }
			{ page === 'presets' && <PresetManagement /> }

			{ /* A bulk action stays mounted until it is finished, or its requests would be lost and then repeated */ }
			{ ( isSearch || isSaving ) && (
				<div hidden={ ! isSearch }>
					<SearchReplace />
				</div>
			) }
		</>
	);
}

export default PageContent;
