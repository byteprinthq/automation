import type { All, Draft, Say, Step } from './api';
import { rightsOf } from './api';
import { here } from './words';

export interface Ready {
    id: string;
    draft: Draft;
    /** Why it cannot be taken here: a word under "ready.no" */
    no: 'right' | 'action' | 'players' | 'limit' | null;
}

const stop = { go_on: false };

/** Rules many servers want, to take with one press. The words in them are in the language of the person who takes them. */
export function ready(t: Say, all: All): Ready[] {
    const zone = here();
    const say = 'say {text}';
    const steps = {
        restart: (ahead: number): Step => ({ type: 'restart', ahead, text: t('texts.restart'), with: say, ...stop }),
        mail: (text: string): Step => ({ type: 'mail', to: 'me', text, ...stop }),
    };
    const drafts: Record<string, Omit<Draft, 'name'>> = {
        nightly: { when: { type: 'time', at: { kind: 'daily', times: ['04:00'], zone } }, only: {}, steps: [steps.restart(10)] },
        // Without "only if it is off": the node often starts it again first, and the mail has to go out all the same.
        crash: { when: { type: 'crash' }, only: { limit: { times: 3, minutes: 60, tell: true } }, steps: [{ type: 'start', ...stop }, steps.mail(t('texts.crash'))] },
        safe: { when: { type: 'time', at: { kind: 'weekly', days: [1], times: ['05:00'], zone } }, only: {}, steps: [{ type: 'backup', room: false, ...stop }, steps.restart(5)] },
        empty: { when: { type: 'empty', minutes: 30 }, only: {}, steps: [{ type: 'stop', ahead: 0, ...stop }] },
        logs: { when: { type: 'time', at: { kind: 'daily', times: ['06:00'], zone } }, only: {}, steps: [{ type: 'files', folder: 'logs', pattern: '*.log.gz', days: 14, keep: 5, ...stop }] },
        hello: { when: { type: 'time', at: { kind: 'hours', every: 1, minute: 0, zone } }, only: { state: 'on' }, steps: [{ type: 'message', text: t('texts.hello'), with: say, ...stop }] },
        memory: { when: { type: 'memory', over: 90, minutes: 10 }, only: {}, steps: [steps.mail(t('texts.memory'))] },
        disk: { when: { type: 'disk', over: 90, minutes: 5 }, only: {}, steps: [steps.mail(t('texts.disk'))] },
        backup: { when: { type: 'backup', result: 'failed' }, only: {}, steps: [steps.mail(t('texts.backup'))] },
    };
    return Object.entries(drafts)
        .filter(([, draft]) => !draft.steps.some((step) => all.limits.withheld.includes(step.type)))
        .map(([id, draft]) => {
        const needs = [...draft.steps.flatMap((step) => rightsOf(step)), ...(id === 'backup' ? ['backup.read'] : [])];
        const no = draft.steps.some((step) => !all.limits.actions.includes(step.type))
            ? 'action'
            : needs.some((right) => !all.rights.includes(right))
              ? 'right'
              : id === 'empty' && !all.knows.players
                ? 'players'
                : (id === 'memory' && !all.knows.memory) || (id === 'disk' && !all.knows.disk)
                  ? 'limit'
                  : null;
        return { id, draft: { name: t(`ready.${id}`), ...draft }, no };
    });
}
