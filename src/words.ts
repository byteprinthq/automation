import { problem } from './api';
import { useExtensionTranslation } from './spoken';

/** The words of resources/lang/<language>/ui.php, from the build. Text for people never stands in the code. Nothing is written until they are here. */
export function useWords() {
    const { t, locale, ready } = useExtensionTranslation('ui');
    // The panel itself stays left to right in every language; an extension for languages may turn it, and then this changes nothing.
    const dir = /^(ar|fa|he|ur)/.test(locale) ? ('rtl' as const) : undefined;
    return { t, locale, dir, loaded: ready, problem: (error: unknown) => problem(t, error) };
}

const steps: [Intl.RelativeTimeFormatUnit, number][] = [
    ['year', 31_536_000],
    ['month', 2_592_000],
    ['day', 86_400],
    ['hour', 3600],
    ['minute', 60],
];

/** One way to write numbers and times in every language: 04:00, never 4 AM, and the digits the panel uses. */
const plain = (locale: string) => new Intl.Locale(locale, { numberingSystem: 'latn', hourCycle: 'h23' }).toString();

/** "3 hours ago", "in 13 days", in the language of the reader. */
export function ago(date: string, locale: string): string {
    const seconds = (new Date(date).getTime() - Date.now()) / 1000;
    const format = new Intl.RelativeTimeFormat(plain(locale), { numeric: 'auto' });
    const [unit, size] = steps.find(([, size]) => Math.abs(seconds) >= size) ?? ['second', 1];
    return format.format(Math.round(seconds / size), unit);
}

export const exactly = (date: string, locale: string, zone?: string) =>
    new Intl.DateTimeFormat(plain(locale), { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit', hourCycle: 'h23', timeZone: zone }).format(new Date(date));

/** The same with its time zone, for a time somebody plans with. */
export const planned = (date: string, locale: string, zone: string) => `${exactly(date, locale, zone)} (${apart(zone)})`;

/** For the beginning of a sentence, or for a word that is no longer at the beginning. */
export const first = (text: string, locale: string, big = true) => (big ? text.charAt(0).toLocaleUpperCase(locale) : text.charAt(0).toLocaleLowerCase(locale)) + text.slice(1);

/** Sunday is 0. 4 January 2026 was one. */
export const weekday = (day: number, locale: string, form: 'long' | 'short' = 'long') => new Intl.DateTimeFormat(plain(locale), { weekday: form, timeZone: 'UTC' }).format(new Date(Date.UTC(2026, 0, 4 + day)));

/** "04:00" as the reader writes it. */
export const clock = (time: string, locale: string) => {
    const [hour, minute] = time.split(':').map(Number);
    return new Intl.DateTimeFormat(plain(locale), { hour: '2-digit', minute: '2-digit', hourCycle: 'h23', timeZone: 'UTC' }).format(new Date(Date.UTC(2026, 0, 4, hour, minute)));
};

export const list = (all: string[], locale: string) => new Intl.ListFormat(locale, { type: 'conjunction' }).format(all);

/** "90 minutes", "2 hours", "1 day": the largest unit that needs no fraction, with the right plural in every language. */
export function span(seconds: number, locale: string, form: 'long' | 'short' = 'long'): string {
    const [unit, size] = ([['day', 86_400], ['hour', 3600], ['minute', 60]] as const).find(([, size]) => seconds >= size && seconds % size === 0) ?? (['second', 1] as const);
    return new Intl.NumberFormat(plain(locale), { style: 'unit', unit, unitDisplay: form }).format(seconds / size);
}

/** How long something took: "1 min 20 sec". */
export function lasted(seconds: number, locale: string): string {
    const part = (value: number, unit: string) => new Intl.NumberFormat(plain(locale), { style: 'unit', unit, unitDisplay: 'short' }).format(value);
    if (seconds < 60) return part(Math.max(0, Math.round(seconds)), 'second');
    const minutes = Math.floor(seconds / 60);
    return minutes < 60 ? `${part(minutes, 'minute')} ${part(Math.round(seconds % 60), 'second')}` : `${part(Math.floor(minutes / 60), 'hour')} ${part(minutes % 60, 'minute')}`;
}

export const percent = (value: number, locale: string) => new Intl.NumberFormat(plain(locale), { style: 'percent' }).format(value / 100);

/** A name from outside stands in a sentence without turning its direction. */
export const apart = (name: string) => `\u2068${name}\u2069`;

/** The time zones the browser knows, and the one that is chosen even if it does not. */
export const zones = (chosen: string): string[] => {
    const all = ['UTC', ...Intl.supportedValuesOf('timeZone')];
    return all.includes(chosen) || !chosen ? all : [chosen, ...all];
};

export const here = () => Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC';
