import { Input, Select, Switch } from '@pterodactyl/sdk';
import type { All, Only } from './api';
import { Conditions } from './conditions';
import { asList } from './tree';
import { Field } from './ui';
import { span, useWords } from './words';

/** Nothing has to be chosen here: without a condition and a limit the rule always runs. */
export function OnlyForm({ all, only, onChange }: { all: All; only: Only; onChange: (only: Only) => void }) {
    const { t, locale } = useWords();
    const { limit } = only;
    const { match, check } = asList(only);
    const kept = (next: Only['limit']) => (next ? { limit: next } : {});
    const pauses = [5, 10, 30, 60, 120, 360, 720, 1440, 10_080];
    return (
        <div className='autom-form'>
            <p className='autom-quiet'>{t('only.about')}</p>
            <Conditions all={all} match={match} check={check} onChange={(match, check) => onChange({ ...(check.length ? { match, check } : {}), ...kept(limit) })} />
            <div className='autom-option'>
                <Switch label={t('only.limit')} checked={!!limit} onChange={(on) => onChange(on ? { ...only, limit: { times: 1, minutes: 60, tell: false } } : { ...only, limit: undefined })} />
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
