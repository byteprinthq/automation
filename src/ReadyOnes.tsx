import { Button, toast } from '@pterodactyl/sdk';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useApi, type All, type Draft } from './api';
import { ready, type Ready } from './ready';
import { Sentence } from './Sentence';
import { apart, here, useWords } from './words';
import { Box } from './ui';

/** Rules to take with one press, or to change first. */
export function ReadyOnes({ all, dialog, onChange, onClose }: { all: All; dialog?: boolean; onChange: (draft: Draft) => void; onClose?: () => void }) {
    const { t, problem } = useWords();
    const api = useApi();
    const queries = useQueryClient();
    const take = useMutation({
        mutationFn: ({ draft }: Ready) => api.post('/rules', { ...draft, on: true }),
        onSuccess: (_, { draft }) => {
            toast.success(t('taken', { name: draft.name }));
            void queries.invalidateQueries({ queryKey: api.key('all') });
            onClose?.();
        },
        onError: (error) => toast.error(problem(error)),
    });
    const list = (
        <ul className='autom-ready'>
            {ready(t, all).map((one) => (
                <li key={one.id} data-off={one.no ? '' : undefined}>
                    <h3>{one.draft.name}</h3>
                    <Sentence rule={one.draft} />
                    {one.no ? (
                        <p className='autom-quiet'>{t(`ready.no_${one.no}`)}</p>
                    ) : (
                        <div className='autom-acts'>
                            <Button size='small' isLoading={take.isPending && take.variables.id === one.id} disabled={take.isPending} onClick={() => take.mutate(one)}>
                                {t('ready.take')}
                            </Button>
                            <Button size='small' isSecondary color='grey' disabled={take.isPending} onClick={() => onChange(one.draft)}>
                                {t('ready.change')}
                            </Button>
                        </div>
                    )}
                </li>
            ))}
        </ul>
    );
    return dialog ? (
        <Box open onClose={() => onClose?.()} title={t('more.ready')} description={t('ready.about', { zone: apart(here()) })}>
            {list}
        </Box>
    ) : (
        list
    );
}
