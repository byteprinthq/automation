import { Input, Select } from '@pterodactyl/sdk';
import { Trash2 } from 'lucide-react';
import type { All, Check, Cond } from './api';
import { usePhrases } from './phrases';
import { Dot, Field, Picks, Plain } from './ui';
import { here, percent, span, useWords, weekday, zones } from './words';

const most = 8;
type Kind = Cond['type'];
const kinds: Kind[] = ['state', 'players', 'hours', 'days', 'cpu', 'memory', 'disk', 'uptime', 'backup'];

const fresh = (type: Kind): Cond => {
    switch (type) {
        case 'state':
            return { type, is: 'on' };
        case 'hours':
            return { type, from: '08:00', to: '22:00', zone: here() };
        case 'days':
            return { type, days: [1, 2, 3, 4, 5], zone: here() };
        case 'players':
            return { type, is: 'none' };
        case 'uptime':
            return { type, is: 'over', minutes: 30 };
        case 'backup':
            return { type, hours: 24 };
        default:
            return { type, is: 'over', percent: 90 };
    }
};

const whole = (text: string, least: number, biggest: number) => Math.min(biggest, Math.max(least, Math.trunc(Number(text)) || least));

/** Conditions, one under the other, and whether all of them must hold or one is enough. */
export function Conditions({ all, match, check, onChange }: { all: All; match: 'all' | 'any'; check: Cond[]; onChange: (match: 'all' | 'any', check: Cond[]) => void }) {
    const { t } = useWords();
    const no = (type: Kind) =>
        type === 'players' && !all.knows.players
            ? t('ready.no_players')
            : (type === 'memory' && !all.knows.memory) || (type === 'disk' && !all.knows.disk)
              ? t('ready.no_limit')
              : type === 'backup' && !all.rights.includes('backup.read')
                ? t('ready.no_right')
                : undefined;
    const set = (place: number, next: Cond) => onChange(match, check.map((one, other) => (other === place ? next : one)));
    return (
        <div className='autom-conds'>
            {check.length > 1 && <Picks one label={t('cond.match')} picked={[match]} options={(['all', 'any'] as const).map((value) => ({ value, label: t(`cond.match_${value}`) }))} onPick={(next) => onChange(next, check)} />}
            {check.length > 0 && (
                <ul className='autom-cond-list'>
                    {check.map((one, place) => (
                        <li key={`${one.type}-${place}`} className='autom-cond'>
                            <div className='autom-cond-head'>
                                <h4>{t(`cond.${one.type}`)}</h4>
                                <Plain label={t('cond.away', { what: t(`cond.${one.type}`) })} onClick={() => onChange(match, check.filter((_, other) => other !== place))}>
                                    <Trash2 aria-hidden />
                                </Plain>
                            </div>
                            <One one={one} onChange={(next) => set(place, next)} />
                        </li>
                    ))}
                </ul>
            )}
            {check.length < most && (
                <div className='autom-add'>
                    <p className='autom-label'>{t(check.length ? 'cond.more' : 'cond.first')}</p>
                    <Picks label={t(check.length ? 'cond.more' : 'cond.first')} picked={[]} options={kinds.map((type) => ({ value: type, label: t(`cond.${type}`), disabled: !!no(type), why: no(type) }))} onPick={(type) => onChange(match, [...check, fresh(type)])} />
                </div>
            )}
        </div>
    );
}

function One({ one, onChange }: { one: Cond; onChange: (next: Cond) => void }) {
    const { t, locale } = useWords();
    const choose = <V extends string>(label: string, value: V, values: V[], name: (value: V) => string, pick: (value: V) => void) => (
        <Field label={label}>{(id) => <Select id={id} value={value} options={values.map((each) => ({ value: each, label: name(each) }))} onChange={(next) => pick(next as V)} />}</Field>
    );
    const number = (label: string, value: number, least: number, biggest: number, pick: (value: number) => void) => (
        <Field label={label}>{(id) => <Input id={id} type='number' inputMode='numeric' min={least} max={biggest} defaultValue={value} onChange={(event) => pick(whole(event.target.value, least, biggest))} />}</Field>
    );
    const zone = (value: string, pick: (value: string) => void) => (
        <Field label={t('fields.zone')}>{(id) => <Select id={id} value={value} options={zones(value).map((each) => ({ value: each, label: each }))} onChange={(next) => pick(String(next))} />}</Field>
    );
    switch (one.type) {
        case 'state':
            return <div className='autom-fields'>{choose(t('cond.is'), one.is, ['on', 'off'], (each) => t(`cond.${each}_pick`), (is) => onChange({ ...one, is }))}</div>;
        case 'hours':
            return (
                <div className='autom-fields'>
                    <Field label={t('fields.from')}>{(id) => <Input id={id} type='time' value={one.from} onChange={(event) => onChange({ ...one, from: event.target.value.slice(0, 5) })} />}</Field>
                    <Field label={t('fields.to')}>{(id) => <Input id={id} type='time' value={one.to} onChange={(event) => onChange({ ...one, to: event.target.value.slice(0, 5) })} />}</Field>
                    {zone(one.zone, (value) => onChange({ ...one, zone: value }))}
                </div>
            );
        case 'days':
            return (
                <>
                    <Picks label={t('only.days')} picked={one.days} options={[1, 2, 3, 4, 5, 6, 0].map((day) => ({ value: day, label: weekday(day, locale, 'short') }))} onPick={(day) => onChange({ ...one, days: one.days.includes(day) ? (one.days.length > 1 ? one.days.filter((each) => each !== day) : one.days) : [...one.days, day].sort() })} />
                    <div className='autom-fields'>{zone(one.zone, (value) => onChange({ ...one, zone: value }))}</div>
                </>
            );
        case 'players':
            return (
                <div className='autom-fields'>
                    {choose(t('cond.is'), one.is, ['none', 'atleast'], (each) => t(`cond.players_${each}_pick`), (is) => onChange(is === 'none' ? { type: 'players', is } : { type: 'players', is, count: one.count ?? 1 }))}
                    {one.is === 'atleast' && number(t('cond.count'), one.count ?? 1, 1, 500, (count) => onChange({ ...one, count }))}
                </div>
            );
        case 'uptime':
            return (
                <div className='autom-fields'>
                    {choose(t('cond.is'), one.is, ['over', 'under'], (each) => t(`cond.uptime_${each}_pick`), (is) => onChange({ ...one, is }))}
                    {number(t('cond.minutes'), one.minutes, 1, 10080, (minutes) => onChange({ ...one, minutes }))}
                </div>
            );
        case 'backup':
            return (
                <div className='autom-fields'>
                    <Field label={t('cond.younger')}>{(id) => <Select id={id} value={one.hours} options={[...new Set([1, 6, 12, 24, 48, 168, one.hours])].sort((a, b) => a - b).map((hours) => ({ value: hours, label: span(hours * 3600, locale) }))} onChange={(hours) => onChange({ ...one, hours: Number(hours) })} />}</Field>
                </div>
            );
        default:
            return (
                <div className='autom-fields'>
                    {choose(t('cond.is'), one.is, ['over', 'under'], (each) => t(`cond.${each}_pick`), (is) => onChange({ ...one, is }))}
                    {number(t('cond.percent'), one.percent, 1, one.type === 'cpu' ? 1000 : 100, (value) => onChange({ ...one, percent: value }))}
                </div>
            );
    }
}

/** What a condition said when it was asked. */
export function Checks({ checks }: { checks: Check[] }) {
    const { t, locale } = useWords();
    const say = usePhrases();
    const value = ({ c, now }: Check) => {
        if (now === null) return t(c.type === 'backup' ? 'cond.no_backup' : 'cond.unknown');
        switch (c.type) {
            case 'state':
                return t(`cond.${now as 'on' | 'off'}_pick`);
            case 'days':
                return weekday(Number(now), locale);
            case 'players':
                return t('cond.now_players', { count: Number(now) });
            case 'uptime':
                return span(Number(now) * 60, locale);
            case 'backup':
                return t('cond.backup_age', { span: span(Number(now) * 3600, locale) });
            case 'hours':
                return String(now);
            default:
                return percent(Number(now), locale);
        }
    };
    return (
        <ul className='autom-checks'>
            {checks.map((check, place) => (
                <li key={place}>
                    <Dot tone={check.good === true ? 'good' : check.good === false ? 'bad' : 'warn'} />
                    <span>
                        {say.cond(check.c)}
                        <span className='autom-quiet'> {t('cond.now', { value: value(check) })}</span>
                    </span>
                </li>
            ))}
        </ul>
    );
}

