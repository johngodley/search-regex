import { useState, FormEvent } from 'react';
import { __ } from '@wordpress/i18n';
import { Table, TableRow, Select } from '@wp-plugin-components';
import { useSettings, useSaveSettings } from '../../hooks/use-settings';
import { usePresets } from '../../hooks/use-presets';
import type { SettingsValues } from '../../lib/api-schemas';

interface RestApiOption {
	value: number;
	label: string;
}

export const getRestApi = (): RestApiOption[] => [
	{ value: 0, label: __( 'Default REST API', 'search-regex' ) },
	{ value: 1, label: __( 'Raw REST API', 'search-regex' ) },
	{ value: 3, label: __( 'Relative REST API', 'search-regex' ) },
];

function OptionsForm() {
	const { data: values } = useSettings() as { data: SettingsValues | undefined };
	const { mutate: saveSettings, isPending } = useSaveSettings();
	const { data: presets = [] } = usePresets();

	// Single selection representing the startup behaviour – either a mode
	// (simple/advanced) or a specific preset id.
	const [ startupSelection, setStartupSelection ] = useState< string >( () => {
		if ( ! values ) {
			return 'advanced';
		}

		if ( values.startupMode === 'preset' && values.startupPreset ) {
			return values.startupPreset;
		}

		return values.startupMode;
	} );
	const [ restApi, setApi ] = useState< number >( values?.rest_api ?? 0 );
	const [ agentReplace, setAgentReplace ] = useState< boolean >( values?.agentReplace ?? false );

	function onSubmit( ev: FormEvent< HTMLFormElement > ) {
		ev.preventDefault();

		let startupMode: SettingsValues[ 'startupMode' ] = 'advanced';
		let startupPreset: string | undefined;

		if ( startupSelection === 'simple' || startupSelection === 'advanced' ) {
			startupMode = startupSelection;
			startupPreset = '';
		} else {
			startupMode = 'preset';
			startupPreset = startupSelection;
		}

		saveSettings( {
			startupMode,
			// Always send startupPreset so the server state stays consistent
			startupPreset,
			rest_api: restApi,
			agentReplace,
		} );
	}

	if ( ! values ) {
		return null;
	}

	return (
		<form onSubmit={ onSubmit }>
			<Table className="form-table">
				<TableRow title={ __( 'Startup Mode', 'search-regex' ) }>
					<>
						<Select
							items={ [
								{ value: 'simple', label: __( 'Simple', 'search-regex' ) },
								{ value: 'advanced', label: __( 'Advanced', 'search-regex' ) },
								...presets.map( ( preset ) => ( {
									value: String( preset.id ),
									label: preset.name,
								} ) ),
							] }
							name="startupMode"
							value={ startupSelection }
							onChange={ ( ev: React.ChangeEvent< HTMLSelectElement > ) =>
								setStartupSelection( ev.target.value )
							}
						/>
						<p className="sub">
							{ __(
								'Choose which mode Search Regex should start in. You can still switch modes in the UI.',
								'search-regex'
							) }
						</p>
					</>
				</TableRow>

				<TableRow title={ __( 'REST API', 'search-regex' ) }>
					<Select
						items={ getRestApi().map( ( item ) => ( { value: String( item.value ), label: item.label } ) ) }
						name="rest_api"
						onChange={ ( ev: React.ChangeEvent< HTMLSelectElement > ) =>
							setApi( parseInt( ev.target.value, 10 ) )
						}
						value={ String( restApi ) }
					/>
					&nbsp;
					<p className="sub">
						{ __( "How Search Regex uses the REST API - don't change unless necessary", 'search-regex' ) }
					</p>
				</TableRow>

				<TableRow title={ __( 'AI Agents', 'search-regex' ) }>
					<label htmlFor="agentReplace">
						<input
							type="checkbox"
							id="agentReplace"
							name="agentReplace"
							checked={ agentReplace }
							onChange={ ( ev: React.ChangeEvent< HTMLInputElement > ) =>
								setAgentReplace( ev.target.checked )
							}
						/>
						{ __( 'Allow AI agents to replace data', 'search-regex' ) }
					</label>
					<p className="sub">
						{ __(
							'Agents connected to this site can always search and preview, with the same access as the user they are connected as. Enable this to also let them make replacements. Requires WordPress 6.9 or later.',
							'search-regex'
						) }
					</p>
				</TableRow>
			</Table>

			<input
				className="button-primary"
				type="submit"
				name="update"
				value={ __( 'Update', 'search-regex' ) }
				disabled={ isPending }
			/>
		</form>
	);
}

export default OptionsForm;
