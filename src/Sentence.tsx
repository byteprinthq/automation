import type { Draft, Rule } from './api';
import { usePhrases } from './phrases';
import { first, useWords } from './words';

/** The whole rule as one sentence. */
export function Sentence({ rule, rules }: { rule: Pick<Draft, 'when' | 'only' | 'steps'> & Partial<Pick<Rule, 'by' | 'mine'>>; rules?: Rule[] }) {
    const { t, locale } = useWords();
    const say = usePhrases(rules);
    const only = say.only(rule.only);
    const limit = say.limit(rule.only);
    const comma = t('comma');
    const space = locale.startsWith('zh') ? '' : ' ';
    return (
        <p className='autom-sentence'>
            {rule.when.type === 'time' ? (
                <span className='autom-word autom-when'>{first(say.when(rule.when), locale)}</span>
            ) : (
                <>
                    <span className='autom-word'>{t('when.word')}</span>
                    {space}
                    <span className='autom-when'>{say.when(rule.when)}</span>
                </>
            )}
            {only.length > 0 && (
                <>
                    {comma}
                    <span className='autom-word'>{first(t('only.word'), locale, false)}</span>
                    {space}
                    <span className='autom-only'>{only.join(t('and'))}</span>
                </>
            )}
            {limit && comma}
            {limit && <span className='autom-only'>{limit}</span>}
            {comma}
            {rule.steps.length === 0 ? <span className='autom-quiet'>{t('does.nothing')}</span> : <span className='autom-then'>{rule.steps.map((step, place) => say.step(step, place ? undefined : rule.when, rule.mine === false ? rule.by : undefined)).join(t('then'))}</span>}
        </p>
    );
}
