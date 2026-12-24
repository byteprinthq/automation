import { bytesToString } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { useApi, type Draft, type Rule, type Trial, type Tried } from './api';
import { usePhrases } from './phrases';
import { useHelp } from './History';
import { Box, Dot, Pending } from './ui';
import { apart, first, span, useWords } from './words';

/** What would happen now. Nothing is done. `saved`: the rule as the panel has it. */
export function Trying({ draft, id, saved, rules, onClose }: { draft: Draft | Rule; id?: number; saved?: boolean; rules: Rule[]; onClose: () => void }) {
    const { t, locale } = useWords();
    const api = useApi();
    const say = usePhrases(rules);
    const { data, error, isFetching, refetch } = useQuery({ queryKey: api.key('trial', id ?? 0, JSON.stringify(draft)), queryFn: () => api.post<Trial>('/trial', saved ? { id } : { ...draft, id }), staleTime: 0, gcTime: 0, retry: false, refetchOnWindowFocus: false });
    const unmet = data?.only.filter((one) => !one.good) ?? [];
    return (
        <Box open onClose={onClose} title={t('try.title')} description={t('try.about')}>
            {!data ? (
                <Pending error={isFetching ? null : error} again={() => void refetch()} />
            ) : (
                <div className='autom-try'>
                    <p className='autom-try-line'>
                        <Dot tone={data.state === 'on' ? 'good' : 'off'} />
                        {t(`try.state_${data.state ?? 'unknown'}`)}
                    </p>
                    {data.only.length > 0 && (
                        <p className='autom-try-line'>
                            <Dot tone={unmet.length ? 'warn' : 'good'} />
                            {unmet.length ? t('try.unmet', { what: unmet.map((one) => (one.what !== 'state' ? t(`try.out_${one.what}`) : data.state ? first(t(`try.state_${data.state}`), locale, false).replace(/[.。]$/, '') : t('try.out_node'))).join(t('and')) }) : t('try.met')}
                        </p>
                    )}
                    <Tries steps={data.steps} name={(place) => (draft.steps[place] ? say.step(draft.steps[place], place ? undefined : draft.when, 'mine' in draft && draft.mine === false ? draft.by : undefined) : '')} />
                    {data.steps.length < draft.steps.length && <p className='autom-quiet'>{t('try.ends')}</p>}
                </div>
            )}
        </Box>
    );
}

function Tries({ steps, name }: { steps: Tried[]; name: (place: number, step: Tried) => string }) {
    const { t, locale } = useWords();
    const help = useHelp();
    return (
        <ol className='autom-steps-done'>
            {steps.map((step, place) => (
                <li key={place}>
                    <Dot tone={step.would === 'do' ? 'good' : step.would === 'skip' ? 'off' : 'bad'} />
                    <div>
                        <p>{name(place, step)}</p>
                        <p className={step.would === 'fail' ? 'autom-wrong' : 'autom-quiet'}>
                            {step.note
                                ? t(`notes.${step.note}`, { code: '' }) + (step.would === 'fail' ? help(step.note) : '')
                                : step.replaces
                                  ? t('try.replaces', { name: apart(step.replaces) })
                                  : step.count !== undefined
                                    ? t('try.files', { count: step.count, size: apart(bytesToString(step.bytes ?? 0)) })
                                    : step.type === 'command' || step.type === 'message'
                                      ? t('try.sends', { text: apart(step.text ?? '') })
                                      : step.type === 'mail'
                                        ? t('try.mail', { name: apart(step.name ?? '') })
                                        : step.type === 'web'
                                          ? t('try.web')
                                          : t('try.would')}
                        </p>
                        {step.names && (
                            <ul className='autom-names autom-long' tabIndex={0} aria-label={t('files.found')}>
                                {step.names.map((one) => (
                                    <li key={one}>
                                        <bdi>{one}</bdi>
                                    </li>
                                ))}
                            </ul>
                        )}
                        {step.steps && <Tries steps={step.steps} name={(_, inner) => t(`act.${inner.type}`) + (inner.seconds ? ` (${span(inner.seconds, locale)})` : '')} />}
                    </div>
                </li>
            ))}
        </ol>
    );
}
