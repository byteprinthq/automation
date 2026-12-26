import type { Cond, Only, Rule, Say, Step, When } from './api';
import { apart, clock, list, percent, span, useWords, weekday } from './words';

/** A rule in words, always from the same phrases: in the list, in the form and for the ready ones. */
export function phrases(t: Say, locale: string, names: Map<number, string>) {
    const times = (all: string[]) => list(all.map((time) => clock(time, locale)), locale);
    // In these sentences Russian needs the other case, and only "one minute" and "one second" look different in it.
    const length = (seconds: number) => (locale.startsWith('ru') ? span(seconds, locale).replace(/(минут|секунд)а$/, '$1у') : span(seconds, locale));
    const minutes = (count: number) => length(count * 60);
    const zone = (name: string | undefined) => (name ? ` (${apart(name)})` : '');

    const when = (one: When): string => {
        switch (one.type) {
            case 'time': {
                const { at } = one;
                switch (at.kind) {
                    case 'daily':
                        return t('when.daily', { times: times(at.times) }) + zone(at.zone);
                    case 'weekly':
                        return t('when.weekly', { days: list(at.days.map((day) => weekday(day, locale)), locale), times: times(at.times) }) + zone(at.zone);
                    case 'monthly':
                        return (at.day === 0 ? t('when.monthly_last', { times: times(at.times) }) : t('when.monthly', { day: at.day, times: times(at.times) })) + zone(at.zone);
                    case 'minutes':
                        return t('when.every', { span: minutes(at.every) });
                    case 'hours':
                        if (at.every === 1) return at.minute ? t('when.hourly_past', { minute: at.minute }) : t('when.hourly');
                        return (at.minute ? t('when.every_past', { span: minutes(at.every * 60), minute: at.minute }) : t('when.every', { span: minutes(at.every * 60) })) + zone(at.zone);
                    case 'cron':
                        return t('when.cron', { cron: apart(at.cron) }) + zone(at.zone);
                }
                break;
            }
            case 'cpu':
            case 'memory':
            case 'disk':
                return t(`when.${one.type}`, { percent: percent(one.over, locale), span: minutes(one.minutes) });
            case 'console':
                return t('when.console', { text: apart(one.text) });
            case 'empty':
                return t('when.empty', { span: minutes(one.minutes) });
            case 'backup':
                return t(`when.backup_${one.result}`);
            case 'players':
                return t('when.players', { count: one.at_least });
            case 'offline':
                return t('when.offline', { span: minutes(one.minutes) });
        }
        return t(`when.${one.type}`);
    };

    const cond = (one: Cond): string => {
        switch (one.type) {
            case 'state':
                return t(`only.is_${one.is}`);
            case 'hours':
                return t('only.between', { from: clock(one.from, locale), to: clock(one.to, locale) }) + zone(one.zone);
            case 'days':
                return t('only.on_days', { days: list(one.days.map((day) => weekday(day, locale)), locale) });
            case 'players':
                return one.is === 'none' ? t('cond.players_none') : t('cond.players_atleast', { count: one.count ?? 1 });
            case 'uptime':
                return t(`cond.uptime_${one.is}`, { span: minutes(one.minutes) });
            case 'backup':
                return t('cond.backup_within', { span: length(one.hours * 3600) });
            default:
                return t(`cond.${one.type}_${one.is}`, { percent: percent(one.percent, locale) });
        }
    };
    /** Several conditions as one phrase. */
    const conds = (all: Cond[], match: 'all' | 'any') => all.map(cond).join(t(match === 'any' ? 'or' : 'and'));
    const only = (one: Only): string[] => one.check ? [conds(one.check, one.match ?? 'all')] : [
        ...(one.state ? [t(`only.is_${one.state}`)] : []),
        ...(one.hours ? [t('only.between', { from: clock(one.hours.from, locale), to: clock(one.hours.to, locale) }) + zone(one.zone)] : []),
        ...(one.days ? [t('only.on_days', { days: list(one.days.map((day) => weekday(day, locale)), locale) })] : []),
    ];
    const limit = ({ limit }: Only) => limit && (limit.times === 1 ? t('only.once_in', { span: minutes(limit.minutes) }) : t('only.times_in', { times: limit.times, span: minutes(limit.minutes) }));

    /** The warning begins when the rule does, so the restart itself comes later. When that moment is known it is named. */
    const later = (start: When | undefined, ahead: number) => {
        if (start?.type !== 'time' || !('times' in start.at) || start.at.times.length !== 1) return '';
        const [hour = 0, minute = 0] = start.at.times[0]!.split(':').map(Number);
        const all = hour * 60 + minute + ahead;
        return t('does.at', { time: clock(`${Math.floor(all / 60) % 24}:${all % 60}`, locale) });
    };

    /** `start`: what begins the rule, for its first step. `by`: who made it, when that is somebody else than the reader. */
    const step = (one: Step, start?: When, by?: string): string => {
        switch (one.type) {
            case 'command':
            case 'message':
                return t(`does.${one.type}`, { text: apart(one.text) });
            case 'stop':
            case 'restart':
                return one.ahead ? t(`does.${one.type}_ahead`, { span: minutes(one.ahead) }) + later(start, one.ahead) : t(`does.${one.type}`);
            case 'backup':
                return t(one.room ? 'does.backup_room' : 'does.backup');
            case 'mail':
                return one.to === 'owner' ? t('does.mail_owner') : by ? t('does.mail_to', { name: apart(by) }) : t('does.mail');
            case 'files':
                return t('does.files', { pattern: apart(one.pattern), folder: apart(`/${one.folder}`), span: length(one.days * 86_400) });
            case 'web':
                return hostOf(one.url) ? t('does.web', { host: apart(hostOf(one.url)) }) : t('does.somewhere');
            case 'wait':
                return t('does.wait', { span: length(one.seconds) });
            case 'rule':
                return t('does.rule', { name: apart(names.get(one.rule) ?? '?') });
            case 'await':
                return t('does.await', { what: conds(one.if, one.match), span: minutes(one.minutes) });
            case 'branch': {
                const side = (all: Step[]) => all.map((each) => step(each, undefined, by)).join(t('then'));
                return t('does.branch', { what: conds(one.if, one.match), then: side(one.then) }) + (one.else.length ? t('does.otherwise', { then: side(one.else) }) : '');
            }
            default:
                return t(`does.${one.type}`);
        }
    };
    return { when, only, limit, step, cond, conds };
}

/** For a person who may only look, the panel sends the name of the host instead of the address. */
export const hostOf = (url: string) => {
    try {
        return new URL(url).host;
    } catch {
        return url;
    }
};

export function usePhrases(rules: Pick<Rule, 'id' | 'name'>[] = []) {
    const { t, locale } = useWords();
    return phrases(t, locale, new Map(rules.map((rule) => [rule.id, rule.name])));
}
