import { Button, Card, DropdownMenu, Switch, toast, useServerPermission } from '@pterodactyl/sdk';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { Ellipsis } from 'lucide-react';
import { useState } from 'react';
import { useApi, type All, type Rule } from './api';
import { statusOf, useHelp, useNote } from './History';
import { Outline } from './Outline';
import { Sentence } from './Sentence';
import { Trying } from './Trying';
import { every } from './tree';
import { Box, Dot, Wrong } from './ui';
import { ago, apart, here, list, planned, useWords } from './words';

interface Open {
    onEdit: (rule: Rule) => void;
    onCopy: (rule: Rule) => void;
    onHistory: (rule: Rule) => void;
}

export function List({ all, ...open }: { all: All } & Open) {
    return (
        <Card className='autom-rules'>
            <ul className='autom-rows'>
                {all.rules.map((rule) => (
                    <Row key={rule.id} rule={rule} all={all} {...open} />
                ))}
            </ul>
        </Card>
    );
}

function Row({ rule, all, onEdit, onCopy, onHistory }: { rule: Rule; all: All } & Open) {
    const { t, locale, problem } = useWords();
    const note = useNote();
    const help = useHelp();
    const api = useApi();
    const queries = useQueryClient();
    const manages = useServerPermission('ext.automation.manage');
    const runs = useServerPermission('ext.automation.run');
    const [asking, setAsking] = useState<'delete' | 'run' | 'try' | null>(null);
    const again = () => queries.invalidateQueries({ queryKey: api.key('all') });
    const turn = useMutation({ mutationFn: (on: boolean) => api.put(`/rules/${rule.id}/on`, { on }), onError: (error) => toast.error(problem(error)), onSettled: again });
    const run = useMutation({
        mutationFn: () => api.post(`/rules/${rule.id}/run`),
        onSuccess: () => {
            setAsking(null);
            void again();
            onHistory(rule);
        },
    });
    const remove = useMutation({ mutationFn: () => api.remove(`/rules/${rule.id}`), onSuccess: () => (setAsking(null), void again()) });
    const skip = useMutation({ mutationFn: (leave: boolean) => (leave ? api.post(`/rules/${rule.id}/skip`) : api.remove(`/rules/${rule.id}/skip`)), onError: (error) => toast.error(problem(error)), onSettled: again });
    const last = rule.last;
    const full = all.rules.length >= all.limits.rules;
    return (
        <li className='autom-row autom-rule' data-off={!rule.on || undefined}>
            {manages ? (
                <Switch checked={turn.isPending ? turn.variables : rule.on} disabled={turn.isPending} onChange={(on) => turn.mutate(on)} aria-label={t('on', { name: rule.name })} />
            ) : (
                <span className='autom-quiet autom-state'>{t(rule.on ? 'state.on' : 'state.off')}</span>
            )}
            <div className='autom-row-text'>
                <h2 className='autom-row-name'>
                    <bdi>{rule.name}</bdi>
                </h2>
                <Sentence rule={rule} rules={all.rules} />
                {rule.note && !rule.on && (
                    <p className='autom-stopped'>
                        <Dot tone='bad' />
                        {t(`rest.${rule.note}`, { name: apart(rule.by), count: all.limits.often })}
                    </p>
                )}
                {rule.on && rule.left_out && rule.left_out.length > 0 && (
                    <p className='autom-quiet autom-left'>
                        {t('skip.left', { when: list(rule.left_out.map((at) => planned(at, locale, rule.when.type === 'time' ? rule.when.at.zone : here())), locale) })}
                    </p>
                )}
                {every(rule.steps).some((step) => (all.limits.withheld as string[]).includes(step.type)) || (rule.when.type === 'console' && all.limits.withheld.includes('console')) ? (
                    <p className='autom-quiet'>{t(rule.when.type === 'console' && all.limits.withheld.includes('console') ? 'withheld.rule' : 'withheld.steps')}</p>
                ) : null}
                <p className='autom-quiet autom-row-times'>
                    {rule.on && rule.next && (
                        <span>
                            {t('next')} <time dateTime={rule.next}>{planned(rule.next, locale, rule.when.type === 'time' ? rule.when.at.zone : here())}</time>
                        </span>
                    )}
                    {last ? (
                        <button type='button' className='autom-last' onClick={() => onHistory(rule)}>
                            <Dot tone={statusOf(last)} />
                            <span>
                                {t(`status.${last.status}`)} {last.finished && <time dateTime={last.finished}>{ago(last.finished, locale)}</time>}
                                {last.note && `: ${note(last)}${last.status === 'failed' ? help(last.note) : ''}`}
                            </span>
                        </button>
                    ) : (
                        <span>{t('never_ran')}</span>
                    )}
                </p>
            </div>
            <div className='autom-row-acts'>
                {runs && (
                    <Button size='small' isSecondary color='grey' disabled={last?.status === 'running'} onClick={() => setAsking('run')}>
                        {t('run.now')}
                    </Button>
                )}
                <DropdownMenu
                    triggerClassName='autom-plain'
                    triggerContent={
                        <>
                            <Ellipsis aria-hidden />
                            <span className='autom-hidden'>{t('more.of', { name: rule.name })}</span>
                        </>
                    }
                >
                    {manages && <DropdownMenu.Item onClick={() => onEdit(rule)}>{t('edit')}</DropdownMenu.Item>}
                    {manages && <DropdownMenu.Item onClick={() => setAsking('try')}>{t('try.name')}</DropdownMenu.Item>}
                    {manages && rule.on && rule.when.type === 'time' && <DropdownMenu.Item onClick={() => skip.mutate(true)}>{t('skip.once')}</DropdownMenu.Item>}
                    {manages && rule.on && !!rule.left_out?.length && <DropdownMenu.Item onClick={() => skip.mutate(false)}>{t('skip.back')}</DropdownMenu.Item>}
                    <DropdownMenu.Item onClick={() => onHistory(rule)}>{t('history.name')}</DropdownMenu.Item>
                    {manages && (
                        <DropdownMenu.Item disabled={full} onClick={() => onCopy(rule)}>
                            {t('copy')}
                        </DropdownMenu.Item>
                    )}
                    {manages && (
                        <DropdownMenu.Item danger onClick={() => setAsking('delete')}>
                            {t('delete.name')}
                        </DropdownMenu.Item>
                    )}
                </DropdownMenu>
            </div>
            <Box open={asking === 'run'} onClose={() => setAsking(null)} title={t('run.title', { name: apart(rule.name) })} description={t('run.about')}>
                <Outline rule={{ ...rule, only: {} }} rules={all.rules} />
                <Wrong error={run.error} />
                <div className='autom-ends'>
                    <Button isSecondary color='grey' onClick={() => setAsking(null)}>
                        {t('cancel')}
                    </Button>
                    <Button isLoading={run.isPending} onClick={() => run.mutate()}>
                        {t('run.now')}
                    </Button>
                </div>
            </Box>
            <Box open={asking === 'delete'} onClose={() => setAsking(null)} title={t('delete.title', { name: apart(rule.name) })} description={t('delete.about')}>
                <Wrong error={remove.error} />
                <div className='autom-ends'>
                    <Button isSecondary color='grey' onClick={() => setAsking(null)}>
                        {t('cancel')}
                    </Button>
                    <Button color='red' isLoading={remove.isPending} onClick={() => remove.mutate()}>
                        {t('delete.name')}
                    </Button>
                </div>
            </Box>
            {asking === 'try' && <Trying saved draft={rule} id={rule.id} rules={all.rules} onClose={() => setAsking(null)} />}
        </li>
    );
}
