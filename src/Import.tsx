import { Button, Checkbox, toast } from '@pterodactyl/sdk';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { stopOf, useApi, type All, type Draft, type PanelSchedule, type Rule } from './api';
import { Sentence } from './Sentence';
import { every } from './tree';
import { Box, Pending, Risk, Wrong } from './ui';
import { apart, useWords } from './words';

function useTake(onClose: () => void) {
    const { t } = useWords();
    const api = useApi();
    const queries = useQueryClient();
    return useMutation({
        mutationFn: (rules: Draft[]) => api.post<{ rules: Rule[] }>('/import', { version: 1, rules }),
        onSuccess: () => {
            toast.success(t('import.done'));
            void queries.invalidateQueries({ queryKey: api.key('all') });
            onClose();
        },
    });
}

/** A file is read here, shown, and only then taken. The panel checks every rule in it again. */
export function FromFile({ all, onClose }: { all: All; onClose: () => void }) {
    const { t } = useWords();
    const [name, setName] = useState('');
    const [rules, setRules] = useState<Draft[] | null>(null);
    const [wrong, setWrong] = useState(false);
    const take = useTake(onClose);
    const read = async (file: File | undefined) => {
        take.reset();
        setRules(null);
        setWrong(false);
        if (!file) return;
        try {
            const data: unknown = file.size < 2_000_000 ? JSON.parse(await file.text()) : null;
            const { format, rules } = data as { format?: string; rules?: Draft[] };
            if (format !== 'byteprint-automation' || !Array.isArray(rules) || !rules.length || rules.some((rule) => typeof rule?.name !== 'string')) throw new Error();
            setRules(rules);
        } catch {
            setWrong(true);
        }
    };
    const bad = stopOf(take.error).about?.rule;
    return (
        <Box open onClose={onClose} title={t('import.file_title')} description={t('import.file_about')}>
            <label className='autom-file'>
                <input type='file' className='autom-hidden' accept='application/json,.json' onChange={(event) => { setName(event.target.files?.[0]?.name ?? ''); void read(event.target.files?.[0]); }} />
                <span>{t('import.choose')}</span>
                {name && <bdi>{name}</bdi>}
            </label>
            {wrong && (
                <p role='alert' className='autom-wrong'>
                    {t('stops.file')}
                </p>
            )}
            {rules && (
                <ul className='autom-rows autom-long' tabIndex={0} aria-label={t('import.found')}>
                    {rules.map((rule, place) => (
                        <li key={place} className='autom-row'>
                            <bdi className={bad === place ? 'autom-wrong' : undefined}>{rule.name}</bdi>
                        </li>
                    ))}
                </ul>
            )}
            <Wrong error={take.error} />
            <Ends count={rules?.length ?? 0} room={all.limits.rules - all.rules.length} pending={take.isPending} onClose={onClose} onTake={() => rules && take.mutate(rules)} />
        </Box>
    );
}

/** The panel's schedules, as rules. Copied, not moved. */
export function FromPanel({ all, onClose }: { all: All; onClose: () => void }) {
    const { t } = useWords();
    const api = useApi();
    const found = useQuery({ queryKey: api.key('schedules'), queryFn: () => api.get<{ schedules: PanelSchedule[]; zone: string }>('/schedules'), staleTime: 0, gcTime: 0 });
    const [picked, setPicked] = useState<number[]>([]);
    const take = useTake(onClose);
    const schedules = found.data?.schedules ?? [];
    return (
        <Box open onClose={onClose} title={t('more.panel')} description={t('import.panel_about')}>
            {!found.data ? (
                <Pending error={found.error} again={() => void found.refetch()} />
            ) : schedules.length === 0 ? (
                <p className='autom-none'>{t('import.panel_none')}</p>
            ) : (
                <ul className='autom-rows autom-long autom-schedules'>
                    {schedules.map(({ id, rule, problem, left, skips }) => (
                        <li key={id} className='autom-row'>
                            <Checkbox id={`autom-schedule-${id}`} checked={picked.includes(id)} disabled={!!problem} onChange={() => setPicked((before) => (before.includes(id) ? before.filter((one) => one !== id) : [...before, id]))} aria-label={rule.name} />
                            <label htmlFor={`autom-schedule-${id}`} className='autom-row-text'>
                                <bdi className='autom-row-name'>{rule.name}</bdi>
                                <Sentence rule={rule} />
                                {left.length > 0 && <span className='autom-quiet'>{t('import.left', { what: apart(left.join(', ')) })}</span>}
                                {skips.length > 0 && <span className='autom-quiet'>{t('import.skips', { what: apart(skips.join(', ')) })}</span>}
                                {every(rule.steps).some((step) => step.type === 'backup' && step.room) && <Risk>{t('import.replaces')}</Risk>}
                                {problem && <span className='autom-wrong'>{t(`stops.${problem}`, { name: '', right: '', count: '', minutes: all.limits.shortest, least: '', most: '' })}</span>}
                            </label>
                        </li>
                    ))}
                </ul>
            )}
            <Wrong error={take.error} />
            <Ends count={picked.length} room={all.limits.rules - all.rules.length} pending={take.isPending} onClose={onClose} onTake={() => take.mutate(schedules.filter((one) => picked.includes(one.id)).map((one) => one.rule))} />
        </Box>
    );
}

function Ends({ count, room, pending, onTake, onClose }: { count: number; room: number; pending: boolean; onTake: () => void; onClose: () => void }) {
    const { t } = useWords();
    return (
        <>
            {count > room && <p className='autom-wrong'>{t('import.room', { count: Math.max(0, room) })}</p>}
            {count > 0 && count <= room && <p className='autom-quiet'>{t('import.off')}</p>}
            <div className='autom-ends'>
                <Button isSecondary color='grey' onClick={onClose}>
                    {t('cancel')}
                </Button>
                <Button isLoading={pending} disabled={!count || count > room} onClick={onTake}>
                    {t('import.take')}
                </Button>
            </div>
        </>
    );
}
