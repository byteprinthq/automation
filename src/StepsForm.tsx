import { Button, bytesToString, Input, Select, Switch, TextArea } from '@pterodactyl/sdk';
import { useMutation } from '@tanstack/react-query';
import { ArrowDown, ArrowUp, Trash2 } from 'lucide-react';
import { useEffect, useRef } from 'react';
import { rightsOf, useApi, type All, type OldFiles, type Step, type StepType, type When } from './api';
import { Conditions } from './conditions';
import { every } from './tree';
import { Field, Picks, Plain, Risk, useEmpty, Wrong } from './ui';
import { apart, exactly, span, useWords } from './words';

type Of<T extends StepType> = Extract<Step, { type: T }>;
const types: StepType[] = ['command', 'message', 'start', 'stop', 'restart', 'backup', 'files', 'web', 'mail', 'wait', 'await', 'branch', 'rule'];
const most = 15;

/** `inside`: the steps of one side of a branch, which holds no other branch. `room`: how many more the whole rule can take. */
export function StepsForm({ all, self, when, steps, bad, onChange, inside, room = most - every(steps).length }: { all: All; self?: number; when: When; steps: Step[]; bad: { place: number; error: unknown } | null; onChange: (steps: Step[]) => void; inside?: boolean; room?: number }) {
    const { t } = useWords();
    const others = all.rules.filter((rule) => rule.id !== self);
    const go = { go_on: false };
    const say = 'say {text}';
    const make: Record<StepType, () => Step> = {
        command: () => ({ type: 'command', text: '', ...go }),
        message: () => ({ type: 'message', text: '', with: say, ...go }),
        start: () => ({ type: 'start', ...go }),
        stop: () => ({ type: 'stop', ahead: 5, text: t('texts.stop'), with: say, ...go }),
        restart: () => ({ type: 'restart', ahead: 5, text: t('texts.restart'), with: say, ...go }),
        backup: () => ({ type: 'backup', room: false, ...go }),
        files: () => ({ type: 'files', folder: 'logs', pattern: '*.log.gz', days: 14, keep: 5, ...go }),
        web: () => ({ type: 'web', method: 'POST', url: '', body: '', ...go }),
        mail: () => ({ type: 'mail', to: 'me', text: '', ...go }),
        wait: () => ({ type: 'wait', seconds: 60, ...go }),
        rule: () => ({ type: 'rule', rule: others[0]!.id, ...go }),
        await: () => ({ type: 'await', match: 'all', if: [all.knows.players ? { type: 'players', is: 'none' } : { type: 'state', is: 'off' }], minutes: 30, ...go }),
        branch: () => ({ type: 'branch', match: 'all', if: [{ type: 'state', is: 'on' }], then: [], else: [], ...go }),
    };
    const no = (type: StepType) => (!all.limits.actions.includes(type) ? t('ready.no_action') : rightsOf({ type }).some((right) => !all.rights.includes(right)) ? t('ready.no_right') : type === 'rule' && !others.length ? t('hints.no_rules') : undefined);
    const switches = (step: Step, depth = 0): boolean =>
        step.type === 'stop' || step.type === 'restart' || (step.type === 'branch' && [...step.then, ...step.else].some((one) => switches(one, depth))) || (step.type === 'rule' && depth < 3 && !!all.rules.find((rule) => rule.id === step.rule)?.steps.some((one) => switches(one, depth + 1)));
    const move = (from: number, to: number) => {
        const next = [...steps];
        next.splice(to, 0, ...next.splice(from, 1));
        onChange(next);
    };
    return (
        <div className='autom-form'>
            {steps.length > 0 && (
                <ol className='autom-steps'>
                    {steps.map((step, place) => (
                        <li key={place} className='autom-step' data-bad={bad?.place === place || undefined}>
                            <div className='autom-step-head'>
                                <span className='autom-step-number'>{place + 1}</span>
                                <h3>{t(`act.${step.type}`)}</h3>
                                <Plain label={t('steps.up')} disabled={place === 0} onClick={() => move(place, place - 1)}>
                                    <ArrowUp aria-hidden />
                                </Plain>
                                <Plain label={t('steps.down')} disabled={place === steps.length - 1} onClick={() => move(place, place + 1)}>
                                    <ArrowDown aria-hidden />
                                </Plain>
                                <Plain label={t('steps.away')} onClick={() => onChange(steps.filter((_, other) => other !== place))}>
                                    <Trash2 aria-hidden />
                                </Plain>
                            </div>
                            {step.type === 'branch' ? (
                                <>
                                    <p className='autom-label'>{t('branch.if')}</p>
                                    <Conditions all={all} match={step.match} check={step.if} onChange={(match, check) => onChange(steps.map((one, other) => (other === place ? { ...step, match, if: check } : one)))} />
                                    {(['then', 'else'] as const).map((side) => (
                                        <section key={side} className='autom-side' aria-label={t(`branch.${side}`)}>
                                            <p className='autom-label'>{t(`branch.${side}`)}</p>
                                            <StepsForm inside room={room} all={all} self={self} when={when} steps={step[side]} bad={null} onChange={(next) => onChange(steps.map((one, other) => (other === place ? { ...step, [side]: next } : one)))} />
                                        </section>
                                    ))}
                                </>
                            ) : (
                                <One step={step} all={all} others={others} onChange={(next) => onChange(steps.map((one, other) => (other === place ? next : one)))} />
                            )}
                            {when.type === 'console' && switches(step) && <Risk>{t('hints.risk')}</Risk>}
                            {((steps.length > 1 && place < steps.length - 1) || step.type === 'await') && step.type !== 'wait' && step.type !== 'branch' && <Switch label={t(step.type === 'await' ? 'steps.go_anyway' : 'steps.go_on')} checked={step.go_on} onChange={(go_on) => onChange(steps.map((one, other) => (other === place ? { ...one, go_on } : one)))} />}
                            {bad?.place === place && <Bad error={bad.error} />}
                        </li>
                    ))}
                </ol>
            )}
            {room > 0 ? (
                <div className='autom-add'>
                    <p className='autom-label'>{t(steps.length ? 'steps.more' : 'steps.first')}</p>
                    <Picks label={t('steps.first')} picked={[]} options={types.filter((type) => !all.limits.withheld.includes(type) && !(inside && type === 'branch')).map((type) => ({ value: type, label: t(type === 'mail' && all.bot ? 'act.mail_zrzur' : `act.${type}`), disabled: !!no(type), why: no(type) }))} onPick={(type) => onChange([...steps, make[type]()])} />
                </div>
            ) : (
                <p className='autom-quiet'>{t('steps.full', { count: most })}</p>
            )}
        </div>
    );
}

function Bad({ error }: { error: unknown }) {
    const at = useRef<HTMLDivElement>(null);
    useEffect(() => void at.current?.scrollIntoView({ block: 'center', behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' }), [error]);
    return (
        <div ref={at}>
            <Wrong error={error} />
        </div>
    );
}

function One({ step, all, others, onChange }: { step: Step; all: All; others: All['rules']; onChange: (step: Step) => void }) {
    const { t, locale } = useWords();
    const empty = useEmpty('text' in step ? (step.text ?? '') : '');
    switch (step.type) {
        case 'command':
            return <Field wide label={t('fields.command')} help={t('hints.command')} wrong={empty.wrong}>{(id, about) => <Input {...empty.props} id={id} aria-describedby={about} className='autom-code' dir='ltr' spellCheck={false} autoCapitalize='off' maxLength={500} value={step.text} onChange={(event) => onChange({ ...step, text: event.target.value })} />}</Field>;
        case 'message':
            return (
                <>
                    <Field wide label={t('fields.message')} wrong={empty.wrong}>{(id) => <Input {...empty.props} id={id} maxLength={300} value={step.text} onChange={(event) => onChange({ ...step, text: event.target.value })} />}</Field>
                    <How value={step.with} onChange={(text) => onChange({ ...step, with: text })} />
                </>
            );
        case 'start':
            return <p className='autom-quiet'>{t('hints.start')}</p>;
        case 'stop':
        case 'restart': {
            const warns = all.rights.includes('control.console');
            return (
                <>
                    <div className='autom-fields'>
                        <Field label={t('fields.ahead')}>
                            {(id) => (
                                <Select
                                    id={id}
                                    value={step.ahead}
                                    options={[0, ...(warns ? [1, 5, 10, 15, 30] : [])].map((minutes) => ({ value: minutes, label: minutes ? span(minutes * 60, locale) : t('fields.at_once') }))}
                                    onChange={(ahead) => onChange({ ...step, ahead: Number(ahead), text: step.text || t(`texts.${step.type}`), with: step.with || 'say {text}' })}
                                />
                            )}
                        </Field>
                        {step.ahead > 0 && <Field wide label={t('fields.message')} help={t('hints.countdown')} wrong={empty.wrong}>{(id, about) => <Input {...empty.props} id={id} aria-describedby={about} maxLength={300} value={step.text ?? ''} onChange={(event) => onChange({ ...step, text: event.target.value })} />}</Field>}
                    </div>
                    {step.ahead > 0 && <How value={step.with ?? ''} onChange={(text) => onChange({ ...step, with: text })} />}
                    {step.type === 'restart' && <p className='autom-quiet'>{t('hints.restart')}</p>}
                </>
            );
        }
        case 'backup':
            return (
                <>
                    <p className='autom-quiet'>{t('hints.backup')}</p>
                    <Switch label={t('fields.room')} description={t('hints.room')} disabled={!step.room && !all.rights.includes('backup.delete')} checked={step.room} onChange={(room) => onChange({ ...step, room })} />
                </>
            );
        case 'files':
            return <Files step={step} may={rightsOf(step).every((right) => all.rights.includes(right))} onChange={onChange} />;
        case 'web':
            return (
                <>
                    <Field wide label={t('fields.url')} help={t('hints.url')}>{(id, about) => <Input id={id} aria-describedby={about} type='url' dir='ltr' placeholder='https://' maxLength={1000} value={step.url} onChange={(event) => onChange({ ...step, url: event.target.value })} />}</Field>
                    <Picks one label={t('fields.method')} picked={[step.method]} options={(['POST', 'GET'] as const).map((value) => ({ value, label: t(`fields.${value.toLowerCase()}`) }))} onPick={(method) => onChange({ ...step, method })} />
                    {step.method === 'POST' && <Field wide label={t('fields.body')} help={t('hints.body')}>{(id, about) => <TextArea id={id} aria-describedby={about} className='autom-code' dir='ltr' spellCheck={false} rows={3} maxLength={4000} placeholder='{"content": "{server}: {rule}"}' value={step.body ?? ''} onChange={(event) => onChange({ ...step, body: event.target.value })} />}</Field>}
                </>
            );
        case 'mail':
            return (
                <>
                    <Field label={t('fields.to_whom')}>{(id) => <Select id={id} value={step.to ?? 'me'} options={(['me', 'owner'] as const).map((value) => ({ value, label: t(`fields.to_${value}`) }))} onChange={(to) => onChange({ ...step, to: to === 'owner' ? 'owner' : 'me' })} />}</Field>
                    <Field wide label={t('fields.mail')} help={t(all.bot ? 'hints.mail_zrzur' : 'hints.mail')} wrong={empty.wrong}>{(id, about) => <TextArea {...empty.props} id={id} aria-describedby={about} rows={3} maxLength={1000} value={step.text} onChange={(event) => onChange({ ...step, text: event.target.value })} />}</Field>
                </>
            );
        case 'wait':
            return (
                <div className='autom-fields'>
                    <Field label={t('fields.wait')}>{(id) => <Select id={id} value={step.seconds} options={[...new Set([10, 30, 60, 120, 300, 600, 900, 1800, 3600, 7200, step.seconds])].sort((a, b) => a - b).map((seconds) => ({ value: seconds, label: span(seconds, locale) }))} onChange={(seconds) => onChange({ ...step, seconds: Number(seconds) })} />}</Field>
                </div>
            );
        case 'await':
            return (
                <>
                    <p className='autom-quiet'>{t('hints.await')}</p>
                    <Conditions all={all} match={step.match} check={step.if} onChange={(match, check) => onChange({ ...step, match, if: check })} />
                    <div className='autom-fields'>
                        <Field label={t('fields.at_most')}>{(id) => <Select id={id} value={step.minutes} options={[...new Set([1, 5, 10, 15, 30, 60, 120, 240, step.minutes])].sort((a, b) => a - b).map((value) => ({ value, label: span(value * 60, locale) }))} onChange={(minutes) => onChange({ ...step, minutes: Number(minutes) })} />}</Field>
                    </div>
                </>
            );
        case 'branch':
            return null;
        case 'rule':
            return <Field wide label={t('fields.rule')} help={t('hints.rule')}>{(id, about) => <Select id={id} aria-describedby={about} value={step.rule} options={others.map((rule) => ({ value: rule.id, label: rule.name }))} onChange={(rule) => onChange({ ...step, rule: Number(rule) })} />}</Field>;
    }
}

/** Games say things in different ways; most take "say". */
function How({ value, onChange }: { value: string; onChange: (value: string) => void }) {
    const { t } = useWords();
    return (
        <details className='autom-how'>
            <summary>{t('fields.with')}</summary>
            <Field label={t('fields.with_command')} help={t('hints.with')}>{(id, about) => <Input id={id} aria-describedby={about} className='autom-code' dir='ltr' spellCheck={false} maxLength={100} value={value} onChange={(event) => onChange(event.target.value)} />}</Field>
        </details>
    );
}

function Files({ step, may, onChange }: { step: Of<'files'>; may: boolean; onChange: (step: Step) => void }) {
    const { t, locale } = useWords();
    const api = useApi();
    const look = useMutation({ mutationFn: () => api.post<OldFiles>('/files', { step }) });
    const change = (part: Partial<Of<'files'>>) => {
        look.reset();
        onChange({ ...step, ...part });
    };
    const number = (text: string, least: number, most: number) => Math.min(most, Math.max(least, Math.trunc(Number(text)) || least));
    return (
        <>
            <div className='autom-fields'>
                <Field label={t('fields.folder')}>{(id) => <Input id={id} className='autom-code' dir='ltr' spellCheck={false} maxLength={200} value={step.folder} onChange={(event) => change({ folder: event.target.value })} />}</Field>
                <Field label={t('fields.pattern')} help={t('hints.pattern')}>{(id, about) => <Input id={id} aria-describedby={about} className='autom-code' dir='ltr' spellCheck={false} maxLength={100} value={step.pattern} onChange={(event) => change({ pattern: event.target.value })} />}</Field>
                <Field label={t('fields.days')}>{(id) => <Input id={id} type='number' inputMode='numeric' min={1} max={3650} defaultValue={step.days} onChange={(event) => change({ days: number(event.target.value, 1, 3650) })} />}</Field>
                <Field label={t('fields.keep')}>{(id) => <Input id={id} type='number' inputMode='numeric' min={0} max={1000} defaultValue={step.keep} onChange={(event) => change({ keep: number(event.target.value, 0, 1000) })} />}</Field>
            </div>
            {may && (
                <div>
                    <Button size='small' isSecondary color='grey' isLoading={look.isPending} onClick={() => look.mutate()}>
                        {t('files.look')}
                    </Button>
                </div>
            )}
            <Wrong error={look.error} />
            {look.data && (
                <div className='autom-in' aria-live='polite'>
                    <p className='autom-quiet'>{look.data.files.length ? t('try.files', { count: look.data.files.length, size: apart(bytesToString(look.data.files.reduce((sum, file) => sum + file.size, 0))) }) : t('notes.no_files')}</p>
                    {look.data.files.length > 0 && (
                        <ul className='autom-names autom-long' tabIndex={0} aria-label={t('files.found')}>
                            {look.data.files.map((file) => (
                                <li key={file.name}>
                                    <bdi>{file.name}</bdi>
                                    <span className='autom-quiet'>{exactly(file.changed, locale)}</span>
                                </li>
                            ))}
                        </ul>
                    )}
                    {look.data.more > 0 && <p className='autom-quiet'>{t('files.more', { count: look.data.more })}</p>}
                </div>
            )}
        </>
    );
}
