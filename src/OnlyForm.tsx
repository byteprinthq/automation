import { Input, Select, Switch } from '@pterodactyl/sdk';
import type { Only } from './api';
import { Field, Picks } from './ui';
import { here, span, useWords, weekday, zones } from './words';

const without = (only: Only, ...names: (keyof Only)[]): Only => {
    const rest = Object.fromEntries(Object.entries(only).filter(([name]) => !names.includes(name as keyof Only))) as Only;
    return rest.hours || rest.days ? rest : (delete rest.zone, rest);
};

/** Nothing has to be chosen here. What is switched on opens below its switch. */
export function OnlyForm({ only, onChange }: { only: Only; onChange: (only: Only) => void }) {
    const { t, locale } = useWords();
    const zone = only.zone ?? here();
    const { hours, days, limit } = only;
    const pauses = [5, 10, 30, 60, 120, 360, 720, 1440, 10_080];
    return (
        <div className='autom-form'>
            <p className='autom-quiet'>{t('only.about')}</p>
            <div className='autom-option'>
                <Switch label={t('only.state')} checked={!!only.state} onChange={(on) => onChange(on ? { ...only, state: 'on' } : without(only, 'state'))} />
                {only.state && <Picks one label={t('only.state')} picked={[only.state]} options={(['on', 'off'] as const).map((value) => ({ value, label: t(`only.is_${value}`) }))} onPick={(state) => onChange({ ...only, state })} />}
            </div>
            <div className='autom-option'>
                <Switch label={t('only.hours')} checked={!!hours} onChange={(on) => onChange(on ? { ...only, hours: { from: '08:00', to: '22:00' }, zone } : without(only, 'hours'))} />
                {hours && (
                    <div className='autom-fields'>
                        <Field label={t('fields.from')}>{(id) => <Input id={id} type='time' value={hours.from} onChange={(event) => onChange({ ...only, hours: { ...hours, from: event.target.value.slice(0, 5) } })} />}</Field>
                        <Field label={t('fields.to')}>{(id) => <Input id={id} type='time' value={hours.to} onChange={(event) => onChange({ ...only, hours: { ...hours, to: event.target.value.slice(0, 5) } })} />}</Field>
                    </div>
                )}
            </div>
            <div className='autom-option'>
                <Switch label={t('only.days')} checked={!!days} onChange={(on) => onChange(on ? { ...only, days: [1, 2, 3, 4, 5], zone } : without(only, 'days'))} />
                {days && <Picks label={t('only.days')} picked={days} options={[1, 2, 3, 4, 5, 6, 0].map((day) => ({ value: day, label: weekday(day, locale, 'short') }))} onPick={(day) => onChange({ ...only, days: days.includes(day) ? (days.length > 1 ? days.filter((one) => one !== day) : days) : [...days, day].sort() })} />}
            </div>
            {(hours || days) && (
                <div className='autom-fields'>
                    <Field label={t('fields.zone')}>{(id) => <Select id={id} value={zone} options={zones(zone).map((one) => ({ value: one, label: one }))} onChange={(zone) => onChange({ ...only, zone: String(zone) })} />}</Field>
                </div>
            )}
            <div className='autom-option'>
                <Switch label={t('only.limit')} checked={!!limit} onChange={(on) => onChange(on ? { ...only, limit: { times: 1, minutes: 60, tell: false } } : without(only, 'limit'))} />
                {limit && (
                    <>
                        <div className='autom-fields'>
                            <Field label={t('fields.most')}>{(id) => <Input id={id} type='number' inputMode='numeric' min={1} max={50} defaultValue={limit.times} onChange={(event) => onChange({ ...only, limit: { ...limit, times: Math.min(50, Math.max(1, Math.trunc(Number(event.target.value)) || 1)) } })} />}</Field>
                            <Field label={t('fields.within')}>{(id) => <Select id={id} value={limit.minutes} options={[...new Set([...pauses, limit.minutes])].sort((a, b) => a - b).map((value) => ({ value, label: span(value * 60, locale) }))} onChange={(minutes) => onChange({ ...only, limit: { ...limit, minutes: Number(minutes) } })} />}</Field>
                        </div>
                        <Switch label={t('only.tell')} checked={limit.tell} onChange={(tell) => onChange({ ...only, limit: { ...limit, tell } })} />
                    </>
                )}
            </div>
        </div>
    );
}
