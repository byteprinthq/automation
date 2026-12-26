import { bytesToString, Button, Card, toast, useServerPermission } from '@pterodactyl/sdk';
import { useInfiniteQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { ChevronDown, ChevronLeft } from 'lucide-react';
import { Checks } from './conditions';
import { useApi, type All, type Log, type Rule, type Run } from './api';
import { Sentence } from './Sentence';
import { Dot, Pending, type Tone } from './ui';
import { ago, apart, exactly, here, lasted, percent, planned, span, useWords } from './words';

const tones: Record<Run['status'], Tone> = { running: 'busy', done: 'good', failed: 'bad', cancelled: 'off', skipped: 'off' };
export const statusOf = (run: Run): Tone => tones[run.status];

/** Why it ended as it did. */
export function useNote() {
    const { t } = useWords();
    return (run: Run) => (run.note ? t(`notes.${run.note}`, { code: run.log.at(-1)?.code ?? '' }) : '');
}

/** What a person can do about a step that did not work. */
const helps: Record<string, string> = {
    off: 'start', node: 'wait', busy: 'wait', stopping: 'wait', backups_fast: 'wait', mails: 'wait', taken: 'wait', not_off: 'console', not_on: 'console', slow_on: 'console', rights: 'rights', no_person: 'rights',
    action: 'edit', rule: 'edit', deep: 'edit', no_folder: 'edit', crowded: 'edit', closed: 'edit', link: 'edit', outside: 'edit', backups_none: 'edit', backups_full: 'room', unsure: 'check', lost: 'check', answer: 'address', no_answer: 'address',
    rule_busy: 'other', rule_failed: 'other', backup: 'backups', backup_slow: 'backups', unknown: 'admin',
};
export function useHelp() {
    const { t } = useWords();
    return (note: string) => (helps[note] ? ` ${t(`help.${helps[note]}`, { go_on: t('steps.go_on') })}` : '');
}

/** Everything a rule did, and why it did nothing when it did not. */
export function History({ all, rule, onClose }: { all: All; rule: Rule; onClose: () => void }) {
    const { t, locale } = useWords();
    const api = useApi();
    const pages = useInfiniteQuery({
        queryKey: api.key('runs', rule.id),
        queryFn: ({ pageParam }) => api.get<{ runs: Run[]; more: boolean }>(`/rules/${rule.id}/runs${pageParam ? `?before=${pageParam}` : ''}`),
        initialPageParam: 0,
        getNextPageParam: (last) => (last.more ? last.runs.at(-1)?.id : undefined),
        refetchInterval: (query) => (query.state.data?.pages[0]?.runs[0]?.status === 'running' ? 2000 : 30_000),
    });
    const runs = pages.data?.pages.flatMap((page) => page.runs) ?? [];
    return (
        <div className='autom-page autom-history'>
            <Back onClick={onClose} />
            <header className='autom-head'>
                <h1>
                    <bdi>{rule.name}</bdi>
                </h1>
                <Sentence rule={rule} rules={all.rules} />
            </header>
            <Card title={t('history.name')}>
                {!pages.data ? (
                    <Pending error={pages.error} again={() => void pages.refetch()} />
                ) : runs.length === 0 ? (
                    <p className='autom-none'>{t('history.none')}</p>
                ) : (
                    <ul className='autom-rows'>
                        {runs.map((run, place) => (
                            <One key={run.id} run={run} open={place === 0} />
                        ))}
                    </ul>
                )}
                {pages.hasNextPage && (
                    <div className='autom-ends'>
                        <Button isSecondary color='grey' isLoading={pages.isFetchingNextPage} onClick={() => void pages.fetchNextPage()}>
                            {t('history.more')}
                        </Button>
                    </div>
                )}
            </Card>
            <p className='autom-quiet'>
                {t('history.kept', { span: span(all.limits.days * 86_400, locale) })} {t('history.zone', { zone: apart(here()) })}
            </p>
        </div>
    );
}

export const Back = ({ onClick }: { onClick: () => void }) => {
    const { t } = useWords();
    return (
        <button type='button' className='autom-back' onClick={onClick}>
            <ChevronLeft aria-hidden />
            {t('back')}
        </button>
    );
};

function One({ run, open }: { run: Run; open: boolean }) {
    const { t, locale, problem } = useWords();
    const note = useNote();
    const api = useApi();
    const queries = useQueryClient();
    const runs = useServerPermission('ext.automation.run');
    const cancel = useMutation({ mutationFn: () => api.post(`/runs/${run.id}/cancel`), onError: (error) => toast.error(problem(error)), onSettled: () => queries.invalidateQueries({ queryKey: api.key('runs', run.rule) }) });
    const { why } = run;
    const value = why.type === 'empty' || why.type === 'offline' ? span((why.value ?? 0) * 60, locale) : why.type === 'players' ? String(why.value ?? 0) : percent(why.value ?? 0, locale);
    const reason = t(`why.${why.type}`, { when: why.at ? planned(why.at, locale, here()) : '', line: apart(why.line ?? ''), value, name: apart(why.type === 'hand' ? run.by : (why.name ?? '')) });
    const took = run.finished ? (new Date(run.finished).getTime() - new Date(run.started).getTime()) / 1000 : 0;
    const head = (
        <span className='autom-run-head'>
            <Dot tone={statusOf(run)} />
            <span className='autom-run-status'>{t(`status.${run.status}`)}</span>
            <time dateTime={run.started} title={ago(run.started, locale)}>
                {exactly(run.started, locale)}
            </time>
            {run.status !== 'skipped' && run.finished && <span className='autom-quiet'>{t('history.took', { time: lasted(took, locale) })}</span>}
            {run.again > 1 && <span className='autom-quiet'>{t('history.again', { count: run.again })}</span>}
        </span>
    );
    const said = (
        <span className='autom-quiet autom-run-why'>
            {reason}
            {run.note && <span className={run.status === 'failed' ? 'autom-wrong' : undefined}> {note(run)}</span>}
            {why.by && <span> {t('history.by', { name: apart(why.by) })}</span>}
        </span>
    );
    // Which condition held it back, and what it saw then.
    const asked = run.status === 'skipped' && why.checks && <Checks checks={why.checks} />;
    if (run.log.length === 0)
        return (
            <li className='autom-run'>
                {head}
                {said}
                {asked}
            </li>
        );
    return (
        <li className='autom-run'>
            <details open={open || run.status === 'running'}>
                <summary>
                    <span>
                        {head}
                        {said}
                    </span>
                    <ChevronDown aria-hidden />
                </summary>
                <ol className='autom-steps-done'>
                    {run.log.map((step, place) => (
                        <Done key={place} step={step} until={(step.at ?? place) === run.step ? run.until : null} />
                    ))}
                </ol>
            </details>
            {run.status === 'running' && runs && (
                <Button size='small' isSecondary color='red' isLoading={cancel.isPending} onClick={() => cancel.mutate()}>
                    {t('run.stop')}
                </Button>
            )}
        </li>
    );
}

function Done({ step, until }: { step: Log; until: string | null }) {
    const { t, locale } = useWords();
    const help = useHelp();
    const about = [
        step.text && step.type !== 'mail' && step.type !== 'restart' ? apart(step.text) : '',
        step.host ? apart(step.host) : '',
        step.name ? apart(step.name) : '',
        step.seconds ? (step.type === 'await' ? t('history.at_most', { span: span(step.seconds, locale) }) : span(step.seconds, locale)) : '',
        step.type === 'files' && step.count !== undefined ? t('try.files', { count: step.count, size: apart(bytesToString(step.bytes ?? 0)) }) : '',
        step.type === 'backup' && step.bytes ? apart(bytesToString(step.bytes)) : '',
        step.more ? t('files.more', { count: step.more }) : '',
    ].filter(Boolean);
    return (
        <li>
            <Dot tone={tones[step.status]} />
            <div>
                <p>
                    {t(`act.${step.type}`)}
                    {step.status === 'skipped' && <span className='autom-quiet autom-took'>{t('status.skipped')}</span>}
                    {step.to !== undefined && step.to - step.from > 0 && <span className='autom-quiet autom-took'>{lasted(step.to - step.from, locale)}</span>}
                </p>
                {about.length > 0 && <p className='autom-quiet'>{about.join(', ')}</p>}
                {step.took && <p className='autom-quiet'>{t(`branch.took_${step.took}`)}</p>}
                {step.waited && <p className='autom-quiet'>{t('history.waited', { who: t(`who.${step.waited}`) })}</p>}
                {step.checks && <Checks checks={step.checks} />}
                {step.note && <p className={step.status === 'failed' ? 'autom-wrong' : 'autom-quiet'}>{t(`notes.${step.note}`, { code: step.code ?? '' }) + (step.status === 'failed' ? help(step.note) : '')}</p>}
                {step.status === 'running' && until && <p className='autom-quiet'>{t('history.until', { time: exactly(until, locale) })}</p>}
            </div>
        </li>
    );
}
