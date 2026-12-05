import { useSyncExternalStore } from 'react';
import { uuid } from '@/lib/utils';

export type DemoDeparture = {
    id: string;
    origin: string;
    destination: string;
    stops: string[];
    date: string;
    time: string;
    duration: string;
    bus: string;
    driver: string;
    conductor: string;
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

export const demoLine = ['Cotonou', 'Bohicon', 'Dassa-Zoumè', 'Parakou'];
export const demoPlaces = [
    ...demoLine,
    'Savè',
    'Abomey',
    'Djougou',
    'Natitingou',
];
export const demoTime = '07:30';
const cutoffMinutes = 15;
const storageEvent = 'kora:one-off-demo';

export function freshDeparture(date: string): DemoDeparture {
    return {
        id: uuid(),
        origin: '',
        destination: '',
        stops: [],
        date,
        time: '',
        duration: '',
        bus: '',
        driver: '',
        conductor: '',
        prices: {},
        state: 'draft',
        heldForFare: false,
    };
}

export function demoExamples(date: string): DemoDeparture[] {
    const departure = (time: string, bus: string): DemoDeparture => ({
        id: bus,
        origin: demoLine[0],
        destination: demoLine[3],
        stops: demoLine.slice(1, -1),
        date,
        time,
        duration: '360',
        bus,
        driver: 'Chauffeur démo',
        conductor: 'Convoyeur démo',
        prices: {},
        state: 'published',
        heldForFare: false,
    });

    return [departure('08:00', 'K-08'), departure('09:00', 'K-21')];
}

export function normalizedPlace(name: string) {
    return name.trim().toLocaleLowerCase('fr');
}

export function routeFor(origin: string, destination: string) {
    const from = demoLine.findIndex(
        (name) => normalizedPlace(name) === normalizedPlace(origin),
    );
    const to = demoLine.findIndex(
        (name) => normalizedPlace(name) === normalizedPlace(destination),
    );

    if (from < 0 || to < 0 || from === to) {
        return [];
    }

    const points = demoLine.slice(Math.min(from, to), Math.max(from, to) + 1);

    return from < to ? points : points.reverse();
}

export function minutes(time: string) {
    const [hours, minutes] = time.split(':').map(Number);

    return hours * 60 + minutes;
}

function minuteOn(date: string, time: string) {
    // Compare wall-clock values in the same simulated operating timezone.
    return Date.parse(date + 'T00:00:00Z') / 60000 + minutes(time);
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
    const start = minuteOn(departure.date, departure.time);
    const end = start + Number(departure.duration);

    return entries.find(
        (other) =>
            other.id !== departure.id &&
            other.state === 'published' &&
            other.bus === bus &&
            minuteOn(other.date, other.time) < end &&
            minuteOn(other.date, other.time) + Number(other.duration) > start,
    );
}

export function fareSegments(departure: DemoDeparture) {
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
            const route = routeFor(origin, destination);
            const entered = departure.prices[key];

            return {
                key,
                origin,
                destination,
                entered,
                price:
                    entered && /^[1-9][0-9]{0,8}$/.test(entered)
                        ? Number(entered)
                        : route.length
                          ? (route.length - 1) * 2000
                          : null,
            };
        }),
    );
}

export function saleClosesLabel(departure: DemoDeparture) {
    const cutoff = minutes(departure.time) - cutoffMinutes;

    return clockLabel(cutoff) + (cutoff < 0 ? ' (la veille)' : '');
}

export function saleState(departure: DemoDeparture, demoDate: string) {
    const now = minuteOn(demoDate, demoTime);
    const start = minuteOn(departure.date, departure.time);

    if (start <= now) {
        return 'departed';
    }

    if (start - cutoffMinutes <= now) {
        return 'closed';
    }

    if (
        departure.heldForFare ||
        !fareSegments(departure).some((segment) => segment.price !== null)
    ) {
        return 'missing';
    }

    return 'open';
}

export function useDemoDepartures(account: string) {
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

            return Array.isArray(data) ? data : [];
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
