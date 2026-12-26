import { Button, Card, Input, toast, useNavigationBlocker } from '@pterodactyl/sdk';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useEffect, useRef, useState } from 'react';
import { stopOf, useApi, type All, type Draft, type Rule } from './api';
import { Back } from './History';
import { OnlyForm } from './OnlyForm';
import { Outline } from './Outline';
import { StepsForm } from './StepsForm';
import { Trying } from './Trying';
import { Box, Field, Wrong } from './ui';
import { WhenForm } from './WhenForm';
import { here, useWords } from './words';
import { freely, letGo, sure } from './step';

/** Times that are still being typed are left out of the sentence, not out of the form. */
const calm = (draft: Draft): Draft => (draft.when.type === 'time' && 'times' in draft.when.at ? { ...draft, when: { ...draft.when, at: { ...draft.when.at, times: draft.when.at.times.filter(Boolean) } } } : draft);

/** When, only if, then. The sentence above says all the time what comes out of it. */
export function Editor({ all, rule, draft, onClose }: { all: All; rule?: Rule; draft?: Draft; onClose: () => void }) {
    const { t } = useWords();
    const api = useApi();
    const queries = useQueryClient();
    const [wish, setWish] = useState<Draft>(() => {
        const { name, when, only, steps } = rule ?? draft ?? { name: '', when: { type: 'time', at: { kind: 'daily', times: ['04:00'], zone: here() } }, only: {}, steps: [] };
        return { name, when, only, steps };
    });
    const [first] = useState(() => JSON.stringify(wish));
    const [trying, setTrying] = useState(false);
    const [leaving, setLeaving] = useState(false);
    const top = useRef<HTMLHeadingElement>(null);
    useEffect(() => {
        window.scrollTo({ top: 0 });
        top.current?.focus();
    }, []);
    const ready = calm(wish);
    const save = useMutation({
        mutationFn: () => (rule ? api.put(`/rules/${rule.id}`, { ...ready, on: rule.on }) : api.post('/rules', { ...ready, on: true })),
        onSuccess: () => {
            toast.success(t(rule ? 'saved' : 'made'));
            void queries.invalidateQueries({ queryKey: api.key('all') });
            letGo();
            onClose();
        },
    });
    const change = (part: Partial<Draft>) => {
        if (save.error) save.reset();
        setWish((before) => ({ ...before, ...part }));
    };
    const bad = stopOf(save.error).about?.step;
    const changed = JSON.stringify(wish) !== first;
    useNavigationBlocker(() => changed && !freely(), { confirm: sure(t('leave.about')) });
    const leave = () => (changed ? setLeaving(true) : onClose());
    const named = wish.name.trim() !== '';
    return (
        <div className='autom-page autom-editor'>
            <Back onClick={leave} />
            <header className='autom-head'>
                <h1 ref={top} tabIndex={-1}>
                    {t(rule ? 'editor.edit' : 'editor.new')}
                </h1>
                <Outline rule={ready} rules={all.rules} />
            </header>
            <Card title={t('when.word')} className='autom-part autom-part-when'>
                <WhenForm all={all} when={wish.when} onChange={(when) => change({ when })} />
            </Card>
            <Card title={t('only.word')} className='autom-part autom-part-only'>
                <OnlyForm all={all} only={wish.only} onChange={(only) => change({ only })} />
            </Card>
            <Card title={t('does.word')} className='autom-part autom-part-then'>
                <StepsForm all={all} self={rule?.id} when={wish.when} steps={wish.steps} bad={typeof bad === 'number' ? { place: bad, error: save.error } : null} onChange={(steps) => change({ steps })} />
            </Card>
            <Card className='autom-part autom-part-name'>
                <Field label={t('editor.name')}>{(id) => <Input id={id} maxLength={80} value={wish.name} placeholder={t('editor.name_like')} onChange={(event) => change({ name: event.target.value })} />}</Field>
                {rule && rule.by && <p className='autom-quiet'>{t('editor.yours')}</p>}
            </Card>
            {bad === undefined && <Wrong error={save.error} />}
            <div className='autom-ends autom-save'>
                <Button isSecondary color='grey' onClick={leave}>
                    {t('cancel')}
                </Button>
                <Button isSecondary color='grey' disabled={!wish.steps.length} onClick={() => setTrying(true)}>
                    {t('try.name')}
                </Button>
                <Button isLoading={save.isPending} disabled={!wish.steps.length || !named} onClick={() => save.mutate()}>
                    {t('save')}
                </Button>
            </div>
            {(!wish.steps.length || !named) && <p className='autom-quiet autom-need'>{t(wish.steps.length ? 'editor.need_name' : 'editor.need_step')}</p>}
            {trying && <Trying draft={{ ...ready, name: ready.name.trim() || t('editor.new') }} id={rule?.id} rules={all.rules} onClose={() => setTrying(false)} />}
            <Box open={leaving} onClose={() => setLeaving(false)} title={t('leave.title')} description={t('leave.about')}>
                <div className='autom-ends'>
                    <Button isSecondary color='grey' onClick={() => setLeaving(false)}>
                        {t('leave.stay')}
                    </Button>
                    <Button color='red' onClick={() => (letGo(), onClose())}>
                        {t('leave.go')}
                    </Button>
                </div>
            </Box>
        </div>
    );
}
