import type { Cond, Only, Step } from './api';
import { here } from './words';

/** "Only if" as a list with "all" or "any": the three switches of 1.0.3 are such a list, too. */
export function asList(only: Only): { match: 'all' | 'any'; check: Cond[] } {
    if (only.check) return { match: only.match ?? 'all', check: only.check };
    const zone = only.zone ?? here();
    return {
        match: 'all',
        check: [
            ...(only.state ? [{ type: 'state' as const, is: only.state }] : []),
            ...(only.hours ? [{ type: 'hours' as const, ...only.hours, zone }] : []),
            ...(only.days ? [{ type: 'days' as const, days: only.days, zone }] : []),
        ],
    };
}

/** Every step, those inside a branch as well. */
export const every = (steps: Step[]): Step[] => steps.flatMap((step) => (step.type === 'branch' ? [step, ...step.then, ...step.else] : [step]));
