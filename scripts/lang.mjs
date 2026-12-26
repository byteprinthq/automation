// The words of resources/lang/<language>/<group>.php as files of the build, one for each language, so that a page never starts the panel to ask for them.
// import words from 'virtual:words' gives { en: () => Promise<texts>, ... }. A word that is missing in a language is the English one.
import { existsSync, readdirSync, readFileSync } from 'node:fs';

/** Reads "return [...]" of PHP: lists of names with texts and lists in them, nothing else. */
export function php(text) {
    let at = text.search(/return\s*\[/) + 'return'.length;
    const stop = (why) => {
        throw new Error(`${why} at line ${text.slice(0, at).split('\n').length}`);
    };
    const space = () => {
        const gone = /^(?:\s+|\/\/[^\n]*|#[^\n]*|\/\*[\s\S]*?\*\/)*/.exec(text.slice(at))[0];
        at += gone.length;
    };
    const string = () => {
        const quote = text[at++];
        let said = '';
        for (; text[at] !== quote; at++) {
            if (at >= text.length) stop('a text without an end');
            if (text[at] !== '\\') said += quote === '"' && text[at] === '$' ? stop('a variable in a text') : text[at];
            else if (quote === "'") said += "'\\".includes(text[at + 1]) ? text[++at] : '\\';
            else said += { n: '\n', t: '\t', r: '\r', '"': '"', '\\': '\\', $: '$' }[text[++at]] ?? stop('an unknown sign in a text');
        }
        at++;
        return said;
    };
    const value = () => {
        space();
        if (text[at] === '[') return list();
        let said = '';
        for (;;) {
            if (!`'"`.includes(text[at])) stop('something that is no text');
            said += string();
            space();
            if (text[at] !== '.') return said;
            at++;
            space();
        }
    };
    const list = () => {
        const found = {};
        let next = 0;
        for (at++, space(); text[at] !== ']'; space()) {
            const one = value();
            if (text.startsWith('=>', at)) {
                at += 2;
                found[one] = value();
            } else found[next++] = one;
            space();
            if (text[at] === ',') at++;
            else if (text[at] !== ']') stop('no comma');
        }
        at++;
        return found;
    };
    space();
    return list();
}

/** ":name" is "{{name}}" on a page, by the same rule as in the panel (LocaleController). */
const forPage = (said) => (typeof said === 'string' ? said.replace(/:([\w.-]+\w)([^\w:]?|$)/gm, '{{$1}}$2') : Object.fromEntries(Object.entries(said).map(([name, one]) => [name, forPage(one)])));
// "files_one" of English is no help to a language that says it another way: it counts by its own rules.
const form = /_(zero|one|two|few|many|other)$/;
const own = (said, name) => name in said || !form.test(name) || !Object.keys(said).some((one) => one.replace(form, '') === name.replace(form, ''));
const over = (under, said) => Object.fromEntries([...new Set([...Object.keys(under).filter((name) => own(said, name)), ...Object.keys(said)])].map((name) => [name, typeof said[name] === 'object' && typeof under[name] === 'object' ? over(under[name], said[name]) : (said[name] ?? under[name])]));

export const read = (language, group = 'ui', folder = 'resources/lang') => {
    const file = (one) => `${folder}/${one}/${group}.php`;
    const english = forPage(php(readFileSync(file('en'), 'utf8')));
    return language === 'en' || !existsSync(file(language)) ? english : over(english, forPage(php(readFileSync(file(language), 'utf8'))));
};

export function words(group = 'ui') {
    const name = `virtual:words${group === 'ui' ? '' : `/${group}`}`;
    const languages = () => readdirSync('resources/lang').filter((one) => existsSync(`resources/lang/${one}/${group}.php`) && !(one === 'zh' && existsSync(`resources/lang/zh-Hans/${group}.php`)));

    return {
        name: `words-${group}`,
        // What the menu and the page both use stays in client.js, instead of one more file that every page of the panel has to wait for.
        config: () => ({ build: { rollupOptions: { preserveEntrySignatures: 'allow-extension' } } }),
        resolveId: (id) => (id === name || id.startsWith(`${name}:`) ? id.replace(name, `\0words-${group}`) : null),
        load(id) {
            if (!id.startsWith(`\0words-${group}`)) return null;
            const language = id.split(':')[1];
            if (language) return `export default JSON.parse(${JSON.stringify(JSON.stringify(read(language, group)))});`;
            for (const one of languages()) this.addWatchFile(`${process.cwd()}/resources/lang/${one}/${group}.php`);
            return `export default { ${languages().map((one) => `${JSON.stringify(one.slice(0, 2))}: () => import(${JSON.stringify(`${name}:${one}`)}).then((said) => said.default)`)} };`;
        },
    };
}
