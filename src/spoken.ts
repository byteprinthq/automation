// Copied by publish/speed/spoken.sh, change it there.
import { useQuery } from '@tanstack/react-query';
import { useCallback, useEffect, useSyncExternalStore } from 'react';
import ui from 'virtual:words';

type Texts = { [key: string]: string | Texts };
const groups: Record<string, Record<string, () => Promise<unknown>>> = { ui };
const page = window as unknown as { PterodactylUser?: { language?: string }; SiteConfiguration?: { locale?: string } };

const here = new Map<string, Texts>();
const wanted = new Set<string>();
const listeners = new Set<() => void>();
const listen = (tell: () => void) => {
    listeners.add(tell);
    return () => void listeners.delete(tell);
};
/** One file for each language, beside this one. While it cannot be had it is asked for again, more and more slowly. */
function bring(group: string, language: string, wait = 1000): void {
    const name = `${group}/${language}`;
    if (here.has(name) || (wait === 1000 && wanted.has(name))) return;
    wanted.add(name);
    groups[group][language]().then(
        (texts) => {
            here.set(name, texts as Texts);
            listeners.forEach((tell) => tell());
        },
        () => setTimeout(() => bring(group, language, Math.min(wait * 2, 60_000)), wait)
    );
}

/** Like the panel: a name inside a list may have dots itself ('servers.see.name'), so every place to cut is tried. */
const find = (texts: Texts, key: string): string | undefined => {
    const whole = texts[key];
    if (typeof whole === 'string') return whole;
    for (let dot = key.indexOf('.'); dot > 0; dot = key.indexOf('.', dot + 1)) {
        const inside = texts[key.slice(0, dot)];
        const found = typeof inside === 'object' ? find(inside, key.slice(dot + 1)) : undefined;
        if (found !== undefined) return found;
    }
    return undefined;
};

/**
 * The panel's hook of the same name, with the same answer, but from the files of the build (scripts/lang.mjs): the panel is never
 * started for words. `show` writes a value. Until they are here it says nothing, never the names of words. English stands in for what a language does not have.
 */
export function useExtensionTranslation(group = 'ui'): { locale: string; ready: boolean; t(key: string, values?: Record<string, string | number>, show?: (value: string | number) => string): string } {
    // Only listens: the account may change its language while the panel is open. Nobody is signed in on some pages.
    const { data } = useQuery<{ language?: string } | undefined>({ queryKey: ['account', 'current-user'], enabled: false });
    const locale = data?.language || page.PterodactylUser?.language || page.SiteConfiguration?.locale || 'en';
    const short = locale.slice(0, 2).toLowerCase();
    const language = groups[group][short] ? short : 'en';
    const texts = useSyncExternalStore(listen, () => here.get(`${group}/${language}`));
    useEffect(() => bring(group, language), [group, language]);
    const t = useCallback(
        (key: string, values: Record<string, string | number> = {}, show: (value: string | number) => string = String) => {
            if (!texts) return '';
            const forms = typeof values.count === 'number' ? [...(values.count === 0 ? ['zero'] : []), new Intl.PluralRules(locale).select(values.count)] : [];
            const said = forms.map((form) => find(texts, `${key}_${form}`)).find((one) => one !== undefined) ?? find(texts, key) ?? key;
            return said.replace(/\{\{([\w.-]+)\}\}/g, (all, name: string) => (name in values ? show(values[name] ?? '') : all));
        },
        [texts, locale]
    );

    return { locale, ready: !!texts, t };
}
