import { Alert, Button, DropdownMenu, PageHeading, ServerContentBlock, toast, useServerPermission } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { Ellipsis } from 'lucide-react';
import { useState } from 'react';
import { useApi, type All, type Draft, type Rule } from './api';
import { Editor } from './Editor';
import { History } from './History';
import { FromFile, FromPanel } from './Import';
import { List } from './List';
import { ReadyOnes } from './ReadyOnes';
import { Pending, Waiting } from './ui';
import { ago, apart, here, useWords } from './words';
import { useStep } from './step';

type View = { page: 'list' } | { page: 'edit'; rule?: Rule; draft?: Draft } | { page: 'history'; rule: number };
/** How a view is called in the address. */
const nameOf = (view: View) => (view.page === 'list' ? '' : view.page === 'history' ? `history-${view.rule}` : view.rule ? `rule-${view.rule.id}` : 'new');

export default function Page() {
    const { t, locale, dir, loaded, problem } = useWords();
    const api = useApi();
    const manages = useServerPermission('ext.automation.manage');
    const [view, setView] = useStep<View>({ page: 'list' }, nameOf, (name) => {
        const [, rule] = /^history-(\d+)$/.exec(name) ?? [];
        return rule ? { page: 'history', rule: Number(rule) } : name === 'new' ? { page: 'edit' } : undefined;
    });
    const [open, setOpen] = useState<'ready' | 'file' | 'panel' | null>(null);
    const all = useQuery({
        queryKey: api.key('all'),
        queryFn: () => api.get<All>('/'),
        refetchInterval: (query) => (query.state.data?.rules.some((rule) => rule.last?.status === 'running') ? 3000 : 30_000),
    });
    const back = () => setView({ page: 'list' });

    /** The list has only the host of a web address; the form needs all of it. */
    const whole = async (rule: Rule, then: (rule: Rule) => View) => {
        try {
            setView(then(await api.get<Rule>(`/rules/${rule.id}`)));
        } catch (error) {
            toast.error(problem(error));
        }
    };

    const save = async () => {
        try {
            const url = URL.createObjectURL(new Blob([JSON.stringify(await api.get('/export'), null, 2)], { type: 'application/json' }));
            Object.assign(document.createElement('a'), { href: url, download: 'automation.json' }).click();
            setTimeout(() => URL.revokeObjectURL(url), 10_000);
        } catch (error) {
            toast.error(problem(error));
        }
    };

    const chosen = view.page === 'history' ? all.data?.rules.find((rule) => rule.id === view.rule) : undefined;
    const full = !!all.data && all.data.rules.length >= all.data.limits.rules;
    if (!loaded) return <Waiting />;
    return (
        <ServerContentBlock title={t('title')}>
<div dir={dir}>
            {!all.data ? (
                <>
                    <PageHeading title={t('title')} description={t('about')} />
                    <Pending error={all.error} again={() => void all.refetch()} />
                </>
            ) : view.page === 'edit' ? (
                <Editor all={all.data} rule={view.rule} draft={view.draft} onClose={back} />
            ) : chosen ? (
                <History all={all.data} rule={chosen} onClose={back} />
            ) : (
                <div className='autom-page'>
                    <PageHeading
                        title={t('title')}
                        description={t('about')}
                        actions={
                            manages && all.data.rules.length > 0 ? (
                                <div className='autom-acts'>
                                    <More full={full} onReady={() => setOpen('ready')} onFile={() => setOpen('file')} onPanel={all.data.rights.includes('schedule.read') ? () => setOpen('panel') : undefined} onSave={() => void save()} />
                                    <Button disabled={full} aria-describedby={full ? 'autom-full' : undefined} onClick={() => setView({ page: 'edit' })}>
                                        {t('new')}
                                    </Button>
                                </div>
                            ) : undefined
                        }
                    />
                    {all.data.limits.planned && !full && <p className='autom-quiet'>{t('used', { used: all.data.rules.length, count: all.data.limits.rules })}</p>}
                    {manages && full && (
                        <p id='autom-full' tabIndex={0} className='autom-full'>
                            {t('full', { count: all.data.limits.rules })}
                        </p>
                    )}
                    {all.data.missed_lines && all.data.rules.some((rule) => rule.on && rule.when.type === 'console') && <Alert type='info'>{t('missed_lines', { when: ago(all.data.missed_lines, locale) })}</Alert>}
                    {all.data.rules.length > 0 ? (
                        <List all={all.data} onEdit={(rule) => void whole(rule, (rule) => ({ page: 'edit', rule }))} onCopy={(rule) => void whole(rule, (rule) => ({ page: 'edit', draft: { ...rule, name: t('copy_of', { name: rule.name }).slice(0, 80) } }))} onHistory={(rule) => setView({ page: 'history', rule: rule.id })} />
                    ) : (
                        <section className='autom-first'>
                            <h2>{t(manages ? 'first.title' : 'first.none')}</h2>
                            {manages && (
                                <>
                                    <p className='autom-quiet'>{t('first.about', { zone: apart(here()) })}</p>
                                    <ReadyOnes all={all.data} onChange={(draft) => setView({ page: 'edit', draft })} />
                                    <div className='autom-first-more'>
                                        <Button onClick={() => setView({ page: 'edit' })}>{t('first.own')}</Button>
                                        {all.data.rights.includes('schedule.read') && (
                                            <Button isSecondary color='grey' onClick={() => setOpen('panel')}>
                                                {t('more.panel')}
                                            </Button>
                                        )}
                                        <Button isSecondary color='grey' onClick={() => setOpen('file')}>
                                            {t('more.file')}
                                        </Button>
                                    </div>
                                </>
                            )}
                        </section>
                    )}
                </div>
            )}
            {all.data && open === 'ready' && <ReadyOnes dialog all={all.data} onChange={(draft) => (setOpen(null), setView({ page: 'edit', draft }))} onClose={() => setOpen(null)} />}
            {all.data && open === 'file' && <FromFile all={all.data} onClose={() => setOpen(null)} />}
            {all.data && open === 'panel' && <FromPanel all={all.data} onClose={() => setOpen(null)} />}
</div>
        </ServerContentBlock>
    );
}

function More({ full, onReady, onFile, onPanel, onSave }: { full: boolean; onReady: () => void; onFile: () => void; onPanel?: () => void; onSave: () => void }) {
    const { t } = useWords();
    return (
        <>
            <Button isSecondary color='grey' disabled={full} aria-describedby={full ? 'autom-full' : undefined} onClick={onReady}>
                {t('more.ready')}
            </Button>
            <DropdownMenu
                triggerClassName='autom-plain'
                triggerContent={
                    <>
                        <Ellipsis aria-hidden />
                        <span className='autom-hidden'>{t('more.more')}</span>
                    </>
                }
            >
                {onPanel && (
                    <DropdownMenu.Item disabled={full} onClick={onPanel}>
                        {t('more.panel')}
                    </DropdownMenu.Item>
                )}
                <DropdownMenu.Item disabled={full} onClick={onFile}>
                    {t('more.file')}
                </DropdownMenu.Item>
                <DropdownMenu.Item onClick={onSave}>{t('more.save')}</DropdownMenu.Item>
            </DropdownMenu>
        </>
    );
}
