/**
 * Read a date from a search or preset. Older bookmarks have a UTC timezone, but the server compares the date and time as
 * written, so it is read in the same way here.
 *
 * @param value Date or date string.
 * @return Date in the browser's timezone.
 */
export function parseDateValue( value: string | number | Date ): Date {
	return new Date( typeof value === 'string' ? value.replace( /(\.\d+)?(Z|\+00:00)$/, '' ) : value );
}

/**
 * Format a picked date as it was picked, without a timezone. The server compares and saves exactly this date and time, so
 * `toISOString()` cannot be used: it converts to UTC.
 *
 * @param date Date in the browser's timezone.
 * @return Date such as `2026-06-15T13:00:00`, which `new Date()` reads back as the same local time.
 */
export function toLocalDateString( date: Date ): string {
	const pad = ( value: number, length = 2 ) => String( value ).padStart( length, '0' );
	const day = `${ pad( date.getFullYear(), 4 ) }-${ pad( date.getMonth() + 1 ) }-${ pad( date.getDate() ) }`;

	return `${ day }T${ pad( date.getHours() ) }:${ pad( date.getMinutes() ) }:${ pad( date.getSeconds() ) }`;
}
