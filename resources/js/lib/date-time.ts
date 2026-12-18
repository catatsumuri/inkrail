import { usePage } from '@inertiajs/react';

/**
 * Format dates in the application's business time zone, labelled with its name.
 */
export function useDateTimeFormat() {
    const { locale, businessTimezone } = usePage().props;
    const options: Intl.DateTimeFormatOptions = {
        timeZone: businessTimezone,
        year: 'numeric',
        month: 'short',
        day: 'numeric',
        timeZoneName: 'short',
    };
    const dateFormat = new Intl.DateTimeFormat(locale, options);
    const dateTimeFormat = new Intl.DateTimeFormat(locale, {
        ...options,
        hour: 'numeric',
        minute: '2-digit',
    });

    return {
        formatDate: (date: string) => dateFormat.format(new Date(date)),
        formatDateTime: (date: string) => dateTimeFormat.format(new Date(date)),
    };
}

/**
 * Convert a timestamp to a `datetime-local` input value in the given time zone.
 */
export function toDateTimeLocalValue(date: string, timeZone: string): string {
    const parts = Object.fromEntries(
        new Intl.DateTimeFormat('en-US', {
            timeZone,
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
            hour: '2-digit',
            minute: '2-digit',
            hourCycle: 'h23',
        })
            .formatToParts(new Date(date))
            .map(({ type, value }) => [type, value]),
    );

    return `${parts.year}-${parts.month}-${parts.day}T${parts.hour}:${parts.minute}`;
}
