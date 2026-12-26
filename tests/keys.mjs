// Words whose name is put together in the code (`notes.${…}`): every one the PHP or the page can ask for exists.
import { readdirSync, readFileSync } from 'node:fs';

const words = new Set();
const stack = [];
for (const line of readFileSync('resources/lang/en/ui.php', 'utf8').split('\n')) {
    const open = line.match(/^\s*'([^']+)'\s*=>\s*\[\s*$/);
    const word = line.match(/^\s*'([^']+)'\s*=>\s*'/);
    if (open) stack.push(open[1]);
    else if (word) words.add([...stack, word[1]].join('.'));
    else if (/^\s*\],/.test(line)) stack.pop();
}
const php = Object.fromEntries(readdirSync('php').map((name) => [name, readFileSync(`php/${name}`, 'utf8')]));
const found = (text, pattern) => [...text.matchAll(pattern)].map(([, word]) => word);
const refused = /(?:new Refused|Refused::class,)\s*\(?'(\w+)'/g;
const types = ['command', 'message', 'start', 'stop', 'restart', 'backup', 'files', 'web', 'mail', 'wait', 'rule', 'await', 'branch'];
const kinds = ['time', 'on', 'off', 'crash', 'cpu', 'memory', 'disk', 'console', 'empty', 'backup', 'players', 'offline', 'installed', 'hand', 'rule'];
const wanted = [
    ...['Shape.php', 'Times.php', 'RulesController.php', 'Old.php'].flatMap((name) => found(php[name], refused)).map((one) => `stops.${one}`),
    ...found(php['Shape.php'], /, '(\w+)'(?:, (?:true|\[).*)?\)[;,+ ]/g).filter((one) => !['done', 'failed', 'POST', 'off'].includes(one)).map((one) => `stops.${one}`),
    ...['Steps.php', 'Trial.php', 'Old.php', 'Web.php'].flatMap((name) => found(php[name], refused)).map((one) => `notes.${one}`),
    ...found(php['Steps.php'] + php['Trial.php'], /(?:'note' => |note\(\$run, |'(?:failed)', |\? )'(\w+)'/g).map((one) => `notes.${one}`),
    ...found(php['Begin.php'], /(?:=> |return |\$note = |, |\? |: )'(suspended|busy|hours|limit|node|on|off|still|other|often|rights)'/g).map((one) => `notes.${one}`),
    ...[...readFileSync('src/History.tsx', 'utf8').match(/helps[^{]*\{([^}]*)\}/)[1].matchAll(/: '(\w+)'/g)].map(([, one]) => `help.${one}`),
    'notes.missed', 'notes.lost', 'notes.some', 'notes.action',
    ...types.flatMap((one) => [`act.${one}`, `does.${one}`]),
    ...kinds.map((one) => `why.${one}`),
    ...['conditions', 'unsettled', 'unknown', 'loop', 'left_out', 'busy_other', 'not_in_time'].map((one) => `notes.${one}`),
    ...[...php['Others.php'].matchAll(/^\s+'([a-z-]+)' => \[/gm)].map(([, one]) => `who.${one}`),
    ...['unknown', 'backup', 'schedule'].map((one) => `who.${one}`),
    ...['limit', 'switched_off', 'rights', 'plan', 'still', 'other'].map((one) => `try.stop_${one}`),
    ...['then', 'else', 'neither'].map((one) => `branch.took_${one}`),
];
const none = ['stops.unsure', 'notes.minutes', 'notes.en', 'notes.failed', 'notes.skipped', 'stops.type', ...['neither', 'then', 'manage', 'branch', 'offline', 'running', 'skip'].map((one) => `notes.${one}`)]; // not words for people
const missing = [...new Set(wanted)].filter((one) => !words.has(one) && !none.includes(one));
missing.forEach((one) => console.error(`${one} is missing`));
console.log(missing.length ? `${missing.length} to fix` : `${new Set(wanted).size} words with a name put together are there`);
process.exitCode = missing.length ? 1 : 0;
// A list with a height of its own is a flex column: without this its rows are pressed together instead of the list scrolling.
const row = readFileSync('src/styles.css', 'utf8').match(/^\.autom-row \{([^}]*)\}/m)?.[1] ?? '';
if (!/\bflex: none;/.test(row)) {
    console.log('A row of a long list is pressed together: .autom-row needs flex: none');
    process.exitCode = 1;
}
