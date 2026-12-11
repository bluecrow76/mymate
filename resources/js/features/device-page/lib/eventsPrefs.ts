import { EVENT_RANGES, type EventRange } from '../api/devicePage';

// The device page Events tab's choices, kept per browser like the Outages page's: the range the
// availability strip and the list share, and whether the strip is folded away.

const KEY = 'mymate.deviceEvents';

export interface EventsPrefs {
    range: EventRange;
    collapsed: boolean;
}

const DEFAULTS: EventsPrefs = { range: '7d', collapsed: false };

export function readEventsPrefs(): EventsPrefs {
    try {
        const raw = JSON.parse(window.localStorage.getItem(KEY) ?? '{}') as Partial<Record<string, unknown>>;
        return {
            range: EVENT_RANGES.includes(raw.range as EventRange) ? (raw.range as EventRange) : DEFAULTS.range,
            collapsed: raw.collapsed === true,
        };
    } catch {
        return DEFAULTS;
    }
}

export function writeEventsPrefs(p: EventsPrefs): void {
    try {
        window.localStorage.setItem(KEY, JSON.stringify(p));
    } catch {
        // private mode or full storage: the choice just doesn't stick
    }
}
