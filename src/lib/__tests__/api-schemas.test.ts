import { settingsResponseSchema } from '../api-schemas';

describe( 'settingsResponseSchema', () => {
	const settings = { support: false, rest_api: 0, startupMode: 'simple', startupPreset: '', agentReplace: true };

	// The server default is 0, until an update notice is dismissed
	it.each( [ 0, '3.5', false ] )( 'accepts an update_notice of %p', ( updateNotice ) => {
		const response = { settings: { ...settings, update_notice: updateNotice } };

		expect( settingsResponseSchema.parse( response ) ).toEqual( response );
	} );
} );
