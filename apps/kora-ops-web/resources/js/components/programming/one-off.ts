import { useEffect, useState } from 'react';
import { crewFields } from '@/components/programming/shared';
import { uuid } from '@/lib/utils';
import { timezoneOffsetMinutes } from './timezone-utils';
import type { References } from './types';

export type OneOffCrew = Record<
    (typeof crewFields)[number]['key'],
    string | null
>;

const emptyCrew: OneOffCrew = {
    driver_uuid: null,
    secondary_driver_uuid: null,
    conductor_uuid: null,
    mechanic_uuid: null,
};

export function crewAssignments(
    crew: OneOffCrew,
    people: References['people'],
) {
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

export type OneOffDeparture = {
    id: string;
    revision: number;
    departureUuid: string | null;
    cancelled: boolean;
    operationalStatus: string | null;
    saleClosesAt: string | null;
    origin: string;
    destination: string;
    stops: string[];
    date: string;
    time: string;
    timezone: string;
    duration: string;
    bus: string;
    crew: OneOffCrew;
    prices: Record<string, string>;
    state: 'draft' | 'published';
};

export type PhysicalPoint = {
    uuid: string;
    label: string;
    country: string;
    city: string;
};
export type StopOption = PhysicalPoint & { lines: string[] };
export type BusOption = {
    uuid: string;
    code: string;
    seats: number;
    conflict: string | null;
};
export type OneOffPreview = {
    buses: BusOption[];
    suggestions: Record<string, number>;
    cutoffMinutes: number;
    duplicateBus: string | null;
};
export type SavedOneOff = {
    id: string;
    revision: number;
    departureUuid: string | null;
    cancelled: boolean;
    operationalStatus: string | null;
    saleClosesAt: string | null;
    stop_uuids: string[];
    date: string;
    time: string;
    timezone: string;
    duration: number | null;
    bus_uuid: string | null;
    crew: OneOffCrew;
    prices: Record<string, number | null>;
    state: OneOffDeparture['state'];
};
type ReferenceRoute = {
    uuid: string;
    code: string;
    points: string[];
    duration: number | null;
    bidirectional: boolean;
};

export function stopCatalog(
    lines: References['lines'],
    physicalPoints: PhysicalPoint[],
) {
    const counts = new Map<string, number>();
    physicalPoints.forEach((point) => {
        const name = normalizedPlace(point.label);
        counts.set(name, (counts.get(name) ?? 0) + 1);
    });
    const options: StopOption[] = physicalPoints.map((point) => ({
        ...point,
        label:
            (counts.get(normalizedPlace(point.label)) ?? 0) > 1
                ? `${point.label} · ${point.city} (${point.country}) · ${point.uuid.slice(0, 8)}`
                : point.label,
        lines: [],
    }));
    const byId = new Map(options.map((option) => [option.uuid, option]));
    const byLabel = new Map(options.map((option) => [option.label, option]));
    const routes: ReferenceRoute[] = lines.map((line) => ({
        uuid: line.uuid,
        code: line.code,
        duration: line.duration,
        bidirectional: line.bidirectional,
        points: line.stops.flatMap((stop) => {
            const point = stop.physicalUuid
                ? byId.get(stop.physicalUuid)
                : undefined;

            if (!point) {
                return [];
            }

            point.lines.push(line.code);

            return [point.label];
        }),
    }));

    return { options, routes, byId, byLabel };
}

export function fromSaved(
    entry: SavedOneOff,
    catalog: StopCatalog,
): OneOffDeparture {
    const points = entry.stop_uuids.map(
        (uuid) => catalog.byId.get(uuid)?.label ?? 'Point indisponible',
    );

    return {
        id: entry.id,
        revision: entry.revision,
        departureUuid: entry.departureUuid,
        cancelled: entry.cancelled,
        operationalStatus: entry.operationalStatus,
        saleClosesAt: entry.saleClosesAt,
        origin: points[0] ?? '',
        destination: points.at(-1) ?? '',
        stops: points.slice(1, -1),
        date: entry.date,
        time: entry.time,
        timezone: entry.timezone,
        duration: String(entry.duration ?? ''),
        bus: entry.bus_uuid ?? '',
        crew: entry.crew,
        state: entry.state,
        prices: Object.fromEntries(
            Object.entries(entry.prices).map(([key, amount]) => [
                key,
                amount === null ? '' : String(amount),
            ]),
        ),
    };
}

export function tripInput(departure: OneOffDeparture, catalog: StopCatalog) {
    return {
        stop_uuids: [
            departure.origin,
            ...departure.stops,
            departure.destination,
        ].map((label) => catalog.byLabel.get(label)?.uuid ?? ''),
        date: departure.date,
        time: departure.time,
        timezone: departure.timezone,
        duration: departure.duration ? Number(departure.duration) : null,
    };
}

export type StopCatalog = ReturnType<typeof stopCatalog>;

export function freshDeparture(
    date: string,
    timezone: string,
): OneOffDeparture {
    return {
        id: uuid(),
        revision: 0,
        departureUuid: null,
        cancelled: false,
        operationalStatus: null,
        saleClosesAt: null,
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
    };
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

export function useCurrentMinute() {
    const [minute, setMinute] = useState(() => Math.floor(Date.now() / 60000));

    useEffect(() => {
        const tick = window.setInterval(
            () => setMinute(Math.floor(Date.now() / 60000)),
            1000,
        );

        return () => window.clearInterval(tick);
    }, []);

    return minute;
}

export function scheduledMinute({
    date,
    time,
    timezone,
}: Pick<OneOffDeparture, 'date' | 'time' | 'timezone'>) {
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

export function hasDuration(departure: OneOffDeparture) {
    const duration = Number(departure.duration);

    return Number.isInteger(duration) && duration >= 1 && duration <= 4320;
}

export function arrivalLabel(departure: OneOffDeparture) {
    if (!departure.time || !hasDuration(departure)) {
        return 'À estimer';
    }

    const total = minutes(departure.time) + Number(departure.duration);
    const days = Math.floor(total / 1440);

    return clockLabel(total) + (days ? ` (J+${days})` : '');
}

export function fareSegments(
    departure: OneOffDeparture,
    catalog: StopCatalog,
    suggestions: Record<string, number> = {},
) {
    const points = [
        departure.origin,
        ...departure.stops,
        departure.destination,
    ];

    return points.flatMap((origin, index) =>
        points.slice(index + 1).map((destination) => {
            const originId = catalog.byLabel.get(origin)?.uuid ?? '';
            const destinationId = catalog.byLabel.get(destination)?.uuid ?? '';
            const key = `${originId}:${destinationId}`;
            const entered = departure.prices[key];
            const suggestedPrice = suggestions[key] ?? null;

            return {
                key,
                origin,
                destination,
                originId,
                destinationId,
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

export function saleClosesLabel(
    departure: OneOffDeparture,
    cutoffMinutes: number,
) {
    const cutoff = minutes(departure.time) - cutoffMinutes;

    return clockLabel(cutoff) + (cutoff < 0 ? ' (veille ou avant)' : '');
}

export function saleState(
    departure: OneOffDeparture,
    now: number,
    cutoffMinutes: number,
    pricedCount = Object.keys(departure.prices).length,
) {
    const start = scheduledMinute(departure);
    const closes = departure.saleClosesAt
        ? Date.parse(departure.saleClosesAt) / 60000
        : start - cutoffMinutes;

    if (start <= now) {
        return 'departed';
    }

    if (
        closes <= now ||
        (departure.operationalStatus &&
            departure.operationalStatus !== 'scheduled')
    ) {
        return 'closed';
    }

    return pricedCount > 0 ? 'open' : 'missing';
}

export function busLabel(uuid: string, buses: References['buses']) {
    return buses.find((bus) => bus.uuid === uuid)?.label ?? '';
}
