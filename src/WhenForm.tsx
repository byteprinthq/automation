import { Input, Select, Switch } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { Trash2 } from 'lucide-react';
import { useApi, type All, type At, type Measure, type When } from './api';
import { Field, Picks, Plain, Risk, Wrong } from './ui';
import { exactly, here, span, useWords, weekday, zones, apart } from './words';

type Group = 'time' | 'crash' | 'server' | 'load' | 'console' | 'empty' | 'backup' | 'hand';
const groupOf = (type: When['type']): Group =>
    type === 'on' || type === 'off' || type === 'offline' || type === 'installed' ? 'server' : type === 'cpu' || type === 'memory' || type === 'disk' ? 'load' : type === 'players' ? 'empty' : type;

const whole = (text: string, least: number, most: number) => Math.min(most, Math.max(least, Math.trunc(Number(text)) || least));

export function WhenForm({ all, when, onChange }: { all: All; when: When; onChange: (when: When) => void }) {
    const { t, locale } = useWords();
    const { limits, rights, knows } = all;
    const api = useApi();
    const players = useQuery({ queryKey: api.key('players'), queryFn: () => api.get<{ players: number | null }>('/players'), enabled: (when.type === 'empty' || when.type === 'players') && knows.players, staleTime: 20_000 });
    const group = groupOf(when.type);
    const starts: Record<Group, () => When> = {
        time: () => ({ type: 'time', at: { kind: 'daily', times: ['04:00'], zone: here() } }),
        crash: () => ({ type: 'crash' }),
        server: () => ({ type: 'on' }),
        load: () => ({ type: 'memory', over: 90, minutes: 10 }),
        console: () => ({ type: 'console', text: '', ignore_chat: true }),
        empty: () => ({ type: 'empty', minutes: 30 }),
        backup: () => ({ type: 'backup', result: 'done' }),
        hand: () => ({ type: 'hand' }),
    };
    const off: Partial<Record<Group, string>> = {
        ...(limits.console ? (rights.includes('websocket.connect') ? {} : { console: t('ready.no_right') }) : { console: t('stops.console_off') }),
        ...(knows.players ? {} : { empty: t('ready.no_players') }),
        ...(rights.includes('backup.read') ? {} : { backup: t('ready.no_right') }),
    };
    const long = when.type === 'empty' ? [5, 10, 15, 30, 60, 120, 240, 480] : [1, 2, 5, 10, 15, 30, 60, 120];
    const spans = (chosen: number) => [...new Set([...long, chosen])].sort((a, b) => a - b).map((value) => ({ value, label: span(value * 60, locale) }));
    return (
        <div className='autom-form'>
            <Picks one label={t('when.word')} picked={[group]} options={(['time', 'crash', 'server', 'load', 'console', 'empty', 'backup', 'hand'] as const).filter((value) => value !== 'console' || group === 'console' || !all.limits.withheld.includes('console')).map((value) => ({ value, label: t(`pick.${value}`), disabled: value in off && value !== group, why: off[value] }))} onPick={(next) => next !== group && onChange(starts[next]())} />
            <div key={group} className='autom-in autom-form'>
                {when.type === 'time' && <Time at={when.at} shortest={limits.shortest} onChange={(at) => onChange({ type: 'time', at })} />}
                {group === 'crash' && <p className='autom-quiet'>{t('hints.crash')}</p>}
                {group === 'server' && (
                    <>
                        <Picks one label={t('pick.server')} picked={[when.type]} options={(['on', 'off', 'offline', 'installed'] as const).map((value) => ({ value, label: t(`pick.${value}`) }))} onPick={(type) => onChange(type === 'offline' ? { type, minutes: 30 } : { type: type as 'on' })} />
                        {when.type === 'offline' && (
                            <div className='autom-fields'>
                                <Field label={t('fields.for')}>{(id) => <Select id={id} value={when.minutes} options={[...new Set([5, 10, 30, 60, 120, 360, 720, 1440, when.minutes])].sort((a, b) => a - b).map((value) => ({ value, label: span(value * 60, locale) }))} onChange={(minutes) => onChange({ ...when, minutes: Number(minutes) })} />}</Field>
                            </div>
                        )}
                        <p className='autom-quiet'>{t(when.type === 'offline' ? 'hints.offline' : when.type === 'installed' ? 'hints.installed' : 'hints.server')}</p>
                    </>
                )}
                {(when.type === 'cpu' || when.type === 'memory' || when.type === 'disk') && (
                    <>
                        <Picks
                            one
                            label={t('pick.load')}
                            picked={[when.type]}
                            options={(['cpu', 'memory', 'disk'] as const).map((value) => ({ value, label: t(`pick.${value}`), disabled: value !== 'cpu' && !knows[value], why: value !== 'cpu' && !knows[value] ? t('ready.no_limit') : undefined }))}
                            onPick={(type) => onChange({ ...when, type: type as Measure, over: Math.min(when.over, 100) })}
                        />
                        <div className='autom-fields'>
                            <Field label={t('fields.over')}>{(id) => <Input key={when.type} id={id} type='number' inputMode='numeric' min={1} max={when.type === 'cpu' ? 1000 : 100} defaultValue={when.over} onChange={(event) => onChange({ ...when, over: whole(event.target.value, 1, when.type === 'cpu' ? 1000 : 100) })} />}</Field>
                            <Field label={t('fields.for')}>{(id) => <Select id={id} value={when.minutes} options={spans(when.minutes)} onChange={(minutes) => onChange({ ...when, minutes: Number(minutes) })} />}</Field>
                        </div>
                        <p className='autom-quiet'>{t(when.type === 'cpu' && !knows.cpu ? 'hints.core' : 'hints.load')}</p>
                    </>
                )}
                {when.type === 'console' && (
                    <Field wide label={t('fields.contains')} help={t('hints.console')}>
                        {(id, about) => <Input id={id} aria-describedby={about} maxLength={120} value={when.text} onChange={(event) => onChange({ ...when, text: event.target.value })} />}
                    </Field>
                )}
                {group === 'empty' && <Picks one label={t('pick.empty')} picked={[when.type]} options={(['empty', 'players'] as const).map((value) => ({ value, label: t(`pick.players_${value}`) }))} onPick={(type) => type !== when.type && onChange(type === 'players' ? { type, at_least: 1 } : { type: 'empty', minutes: 30 })} />}
                {when.type === 'players' && (
                    <>
                        <div className='autom-fields'>
                            <Field label={t('cond.count')}>{(id) => <Input id={id} type='number' inputMode='numeric' min={1} max={500} defaultValue={when.at_least} onChange={(event) => onChange({ type: 'players', at_least: whole(event.target.value, 1, 500) })} />}</Field>
                        </div>
                        <p className='autom-quiet' aria-live='polite'>
                            {!players.data ? t('hints.players_many') : players.data.players === null ? t('hints.empty_silent') : t('hints.empty_now', { count: players.data.players })}
                        </p>
                    </>
                )}
                {when.type === 'empty' && (
                    <>
                        <div className='autom-fields'>
                            <Field label={t('fields.for')}>{(id) => <Select id={id} value={when.minutes} options={spans(when.minutes)} onChange={(minutes) => onChange({ type: 'empty', minutes: Number(minutes) })} />}</Field>
                        </div>
                        <p className='autom-quiet' aria-live='polite'>
                            {!players.data ? t('hints.empty') : players.data.players === null ? t('hints.empty_silent') : t('hints.empty_now', { count: players.data.players })}
                        </p>
                    </>
                )}
                {when.type === 'console' &&
                    (knows.chat ? <Switch label={t('fields.ignore_chat')} description={t('hints.ignore_chat')} checked={when.ignore_chat ?? true} onChange={(ignore_chat) => onChange({ ...when, ignore_chat })} /> : <Risk>{t('hints.players')}</Risk>)}
                {when.type === 'backup' && <Picks one label={t('pick.backup')} picked={[when.result]} options={(['done', 'failed'] as const).map((value) => ({ value, label: t(`pick.backup_${value}`) }))} onPick={(result) => onChange({ type: 'backup', result })} />}
                {when.type === 'hand' && <p className='autom-quiet'>{t('hints.hand')}</p>}
            </div>
        </div>
    );
}

type Kind = 'daily' | 'weekly' | 'monthly' | 'again' | 'cron';

function Time({ at, shortest, onChange }: { at: At; shortest: number; onChange: (at: At) => void }) {
    const { t, locale } = useWords();
    const api = useApi();
    const kind: Kind = at.kind === 'minutes' || at.kind === 'hours' ? 'again' : at.kind;
    const times = 'times' in at ? at.times : ['04:00'];
    const { zone } = at;
    const make: Record<Kind, () => At> = {
        daily: () => ({ kind: 'daily', times, zone }),
        weekly: () => ({ kind: 'weekly', days: [1], times, zone }),
        monthly: () => ({ kind: 'monthly', day: 1, times, zone }),
        again: () => ({ kind: 'hours', every: 1, minute: 0, zone }),
        cron: () => at,
    };
    const pauses = [5, 10, 15, 20, 30, 60, 120, 180, 240, 360, 480, 720].filter((minutes) => minutes >= shortest);
    const pause = at.kind === 'minutes' ? at.every : at.kind === 'hours' ? at.every * 60 : 60;
    const complete = !('times' in at) || (at.times.length > 0 && at.times.every(Boolean));
    const next = useQuery({ queryKey: api.key('times', JSON.stringify(at)), queryFn: () => api.post<{ times: string[] }>('/times', { at }), enabled: complete, placeholderData: (before) => before, staleTime: 30_000, retry: false });
    return (
        <>
            <Picks one label={t('pick.time')} picked={[kind]} options={(['daily', 'weekly', 'monthly', 'again', ...(kind === 'cron' ? (['cron'] as const) : [])] as Kind[]).map((value) => ({ value, label: t(`pick.${value}`) }))} onPick={(next) => next !== kind && onChange(make[next]())} />
            {at.kind === 'weekly' && (
                <Picks label={t('only.days')} picked={at.days} options={[1, 2, 3, 4, 5, 6, 0].map((day) => ({ value: day, label: weekday(day, locale, 'short') }))} onPick={(day) => onChange({ ...at, days: at.days.includes(day) ? (at.days.length > 1 ? at.days.filter((one) => one !== day) : at.days) : [...at.days, day].sort() })} />
            )}
            {!('times' in at && at.kind !== 'monthly') && (
                <div className='autom-fields'>
                    {at.kind === 'monthly' && (
                        <Field label={t('fields.day')}>{(id) => <Select id={id} value={at.day} options={[...Array.from({ length: 31 }, (_, day) => ({ value: day + 1, label: String(day + 1) })), { value: 0, label: t('fields.last_day') }]} onChange={(day) => onChange({ ...at, day: Number(day) })} />}</Field>
                    )}
                    {(at.kind === 'minutes' || at.kind === 'hours') && (
                        <Field label={t('fields.every')}>
                            {(id) => (
                                <Select id={id} value={pause} options={[...new Set([...pauses, pause])].sort((a, b) => a - b).map((value) => ({ value, label: span(value * 60, locale) }))} onChange={(value) => onChange(Number(value) < 60 ? { kind: 'minutes', every: Number(value), zone } : { kind: 'hours', every: Number(value) / 60, minute: at.kind === 'hours' ? at.minute : 0, zone })} />
                            )}
                        </Field>
                    )}
                    {at.kind === 'hours' && <Field label={t('fields.minute')}>{(id) => <Input id={id} type='number' inputMode='numeric' min={0} max={59} defaultValue={at.minute} onChange={(event) => onChange({ ...at, minute: whole(event.target.value, 0, 59) })} />}</Field>}
                </div>
            )}
            {'times' in at && (
                <div className='autom-times' role='group' aria-label={t('fields.times')}>
                    {at.times.map((time, place) => (
                        <span key={place} className='autom-time'>
                            <Input type='time' aria-label={t('fields.time', { number: place + 1 })} value={time} onChange={(event) => onChange({ ...at, times: at.times.map((one, other) => (other === place ? event.target.value.slice(0, 5) : one)) })} />
                            {at.times.length > 1 && (
                                <Plain label={t('fields.time_away', { number: place + 1 })} onClick={() => onChange({ ...at, times: at.times.filter((_, other) => other !== place) })}>
                                    <Trash2 aria-hidden />
                                </Plain>
                            )}
                        </span>
                    ))}
                    {at.times.length < 12 && (
                        <button type='button' className='autom-link' onClick={() => onChange({ ...at, times: [...at.times, ''] })}>
                            {t('fields.time_more')}
                        </button>
                    )}
                </div>
            )}
            <div className='autom-fields autom-zone'>
                <Field label={t('fields.zone')}>{(id) => <Select id={id} value={zone} options={zones(zone).map((one) => ({ value: one, label: one }))} onChange={(zone) => onChange({ ...at, zone: String(zone) })} />}</Field>
            </div>
            {at.kind === 'cron' && <p className='autom-quiet'>{t('hints.cron', { cron: apart(at.cron) })}</p>}
            <div className='autom-next' aria-live='polite' aria-busy={next.isFetching}>
                <p className='autom-label'>{t('fields.next', { zone: apart(here()) })}</p>
                {next.error ? (
                    <Wrong error={next.error} />
                ) : (
                    <ul>
                        {(next.data?.times ?? []).map((time) => (
                            <li key={time}>
                                <time dateTime={time}>{exactly(time, locale)}</time>
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </>
    );
}
