import type { Draft, Rule, Step } from './api';
import { usePhrases } from './phrases';
import { asList } from './tree';
import { first, useWords } from './words';

/** The whole rule as a list a person reads from top to bottom: when, only if, then, with both sides of a branch. */
export function Outline({ rule, rules }: { rule: Pick<Draft, 'when' | 'only' | 'steps'> & Partial<Pick<Rule, 'by' | 'mine'>>; rules?: Rule[] }) {
    const { t, locale } = useWords();
    const say = usePhrases(rules);
    const { match, check } = asList(rule.only);
    const limit = say.limit(rule.only);
    const by = rule.mine === false ? rule.by : undefined;
    const steps = (all: Step[], start: boolean) => (
        <ol className='autom-outline-steps'>
            {all.map((step, place) => (
                <li key={place}>
                    {step.type === 'branch' ? (
                        <>
                            <span>{first(t('outline.if', { what: say.conds(step.if, step.match) }), locale)}</span>
                            {steps(step.then, false)}
                            {step.else.length > 0 && (
                                <>
                                    <span>{t('outline.otherwise')}</span>
                                    {steps(step.else, false)}
                                </>
                            )}
                        </>
                    ) : (
                        first(say.step(step, start && place === 0 ? rule.when : undefined, by), locale)
                    )}
                </li>
            ))}
        </ol>
    );
    return (
        <dl className='autom-outline'>
            <dt>{t('when.word')}</dt>
            <dd>{first(say.when(rule.when), locale)}</dd>
            {check.length > 0 && (
                <>
                    <dt>{t('only.word')}</dt>
                    <dd>
                        {check.length > 1 && <span className='autom-quiet'>{t(`cond.match_${match}`)}</span>}
                        <ul>
                            {check.map((one, place) => (
                                <li key={place}>{first(say.cond(one), locale)}</li>
                            ))}
                        </ul>
                    </dd>
                </>
            )}
            {limit && (
                <>
                    <dt>{t('only.limit')}</dt>
                    <dd>{first(limit, locale)}</dd>
                </>
            )}
            <dt>{t('does.word')}</dt>
            <dd>{rule.steps.length ? steps(rule.steps, true) : <span className='autom-quiet'>{t('does.nothing')}</span>}</dd>
        </dl>
    );
}
