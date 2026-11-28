/**
 * DST-safe timezone helpers using Temporal.ZonedDateTime (with conditional polyfill).
 */
export async function ensureTemporal() {
    if (typeof Temporal === 'undefined') {
        const mod = await import('https://esm.sh/temporal-polyfill');
        globalThis.Temporal = mod.Temporal;
    }
}

/**
 * Converts a local "YYYY-MM-DDTHH:MM" string in an IANA timezone to UTC "YYYY-MM-DD HH:MM:SS".
 */
export function localInputToUtcSql(localDateTime, timeZone) {
    if (!localDateTime) return null;
    const zdt = Temporal.ZonedDateTime.from(`${localDateTime}[${timeZone}]`, {
        disambiguation: 'compatible',
    });
    const utc = zdt.withTimeZone('UTC');
    return `${utc.toPlainDate().toString()} ${utc.toPlainTime().toString({ smallestUnit: 'second' })}`;
}

/**
 * Parses a MariaDB UTC "YYYY-MM-DD HH:MM:SS" string into a ZonedDateTime in the target zone.
 */
export function utcSqlToZoned(utcSql, timeZone) {
    const iso = utcSql.replace(' ', 'T') + 'Z';
    return Temporal.Instant.from(iso).toZonedDateTimeISO(timeZone);
}

/**
 * Returns the YYYY-MM-DD date string for a UTC SQL timestamp in the target timezone.
 */
export function utcSqlToLocalDate(utcSql, timeZone) {
    return utcSqlToZoned(utcSql, timeZone).toPlainDate().toString();
}

/**
 * Formats a UTC SQL timestamp as localized short time (e.g. "14:30").
 */
export function formatUtcSqlTime(utcSql, timeZone) {
    return utcSqlToZoned(utcSql, timeZone).toLocaleString(undefined, {
        hour: '2-digit',
        minute: '2-digit',
    });
}

/**
 * Converts a MariaDB UTC SQL timestamp to "YYYY-MM-DDTHH:MM" for <input type="datetime-local">.
 */
export function utcSqlToLocalInput(utcSql, timeZone) {
    const zdt = utcSqlToZoned(utcSql, timeZone);
    return `${zdt.toPlainDate().toString()}T${zdt.toPlainTime().toString({ smallestUnit: 'minute' })}`;
}
