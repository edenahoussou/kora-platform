import { useSyncExternalStore } from 'react';
import { crewFields } from '@/components/programming/shared';
import { uuid } from '@/lib/utils';
import { timezoneOffsetMinutes } from './timezone-utils';
import type { References } from './types';

export type DemoCrew = Record<
    (typeof crewFields)[number]['key'],
    string | null
>;

const emptyCrew: DemoCrew = {
    driver_uuid: null,
    secondary_driver_uuid: null,
    conductor_uuid: null,
    mechanic_uuid: null,
};

export function crewAssignments(crew: DemoCrew, people: References['people']) {
    return crewFields.map(({ key, label, role }) => {
        const uuid = crew[key];
        const person = uuid
            ? people.find(
                  (entry) => entry.uuid === uuid && entry.roles.includes(role),
              )
            : undefined;

        return { key, label, person, invalid: Boolean(uuid && !person) };
    });
}

export type DemoDeparture = {
    id: string;
    origin: string;
    destination: string;
    stops: string[];
    date: string;
    time: string;
    timezone: string;
    duration: string;
    bus: string;
    crew: DemoCrew;
    prices: Record<string, string>;
    state: 'draft' | 'published';
    heldForFare: boolean;
};

export const demoBuses = [
    { code: 'K-08', seats: 52 },
    { code: 'K-17', seats: 46 },
    { code: 'K-21', seats: 38 },
    { code: 'K-32', seats: 0 },
];

export type StopOption = { label: string; country: string; lines: string[] };
type ReferenceRoute = {
    uuid: string;
    code: string;
    points: string[];
    duration: number | null;
    bidirectional: boolean;
};

export function stopCatalog(lines: References['lines']) {
    const locations = new Map<string, StopOption>();
    const countriesByName = new Map<string, Set<string>>();

    for (const line of lines) {
        for (const stop of line.stops) {
            const name = normalizedPlace(stop.label);
            const countries = countriesByName.get(name) ?? new Set<string>();
            countries.add(stop.country);
            countriesByName.set(name, countries);
            const key = JSON.stringify([name, stop.country]);
            const existing = locations.get(key);

            if (existing) {
                if (!existing.lines.includes(line.code)) {
                    existing.lines.push(line.code);
                }
            } else {
                locations.set(key, {
                    label: stop.label,
                    country: stop.country,
                    lines: [line.code],
                });
            }
        }
    }

    for (const option of locations.values()) {
        const countries = countriesByName.get(normalizedPlace(option.label));

        if (countries && countries.size > 1) {
            option.label = `${option.label} (${option.country})`;
        }
    }

    const options = [...locations.values()].sort((a, b) =>
        a.label.localeCompare(b.label, 'fr'),
    );

    const routes: ReferenceRoute[] = lines.map((line) => ({
        uuid: line.uuid,
        code: line.code,
        duration: line.duration,
        bidirectional: line.bidirectional,
        points: line.stops.map(
            (stop) =>
                locations.get(
                    JSON.stringify([normalizedPlace(stop.label), stop.country]),
                )?.label ?? stop.label,
        ),
    }));

    return { options, routes };
}

export type StopCatalog = ReturnType<typeof stopCatalog>;

export const demoTime = '07:30';
const cutoffMinutes = 15;
const storageEvent = 'kora:one-off-demo';

export function freshDeparture(date: string, timezone: string): DemoDeparture {
    return {
        id: uuid(),
        origin: '',
        destination: '',
        stops: [],
        date,
        time: '',
        timezone,
        duration: '',
        bus: '',
        crew: { ...emptyCrew },
        prices: {},
        state: 'draft',
        heldForFare: false,
    };
}

export function demoExamples(
    date: string,
    timezone: string,
    route: ReferenceRoute | undefined,
): DemoDeparture[] {
    if (!route || route.points.length < 2) {
        return [];
    }

    const departure = (time: string, bus: string): DemoDeparture => ({
        id: bus,
        origin: route.points[0],
        destination: route.points[route.points.length - 1],
        stops: route.points.slice(1, -1),
        date,
        time,
        timezone,
        duration: String(route.duration ?? 360),
        bus,
        crew: { ...emptyCrew },
        prices: {},
        state: 'published',
        heldForFare: false,
    });

    return [departure('08:00', 'K-08'), departure('09:00', 'K-21')];
}

export function normalizedPlace(name: string) {
    return name.trim().toLocaleLowerCase('fr');
}

export function routeFor(
    origin: string,
    destination: string,
    routes: StopCatalog['routes'],
) {
    const candidates = routes.flatMap((route) => {
        const from = route.points.indexOf(origin);
        const to = route.points.indexOf(destination);

        if (
            from < 0 ||
            to < 0 ||
            from === to ||
            (from > to && !route.bidirectional)
        ) {
            return [];
        }

        const points = route.points.slice(
            Math.min(from, to),
            Math.max(from, to) + 1,
        );
        const duration = route.duration
            ? Math.max(
                  1,
                  Math.round(
                      (route.duration * (points.length - 1)) /
                          (route.points.length - 1),
                  ),
              )
            : null;

        return [
            {
                code: route.code,
                points: from < to ? points : points.reverse(),
                duration,
            },
        ];
    });

    return candidates.sort((a, b) => a.points.length - b.points.length)[0];
}

export function minutes(time: string) {
    const [hours, minutes] = time.split(':').map(Number);

    return hours * 60 + minutes;
}

export function scheduledMinute({
    date,
    time,
    timezone,
}: Pick<DemoDeparture, 'date' | 'time' | 'timezone'>) {
    const local = Date.parse(`${date}T${time}:00Z`);

    if (!timezone || !Number.isFinite(local)) {
        return Number.NaN;
    }

    const estimate = local - timezoneOffsetMinutes(timezone, local) * 60000;

    return local / 60000 - timezoneOffsetMinutes(timezone, estimate);
}

export function clockLabel(total: number) {
    const dayMinutes = ((total % 1440) + 1440) % 1440;

    return `${Math.floor(dayMinutes / 60)} h ${String(dayMinutes % 60).padStart(2, '0')}`;
}

export function hasDuration(departure: DemoDeparture) {
    const duration = Number(departure.duration);

    return Number.isInteger(duration) && duration >= 1 && duration <= 4320;
}

export function arrivalLabel(departure: DemoDeparture) {
    if (!departure.time || !hasDuration(departure)) {
        return 'À estimer';
    }

    const total = minutes(departure.time) + Number(departure.duration);
    const days = Math.floor(total / 1440);

    return clockLabel(total) + (days ? ` (J+${days})` : '');
}

export function busConflict(
    departure: DemoDeparture,
    bus: string,
    entries: DemoDeparture[],
) {
    const start = scheduledMinute(departure);
    const end = start + Number(departure.duration);

    return entries.find((other) => {
        if (
            other.id === departure.id ||
            other.state !== 'published' ||
            other.bus !== bus
        ) {
            return false;
        }

        const otherStart = scheduledMinute(other);

        return otherStart < end && otherStart + Number(other.duration) > start;
    });
}

export function fareSegments(
    departure: DemoDeparture,
    routes: StopCatalog['routes'],
) {
    const points = [
        departure.origin,
        ...departure.stops,
        departure.destination,
    ].map((point) => point.trim());

    return points.flatMap((origin, index) =>
        points.slice(index + 1).map((destination) => {
            const key = JSON.stringify([
                normalizedPlace(origin),
                normalizedPlace(destination),
            ]);
            const route = routeFor(origin, destination, routes);
            const entered = departure.prices[key];
            const suggestedPrice = route
                ? (route.points.length - 1) * 2000
                : null;

            return {
                key,
                origin,
                destination,
                entered,
                suggestedPrice,
                price:
                    entered === undefined
                        ? suggestedPrice
                        : /^[1-9][0-9]{0,8}$/.test(entered)
                          ? Number(entered)
                          : null,
            };
        }),
    );
}

export function saleClosesLabel(departure: DemoDeparture) {
    const cutoff = minutes(departure.time) - cutoffMinutes;

    return clockLabel(cutoff) + (cutoff < 0 ? ' (la veille)' : '');
}

export function saleState(
    departure: DemoDeparture,
    now: number,
    routes: StopCatalog['routes'],
) {
    const start = scheduledMinute(departure);

    if (start <= now) {
        return 'departed';
    }

    if (start - cutoffMinutes <= now) {
        return 'closed';
    }

    if (
        departure.heldForFare ||
        !fareSegments(departure, routes).some(
            (segment) => segment.price !== null,
        )
    ) {
        return 'missing';
    }

    return 'open';
}

export function useDemoDepartures(account: string, timezone: string) {
    const key = `kora:one-off-demo:v1:${account}`;
    function read() {
        try {
            return window.localStorage.getItem(key);
        } catch {
            return null;
        }
    }

    function subscribe(callback: () => void) {
        const onStorage = (event: StorageEvent) => {
            if (event.key === key || event.key === null) {
                callback();
            }
        };
        window.addEventListener('storage', onStorage);
        window.addEventListener(storageEvent, callback);

        return () => {
            window.removeEventListener('storage', onStorage);
            window.removeEventListener(storageEvent, callback);
        };
    }

    function parse(raw: string | null): DemoDeparture[] {
        try {
            const data: unknown = raw ? JSON.parse(raw) : [];

            return Array.isArray(data)
                ? data.map((entry: DemoDeparture) => ({
                      ...entry,
                      timezone: entry.timezone ?? timezone,
                      crew: { ...emptyCrew, ...entry.crew },
                  }))
                : [];
        } catch {
            return [];
        }
    }

    const entries = parse(useSyncExternalStore(subscribe, read, () => null));

    function save(entry: DemoDeparture) {
        const next = parse(read()).filter(({ id }) => id !== entry.id);
        window.localStorage.setItem(key, JSON.stringify([...next, entry]));
        window.dispatchEvent(new Event(storageEvent));
    }

    function reset() {
        window.localStorage.removeItem(key);
        window.dispatchEvent(new Event(storageEvent));
    }

    return { entries, save, reset };
}
