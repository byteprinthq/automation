import { Button, cn, Dialog, Spinner } from '@pterodactyl/sdk';
import { useId, useState, type ButtonHTMLAttributes, type ComponentProps, type ReactNode } from 'react';
import { useWords } from './words';

/** Loading and "did not work", the same everywhere. */
export function Pending({ error, again }: { error: unknown; again: () => void }) {
    const { t, problem } = useWords();
    return error ? (
        <div role='alert' className='autom-problem'>
            <p>{problem(error)}</p>
            <Button isSecondary color='grey' onClick={again}>
                {t('again')}
            </Button>
        </div>
    ) : (
        <Waiting />
    );
}

export const Waiting = () => (
    <div className='autom-waiting'>
        <Spinner />
    </div>
);

export const Wrong = ({ error }: { error: unknown }) => {
    const { problem } = useWords();
    return error ? (
        <p role='alert' className='autom-wrong'>
            {problem(error)}
        </p>
    ) : null;
};

export type Tone = 'good' | 'bad' | 'warn' | 'busy' | 'off';

/** A small dot in front of a word. The word says it, the colour only helps. */
export const Dot = ({ tone }: { tone: Tone }) => <span aria-hidden className={cn('autom-dot', `autom-dot-${tone}`)} />;

/** Something to think about before it is saved. */
export const Risk = ({ children }: { children: string }) => (
    <span className='autom-risk'>
        <Dot tone='warn' /> {children}
    </span>
);

/** A button that is only its sign, without a box around it. */
export const Plain = ({ label, className, ...rest }: { label: string } & ButtonHTMLAttributes<HTMLButtonElement>) => (
    <button type='button' aria-label={label} title={label} className={cn('autom-plain', className)} {...rest} />
);

export function Field({ label, help, wrong, wide, children }: { label: string; help?: ReactNode; wrong?: ReactNode; wide?: boolean; children: (id: string, described: string | undefined) => ReactNode }) {
    const id = useId();
    const about = help ? `${id}-about` : undefined;
    return (
        <div className={cn('autom-field', wide && 'autom-field-wide')}>
            <label htmlFor={id}>{label}</label>
            {children(id, about)}
            {wrong}
            {about && (
                <p id={about} className='autom-quiet'>
                    {help}
                </p>
            )}
        </div>
    );
}

/** One or several of a few, as small buttons. The chosen ones have the edge in the accent colour. */
export function Picks<T extends string | number>({ label, options, picked, onPick, one }: { label: string; options: { value: T; label: string; disabled?: boolean; why?: string }[]; picked: T[]; onPick: (value: T) => void; one?: boolean }) {
    // Not in a title: that would be there for a mouse only.
    const reasons = [...new Set(options.flatMap((option) => (option.disabled && option.why ? [option.why] : [])))];
    const about = useId();
    return (
        <>
        <div aria-describedby={reasons.length ? about : undefined} role={one ? 'radiogroup' : 'group'} aria-label={label} className='autom-picks'>
            {options.map(({ value, label, disabled }) => {
                const on = picked.includes(value);
                return (
                    <button key={value} type='button' {...(one ? { role: 'radio', 'aria-checked': on } : { 'aria-pressed': on })} data-on={on || undefined} disabled={disabled} onClick={() => onPick(value)}>
                        {label}
                    </button>
                );
            })}
        </div>
        {reasons.length > 0 && (
            <p id={about} className='autom-quiet'>
                {reasons.map((why) => `${options.filter((option) => option.disabled && option.why === why).map((option) => option.label).join(', ')}: ${why}`).join(' ')}
            </p>
        )}
        </>
    );
}

/** What has to be written is asked for at once, not only when it is saved. */
export function useEmpty(value: string) {
    const { t } = useWords();
    const [seen, setSeen] = useState(false);
    const empty = seen && value.trim() === '';
    return { props: { onBlur: () => setSeen(true), onInput: () => setSeen(true), 'aria-invalid': empty || undefined }, wrong: empty ? <p role='alert' className='autom-wrong'>{t('stops.empty')}</p> : null };
}

/** A dialog of the panel in the direction of the language. */
export function Box({ children, title, description, ...rest }: ComponentProps<typeof Dialog>) {
    const { dir } = useWords();
    return (
        <Dialog title={<span dir={dir} className='autom-turn'>{title}</span>} description={description && <span dir={dir} className='autom-turn'>{description}</span>} {...rest}>
            <div dir={dir} className='autom-dialog'>{children}</div>
        </Dialog>
    );
}
