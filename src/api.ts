import { http, httpErrorToHuman, useCurrentServerRequired, type useExtensionTranslation } from '@pterodactyl/sdk';

export type Zone = { zone: string };
export type At = Zone &
    (
        | { kind: 'daily'; times: string[] }
        | { kind: 'weekly'; days: number[]; times: string[] }
        | { kind: 'monthly'; day: number; times: string[] }
        | { kind: 'minutes'; every: number }
        | { kind: 'hours'; every: number; minute: number }
        | { kind: 'cron'; cron: string }
    );
export type Measure = 'cpu' | 'memory' | 'disk';
export type When =
    | { type: 'time'; at: At }
    | { type: 'on' | 'off' | 'crash' | 'hand' }
    | { type: Measure; over: number; minutes: number }
    | { type: 'console'; text: string; ignore_chat?: boolean }
    | { type: 'empty'; minutes: number }
    | { type: 'backup'; result: 'done' | 'failed' };
export interface Only {
    state?: 'on' | 'off';
    hours?: { from: string; to: string };
    days?: number[];
    zone?: string;
    limit?: { times: number; minutes: number; tell: boolean };
}
export type Step = { go_on: boolean } & (
    | { type: 'command'; text: string }
    | { type: 'message'; text: string; with: string }
    | { type: 'start' }
    | { type: 'stop' | 'restart'; ahead: number; text?: string; with?: string }
    | { type: 'backup'; room: boolean }
    | { type: 'files'; folder: string; pattern: string; days: number; keep: number }
    | { type: 'web'; method: 'GET' | 'POST'; url: string; body?: string }
    | { type: 'mail'; to?: 'me' | 'owner'; text: string }
    | { type: 'wait'; seconds: number }
    | { type: 'rule'; rule: number }
);
export type StepType = Step['type'];
export interface Draft {
    name: string;
    when: When;
    only: Only;
    steps: Step[];
}
export interface Log {
    type: StepType;
    status: 'running' | 'done' | 'failed' | 'cancelled' | 'skipped';
    from: number;
    to?: number;
    note?: string;
    text?: string;
    ahead?: number;
    seconds?: number;
    folder?: string;
    pattern?: string;
    name?: string;
    host?: string;
    code?: number;
    count?: number;
    bytes?: number;
    more?: number;
}
export interface Run {
    id: number;
    rule: number;
    status: 'running' | 'done' | 'failed' | 'cancelled' | 'skipped';
    why: { type: string; at?: string; line?: string; value?: number; name?: string; result?: string };
    note: string | null;
    by: string;
    log: Log[];
    step: number;
    steps: number;
    until: string | null;
    again: number;
    started: string;
    finished: string | null;
}
export interface Rule extends Draft {
    id: number;
    on: boolean;
    note: string | null;
    by: string;
    /** Made by the reader. */
    mine?: boolean;
    next: string | null;
    last?: Run | null;
}
export interface Limits {
    rules: number;
    shortest: number;
    often: number;
    days: number;
    console: boolean;
    actions: StepType[];
    /** The number of rules comes from the server's plan. */
    planned: boolean;
    /** Actions, and "console", the server's plan leaves out: not offered. */
    withheld: (StepType | 'console')[];
}
export interface All {
    /** Zrzur Bot is there */
    bot: boolean;
    rules: Rule[];
    limits: Limits;
    rights: string[];
    knows: { chat: boolean; players: boolean; memory: boolean; disk: boolean; cpu: boolean };
    missed_lines: string | null;
}
export interface Tried {
    type: StepType;
    would: 'do' | 'skip' | 'fail';
    note?: string;
    text?: string;
    ahead?: number;
    replaces?: string;
    count?: number;
    bytes?: number;
    names?: string[];
    host?: string;
    name?: string;
    seconds?: number;
    steps?: Tried[];
}
export interface Trial {
    state: 'on' | 'off' | null;
    only: { what: 'state' | 'hours' | 'days' | 'limit'; good: boolean }[];
    steps: Tried[];
}
export interface OldFiles {
    files: { name: string; size: number; changed: string }[];
    more: number;
}
export interface PanelSchedule {
    id: number;
    active: boolean;
    left: string[];
    /** Files its backup leaves out; a rule backs up everything. */
    skips: string[];
    problem: string | null;
    rule: Draft;
}

/** What the panel asks for before a person may have a rule do this. */
export const rightsOf = (step: { type: StepType; ahead?: number; room?: boolean }): string[] => {
    const own: Partial<Record<StepType, string[]>> = {
        command: ['control.console'],
        message: ['control.console'],
        start: ['control.start'],
        stop: ['control.stop'],
        restart: ['control.restart'],
        backup: ['backup.create'],
        files: ['file.read', 'file.delete'],
    };
    return [...(own[step.type] ?? []), ...(step.ahead ? ['control.console'] : []), ...(step.room ? ['backup.delete'] : [])];
};

const long = { timeout: 45_000 };

export function useApi() {
    const { uuid } = useCurrentServerRequired().attributes;
    const at = `/api/client/servers/${uuid}/extensions/automation`;
    return {
        key: (...rest: (string | number)[]) => ['automation', uuid, ...rest],
        get: async <T>(path: string) => (await http.get<T>(at + path, long)).data,
        post: async <T = unknown>(path: string, body: object = {}) => (await http.post<T>(at + path, body, long)).data,
        put: async <T = unknown>(path: string, body: object) => (await http.put<T>(at + path, body, long)).data,
        remove: async (path: string) => (await http.delete(at + path, long)).data,
    };
}

export type Say = ReturnType<typeof useExtensionTranslation>['t'];
type Stop = { stop?: string; about?: Record<string, string | number> };

/** Our own answers carry a word when something cannot be done; the languages have a sentence for each. */
export const stopOf = (error: unknown): Stop => (error as { response?: { data?: Stop } } | null)?.response?.data ?? {};

export function problem(t: Say, error: unknown): string {
    const { stop, about = {} } = stopOf(error);
    return typeof stop === 'string' ? t(`stops.${stop}`, { name: '', right: '', count: '', minutes: '', least: '', most: '', ...about }) : httpErrorToHuman(error);
}
