import { bytesToString } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { useApi, type Draft, type Rule, type Step, type Trial, type Tried } from './api';
import { Checks } from './conditions';
import { usePhrases } from './phrases';
import { useHelp } from './History';
import { Box, Dot, Pending } from './ui';
import { apart, span, useWords } from './words';

/** What would happen now, and why. Nothing is done. `saved`: the rule as the panel has it. */
export function Trying({ draft, id, saved, rules, onClose }: { draft: Draft | Rule; id?: number; saved?: boolean; rules: Rule[]; onClose: () => void }) {
    const { t } = useWords();
    const api = useApi();
    const { data, error, isFetching, refetch } = useQuery({ queryKey: api.key('trial', id ?? 0, JSON.stringify(draft)), queryFn: () => api.post<Trial>('/trial', saved ? { id } : { ...draft, id }), staleTime: 0, gcTime: 0, retry: false, refetchOnWindowFocus: false });
    const by = 'mine' in draft && draft.mine === false ? draft.by : undefined;
    return (
        <Box open onClose={onClose} title={t('try.title')} description={t('try.about')}>
            {!data ? (
                <Pending error={isFetching ? null : error} again={() => void refetch()} />
            ) : (
                <div className='autom-try'>
                    <p className='autom-try-line autom-verdict'>
                        <Dot tone={data.runs ? 'good' : 'warn'} />
                        {t(data.runs ? 'try.runs' : 'try.stays')}
                    </p>
                    <p className='autom-try-line'>
                        <Dot tone={data.state === 'on' ? 'good' : 'off'} />
                        {t(`try.state_${data.state ?? 'unknown'}`)}
                    </p>
                    {data.stops.map((stop) => (
                        <p key={stop} className='autom-try-line'>
                            <Dot tone='warn' />
                            {t(`try.stop_${stop}`)}
                        </p>
                    ))}
                    {data.busy && (
                        <p className='autom-try-line'>
                            <Dot tone='warn' />
                            {t('try.busy', { who: t(`who.${data.busy}`) })}
                        </p>
                    )}
                    {data.only.length > 0 && (
                        <>
                            <p className='autom-label'>{data.only.length > 1 ? t(`cond.match_${data.match}`) : t('only.word')}</p>
                            <Checks checks={data.only} />
                        </>
                    )}
                    <p className='autom-label'>{t(data.runs ? 'try.would_do' : 'try.if_it_ran')}</p>
                    <Tries steps={data.steps} draft={draft.steps} rules={rules} when={draft.when} by={by} />
                    {data.steps.length < draft.steps.length && <p className='autom-quiet'>{t('try.ends')}</p>}
                </div>
            )}
        </Box>
    );
}

/** `draft` is what the steps were made from, so that each can be named; for the steps of another rule there is none. */
function Tries({ steps, draft, rules, when, by }: { steps: Tried[]; draft?: Step[]; rules: Rule[]; when?: Draft['when']; by?: string }) {
    const { t, locale } = useWords();
    const help = useHelp();
    const say = usePhrases(rules);
    return (
        <ol className='autom-steps-done'>
            {steps.map((step, place) => {
                const made = draft?.[place];
                return (
                    <li key={place}>
                        <Dot tone={step.would === 'do' ? 'good' : step.would === 'skip' ? 'off' : step.would === 'wait' ? 'warn' : 'bad'} />
                        <div>
                            <p>{step.type === 'branch' ? t('act.branch') : made ? say.step(made, place ? undefined : when, by) : t(`act.${step.type}`) + (step.seconds ? ` (${span(step.seconds, locale)})` : '')}</p>
                            <p className={step.would === 'fail' ? 'autom-wrong' : 'autom-quiet'}>
                                {step.note
                                    ? t(`notes.${step.note}`, { code: '' }) + (step.would === 'fail' ? help(step.note) : '')
                                    : step.type === 'branch'
                                      ? t(`branch.took_${step.took ?? 'neither'}`)
                                      : step.type === 'await'
                                        ? t(step.would === 'wait' ? 'try.waits' : 'try.no_wait')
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
                            {step.checks && <Checks checks={step.checks} />}
                            {step.names && (
                                <ul className='autom-names autom-long' tabIndex={0} aria-label={t('files.found')}>
                                    {step.names.map((one) => (
                                        <li key={one}>
                                            <bdi>{one}</bdi>
                                        </li>
                                    ))}
                                </ul>
                            )}
                            {step.steps && step.steps.length > 0 && <Tries steps={step.steps} draft={made?.type === 'branch' && step.took && step.took !== 'neither' ? made[step.took] : undefined} rules={rules} />}
                        </div>
                    </li>
                );
            })}
        </ol>
    );
}
