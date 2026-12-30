import { Link } from '@inertiajs/react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { clockLabel, counterDay } from '@/components/parcel-guichet/api';
import { Mi } from '@/components/parcel-guichet/material-icon';
import type {
    ApiItinerary,
    CounterPreregistration,
    HubItem,
    PreregisteredItem,
} from '@/components/parcel-guichet/types';
import { guichet } from '@/routes/sale/parcels';

export type RouteSelection = {
    destination: HubItem;
    departure: ApiItinerary | null;
    freeDeposit: boolean;
    mode: 'direct' | 'prereg';
    preregItem: CounterPreregistration | null;
};

type ScreenRouteProps = {
    depositHub: HubItem;
    destinations: HubItem[];
    selection: RouteSelection;
    itineraries: ApiItinerary[];
    loadingItineraries: boolean;
    routeReady: boolean;
    routeFailed: boolean;
    onRetryRoute: () => void;
    preregFailed: boolean;
    onRetryPreregs: () => void;
    preregistrations: PreregisteredItem[];
    loadingPreregs: boolean;
    preregSearch: string;
    preregCount: number;
    queueFocusRequest: number;
    onQueueFocusHandled: () => void;
    onPreregSearchChange: (query: string) => void;
    onChange: (next: RouteSelection) => void;
    onContinue: () => void;
};

const WINDOWS = ["Aujourd'hui", 'Demain', 'Tous'] as const;
const VISIBLE_LIMIT = 6;
const DAY_MS = 24 * 60 * 60 * 1000;

type DepartureWindow = (typeof WINDOWS)[number];

function itinerariesIn(
    itineraries: ApiItinerary[],
    departureWindow: DepartureWindow,
): ApiItinerary[] {
    if (departureWindow === 'Tous') {
        return itineraries;
    }

    const day = counterDay(
        new Date(Date.now() + (departureWindow === 'Demain' ? DAY_MS : 0)),
    );

    return itineraries.filter(
        (itin) => counterDay(new Date(itin.departure_at)) === day,
    );
}

function dayLabel(iso: string): string {
    const day = counterDay(new Date(iso));

    if (day === counterDay(new Date())) {
        return "Aujourd'hui";
    }

    if (day === counterDay(new Date(Date.now() + DAY_MS))) {
        return 'Demain';
    }

    return `${day.slice(8, 10)}/${day.slice(5, 7)}`;
}

/** Soute la plus chargée du trajet ; null tant qu'une capacité n'est pas réglée. */
function holdOf(
    itinerary: ApiItinerary,
): { availableKg: number; totalKg: number } | null {
    let tightest: { availableKg: number; totalKg: number } | null = null;

    for (const leg of itinerary.legs) {
        if (leg.available_grams === null || leg.capacity_grams === null) {
            return null;
        }

        const availableKg = Math.floor(leg.available_grams / 1000);

        if (tightest === null || availableKg < tightest.availableKg) {
            tightest = {
                availableKg,
                totalKg: Math.floor(leg.capacity_grams / 1000),
            };
        }
    }

    return tightest;
}

export function ScreenRoute({
    depositHub,
    destinations,
    selection,
    itineraries,
    loadingItineraries,
    routeReady,
    routeFailed,
    onRetryRoute,
    preregFailed,
    onRetryPreregs,
    preregistrations,
    loadingPreregs,
    preregSearch,
    preregCount,
    queueFocusRequest,
    onQueueFocusHandled,
    onPreregSearchChange,
    onChange,
    onContinue,
}: ScreenRouteProps) {
    const [windowPill, setWindowPill] = useState<DepartureWindow>('Tous');
    const [destOpen, setDestOpen] = useState(false);
    const [destFilter, setDestFilter] = useState('');
    const [expandedFor, setExpandedFor] = useState<string | null>(null);
    const queuePanel = useRef<HTMLElement>(null);
    const queueSearch = useRef<HTMLInputElement>(null);

    useEffect(() => {
        if (!queueFocusRequest) {
            return;
        }

        const frame = requestAnimationFrame(() => {
            const reducedMotion = window.matchMedia(
                '(prefers-reduced-motion: reduce)',
            ).matches;
            queuePanel.current?.scrollIntoView({
                behavior: reducedMotion ? 'instant' : 'smooth',
                block: 'nearest',
            });
            queueSearch.current?.focus({ preventScroll: true });

            if (!reducedMotion) {
                queuePanel.current?.animate(
                    [
                        { boxShadow: 'inset 0 0 0 2px var(--color-gold)' },
                        { boxShadow: 'inset 0 0 0 2px transparent' },
                    ],
                    { duration: 900, easing: 'ease-out' },
                );
            }

            onQueueFocusHandled();
        });

        return () => cancelAnimationFrame(frame);
    }, [onQueueFocusHandled, queueFocusRequest]);

    const windowedItineraries = useMemo(() => {
        return itinerariesIn(itineraries, windowPill);
    }, [itineraries, windowPill]);

    const changeWindow = (next: DepartureWindow) => {
        setWindowPill(next);

        const kept = itinerariesIn(itineraries, next);

        if (
            selection.departure &&
            !kept.some((itin) => itin.uuid === selection.departure?.uuid)
        ) {
            onChange({ ...selection, departure: null });
        }
    };

    const showAll = expandedFor === selection.destination.uuid;
    const visibleItineraries = showAll
        ? windowedItineraries
        : windowedItineraries.slice(0, VISIBLE_LIMIT);

    const filteredDestinations = useMemo(() => {
        const query = destFilter.trim().toLowerCase();

        if (!query) {
            return destinations;
        }

        return destinations.filter(
            (d) =>
                d.name.toLowerCase().includes(query) ||
                d.city.toLowerCase().includes(query) ||
                d.code.toLowerCase().includes(query),
        );
    }, [destFilter, destinations]);

    const pickDestination = (dest: HubItem) => {
        onChange({
            ...selection,
            destination: dest,
            departure: null,
            freeDeposit: false,
        });
        setDestFilter('');
        setDestOpen(false);
    };

    return (
        <>
            <div className="flex w-full flex-1 flex-col gap-5 py-6">
                <div className="grid grid-cols-1 items-start gap-5 lg:grid-cols-12">
                    <div className="flex flex-col gap-5 lg:col-span-8">
                        <section className="flex flex-col gap-5 rounded-xl border border-border bg-card p-6">
                            <div className="flex items-center justify-between border-b border-border pb-3">
                                <div className="flex items-center gap-2.5">
                                    <Mi
                                        name="route"
                                        className="text-foreground"
                                    />
                                    <h2 className="text-[18px] leading-[24px] font-semibold text-foreground">
                                        Point de Départ &amp; Destination
                                    </h2>
                                </div>
                                <span className="text-[12px] text-muted-foreground">
                                    Réseau KORA Interurbain ·{' '}
                                    {destinations.length + 1} hubs
                                </span>
                            </div>
                            <div className="grid grid-cols-1 gap-4 md:grid-cols-2 md:items-end">
                                <div className="flex flex-col gap-1.5">
                                    <span className="flex min-h-6 items-center justify-between gap-2 text-[13px] leading-[18px] font-semibold text-foreground">
                                        <span>
                                            Agence de départ (verrouillée)
                                        </span>
                                        <span className="inline-flex shrink-0 items-center gap-1 rounded-full bg-emerald-500/10 px-2 py-0.5 text-[11px] font-bold text-emerald-600 dark:text-emerald-400">
                                            <span className="h-1.5 w-1.5 rounded-full bg-emerald-600" />
                                            Site actif
                                        </span>
                                    </span>
                                    <div className="flex h-11 items-center gap-2.5 rounded-lg border border-border bg-muted px-3.5 text-foreground">
                                        <Mi
                                            name="lock"
                                            className="text-lg text-muted-foreground"
                                        />
                                        <span className="truncate text-[14px] font-semibold">
                                            {depositHub.city} —{' '}
                                            {depositHub.name} ({depositHub.code}
                                            )
                                        </span>
                                    </div>
                                </div>
                                <div className="relative flex flex-col gap-1.5">
                                    <label
                                        className="flex min-h-6 items-center text-[13px] leading-[18px] font-semibold text-foreground"
                                        htmlFor="dest-search"
                                    >
                                        Destination finale
                                    </label>
                                    <div className="relative">
                                        <Mi
                                            name="search"
                                            className="absolute top-1/2 left-3 -translate-y-1/2 text-lg text-muted-foreground"
                                        />
                                        <input
                                            className="block h-11 w-full rounded-lg border border-border bg-card pr-9 pl-10 text-[14px] font-semibold text-foreground placeholder:text-muted-foreground focus:border-digital focus:ring-2 focus:ring-digital focus:outline-none"
                                            id="dest-search"
                                            disabled={
                                                selection.preregItem !== null
                                            }
                                            onChange={(event) => {
                                                setDestFilter(
                                                    event.target.value,
                                                );
                                                setDestOpen(true);
                                            }}
                                            onFocus={() => setDestOpen(true)}
                                            placeholder="Rechercher parmi les agences et hubs..."
                                            type="text"
                                            value={
                                                destFilter !== ''
                                                    ? destFilter
                                                    : `${selection.destination.city} — ${selection.destination.name}`
                                            }
                                        />
                                        <Mi
                                            name="expand_more"
                                            className="absolute top-1/2 right-3 -translate-y-1/2 text-lg text-muted-foreground"
                                        />
                                    </div>
                                    {destOpen && (
                                        <div className="absolute top-full right-0 left-0 z-20 mt-1 max-h-60 overflow-y-auto rounded-lg border border-border bg-card shadow-lg">
                                            {filteredDestinations.map((d) => (
                                                <button
                                                    key={d.uuid}
                                                    className="w-full cursor-pointer px-3.5 py-2.5 text-left text-[14px] font-semibold text-foreground hover:bg-muted"
                                                    onClick={() =>
                                                        pickDestination(d)
                                                    }
                                                    type="button"
                                                >
                                                    {d.city} — {d.name} (
                                                    {d.code})
                                                </button>
                                            ))}
                                            {filteredDestinations.length ===
                                                0 && (
                                                <p className="px-3.5 py-2.5 text-[12px] text-muted-foreground">
                                                    Aucune destination
                                                    correspondante.
                                                </p>
                                            )}
                                        </div>
                                    )}
                                </div>
                            </div>
                            {selection.preregItem === null && (
                                <div className="flex flex-col gap-2">
                                    <span className="text-[11px] font-bold text-muted-foreground">
                                        Destinations disponibles :
                                    </span>
                                    <div className="flex flex-wrap gap-2">
                                        {destinations.slice(0, 6).map((d) => (
                                            <button
                                                key={d.uuid}
                                                className={`cursor-pointer rounded-full px-3 py-1.5 text-[13px] leading-[18px] font-semibold transition-all duration-150 hover:-translate-y-0.5 hover:shadow-sm ${
                                                    selection.destination
                                                        .uuid === d.uuid
                                                        ? 'bg-kora text-white'
                                                        : 'border border-border bg-muted text-foreground hover:bg-muted'
                                                }`}
                                                onClick={() =>
                                                    pickDestination(d)
                                                }
                                                type="button"
                                            >
                                                {d.city}
                                            </button>
                                        ))}
                                    </div>
                                </div>
                            )}
                            <div className="flex flex-wrap items-center justify-between gap-3 border-t border-border pt-2">
                                <span className="text-[13px] leading-[18px] font-semibold text-foreground">
                                    Fenêtre d&apos;expédition :
                                </span>
                                <div className="flex items-center gap-2">
                                    {WINDOWS.map((w) => (
                                        <button
                                            key={w}
                                            className={`cursor-pointer rounded-lg px-3.5 py-1.5 text-[13px] leading-[18px] font-semibold transition-all duration-150 ${
                                                windowPill === w
                                                    ? 'bg-gold text-kora'
                                                    : 'border border-border bg-muted text-muted-foreground hover:text-foreground'
                                            }`}
                                            onClick={() => changeWindow(w)}
                                            type="button"
                                        >
                                            {w}
                                        </button>
                                    ))}
                                </div>
                            </div>
                        </section>

                        <section className="flex flex-col gap-4 rounded-xl border border-border bg-card p-6">
                            <div className="flex items-center justify-between border-b border-border pb-3">
                                <div className="flex items-center gap-2.5">
                                    <Mi
                                        name="directions_bus"
                                        className="text-foreground"
                                    />
                                    <h2 className="text-[18px] leading-[24px] font-semibold text-foreground">
                                        Départs Disponibles &amp; Capacité Soute
                                    </h2>
                                </div>
                                <span className="text-[12px] text-muted-foreground">
                                    Sélectionnez le car d&apos;acheminement
                                </span>
                            </div>

                            {loadingItineraries ? (
                                <div
                                    aria-busy="true"
                                    aria-label="Recherche des départs en cours"
                                    className="flex flex-col gap-3"
                                >
                                    {[0, 1, 2].map((row) => (
                                        <div
                                            key={row}
                                            className="flex w-full flex-col justify-between gap-3 rounded-xl border border-border bg-card p-4 md:flex-row md:items-center"
                                        >
                                            <div className="flex items-start gap-3">
                                                <div className="mt-0.5 h-5 w-5 animate-pulse rounded-full bg-muted" />
                                                <div className="flex flex-col gap-2">
                                                    <div className="h-4 w-52 animate-pulse rounded bg-muted" />
                                                    <div className="h-3 w-64 animate-pulse rounded bg-muted" />
                                                </div>
                                            </div>
                                            <div className="h-6 w-20 animate-pulse self-end rounded-full bg-muted md:self-center" />
                                        </div>
                                    ))}
                                    <p className="text-center text-[12px] text-muted-foreground">
                                        Recherche des départs en cours...
                                    </p>
                                </div>
                            ) : routeFailed ? (
                                <p role="alert">
                                    Impossible de charger les départs.{' '}
                                    <button
                                        type="button"
                                        className="underline"
                                        onClick={onRetryRoute}
                                    >
                                        Réessayer
                                    </button>
                                </p>
                            ) : itineraries.length === 0 ? (
                                <div className="rounded-lg border border-dashed border-border p-6 text-center text-muted-foreground">
                                    <p className="text-[14px] font-medium">
                                        Aucun car programmé sur cet axe dans
                                        l’immédiat.
                                    </p>
                                    <p className="mt-1 text-[12px]">
                                        Vous pouvez enregistrer le colis en
                                        dépôt libre.
                                    </p>
                                </div>
                            ) : windowedItineraries.length === 0 ? (
                                <div className="rounded-lg border border-dashed border-border p-6 text-center text-muted-foreground">
                                    <p className="text-[14px] font-medium">
                                        Aucun départ sur cette fenêtre.
                                    </p>
                                    <p className="mt-1 text-[12px]">
                                        Élargissez la fenêtre d&apos;expédition
                                        à « Tous » ou choisissez le dépôt libre.
                                    </p>
                                </div>
                            ) : (
                                <div className="flex flex-col gap-3">
                                    {visibleItineraries.map((itin) => {
                                        const isSelected =
                                            !selection.freeDeposit &&
                                            selection.departure?.uuid ===
                                                itin.uuid;
                                        const firstLeg = itin.legs[0];
                                        const lastLeg =
                                            itin.legs[itin.legs.length - 1];
                                        const hold = holdOf(itin);
                                        const isLow =
                                            hold !== null &&
                                            hold.availableKg < 40;

                                        return (
                                            <button
                                                key={itin.uuid}
                                                disabled={!itin.assignable}
                                                className={`flex w-full cursor-pointer flex-col justify-between gap-3 rounded-xl p-4 text-left transition-all duration-150 enabled:hover:-translate-y-0.5 enabled:hover:shadow-sm enabled:active:scale-[0.995] disabled:cursor-not-allowed disabled:opacity-70 md:flex-row md:items-center ${
                                                    isSelected
                                                        ? 'border-2 border-gold bg-muted/60'
                                                        : 'border border-border bg-card hover:bg-muted'
                                                }`}
                                                onClick={() =>
                                                    onChange({
                                                        ...selection,
                                                        departure: itin,
                                                        freeDeposit: false,
                                                    })
                                                }
                                                type="button"
                                            >
                                                <div className="flex items-start gap-3">
                                                    <Mi
                                                        name={
                                                            isSelected
                                                                ? 'check_circle'
                                                                : 'radio_button_unchecked'
                                                        }
                                                        fill={isSelected}
                                                        className={`mt-0.5 ${isSelected ? 'text-gold' : 'text-muted-foreground'}`}
                                                    />
                                                    <div className="flex flex-col gap-1">
                                                        <div className="flex flex-wrap items-center gap-2">
                                                            <span className="text-[14px] font-semibold text-foreground tabular-nums">
                                                                {dayLabel(
                                                                    itin.departure_at,
                                                                )}{' '}
                                                                {clockLabel(
                                                                    itin.departure_at,
                                                                )}{' '}
                                                                (
                                                                {firstLeg?.line_code ??
                                                                    'CAR'}
                                                                )
                                                            </span>
                                                            <span className="text-muted-foreground">
                                                                ·
                                                            </span>
                                                            <span className="text-[14px] text-foreground">
                                                                {
                                                                    depositHub.city
                                                                }{' '}
                                                                →{' '}
                                                                {
                                                                    selection
                                                                        .destination
                                                                        .city
                                                                }
                                                            </span>
                                                            {itin.connections_count ===
                                                            0 ? (
                                                                <span className="rounded bg-digital/10 px-2 py-0.5 text-[11px] font-bold text-digital">
                                                                    Direct
                                                                </span>
                                                            ) : (
                                                                <span className="rounded bg-amber-500/10 px-2 py-0.5 text-[11px] font-bold text-amber-600 dark:text-amber-400">
                                                                    {
                                                                        itin.connections_count
                                                                    }{' '}
                                                                    correspondance(s)
                                                                </span>
                                                            )}
                                                        </div>
                                                        <div className="flex flex-wrap items-center gap-3 text-[12px] text-muted-foreground tabular-nums">
                                                            <span>
                                                                Soute restante :{' '}
                                                                <strong
                                                                    className={
                                                                        isLow ||
                                                                        hold ===
                                                                            null
                                                                            ? 'text-amber-600 dark:text-amber-400'
                                                                            : 'text-emerald-600 dark:text-emerald-400'
                                                                    }
                                                                >
                                                                    {hold ===
                                                                    null
                                                                        ? 'capacité à définir'
                                                                        : `${hold.availableKg} kg / ${hold.totalKg} kg`}
                                                                </strong>
                                                            </span>
                                                            {lastLeg?.arrival_at && (
                                                                <>
                                                                    <span>
                                                                        ·
                                                                    </span>
                                                                    <span>
                                                                        Arrivée
                                                                        estimée{' '}
                                                                        {clockLabel(
                                                                            lastLeg.arrival_at,
                                                                        )}
                                                                    </span>
                                                                </>
                                                            )}
                                                        </div>
                                                    </div>
                                                </div>
                                                <div className="flex items-center gap-2 self-end md:self-center">
                                                    <span
                                                        className={`rounded-full px-2.5 py-1 text-[11px] font-bold ${
                                                            isSelected
                                                                ? 'bg-emerald-500/10 text-emerald-600 dark:text-emerald-400'
                                                                : 'bg-muted text-muted-foreground'
                                                        }`}
                                                    >
                                                        {isSelected
                                                            ? 'Sélectionné'
                                                            : itin.assignable
                                                              ? 'Disponible'
                                                              : hold === null
                                                                ? 'Capacité à définir'
                                                                : 'Soute pleine'}
                                                    </span>
                                                </div>
                                            </button>
                                        );
                                    })}
                                    {!showAll &&
                                        windowedItineraries.length >
                                            VISIBLE_LIMIT && (
                                            <button
                                                className="mt-1 flex w-full cursor-pointer items-center justify-center gap-2 rounded-lg border border-dashed border-border py-2.5 text-[13px] leading-[18px] font-semibold text-muted-foreground transition-all duration-150 hover:border-digital hover:text-digital"
                                                onClick={() =>
                                                    setExpandedFor(
                                                        selection.destination
                                                            .uuid,
                                                    )
                                                }
                                                type="button"
                                            >
                                                <Mi
                                                    name="expand_more"
                                                    className="text-lg"
                                                />
                                                Afficher les{' '}
                                                {windowedItineraries.length -
                                                    VISIBLE_LIMIT}{' '}
                                                autres départs
                                            </button>
                                        )}
                                </div>
                            )}

                            <label className="flex cursor-pointer items-center gap-3 border-t border-border pt-3 select-none">
                                <input
                                    checked={selection.freeDeposit}
                                    className="h-4 w-4 rounded border-border text-foreground focus:ring-digital"
                                    onChange={(event) =>
                                        onChange({
                                            ...selection,
                                            freeDeposit: event.target.checked,
                                            departure: event.target.checked
                                                ? null
                                                : selection.departure,
                                        })
                                    }
                                    type="checkbox"
                                />
                                <span className="text-[14px] text-foreground">
                                    Mettre en dépôt libre (acheminer sur le
                                    prochain car disponible)
                                </span>
                            </label>
                        </section>
                    </div>

                    <aside className="flex flex-col gap-5 lg:sticky lg:top-20 lg:col-span-4">
                        <section
                            id="parcel-preregistrations"
                            ref={queuePanel}
                            className="flex scroll-mt-24 flex-col gap-4 rounded-xl border border-border bg-card p-5"
                        >
                            <div className="flex items-center justify-between">
                                <div className="flex items-center gap-2">
                                    <Mi
                                        name="qr_code_scanner"
                                        className="text-foreground"
                                    />
                                    <h2 className="text-[18px] leading-[24px] font-semibold text-foreground">
                                        Pré-enregistrements
                                    </h2>
                                </div>
                                {preregCount > 0 && (
                                    <span className="rounded-full bg-gold/20 px-2 py-0.5 text-[11px] font-bold text-kora dark:text-gold">
                                        {preregCount} en attente
                                    </span>
                                )}
                            </div>

                            <div className="relative">
                                <Mi
                                    name="search"
                                    className="absolute top-1/2 left-3 -translate-y-1/2 text-lg text-muted-foreground"
                                />
                                <input
                                    ref={queueSearch}
                                    aria-label="Rechercher un pré-enregistrement par référence"
                                    className="w-full rounded-lg border border-border bg-card py-2 pr-3 pl-9 text-[14px] text-foreground placeholder:text-muted-foreground focus:border-digital focus:ring-2 focus:ring-digital focus:outline-none"
                                    onChange={(e) =>
                                        onPreregSearchChange(e.target.value)
                                    }
                                    placeholder="Saisir la référence KC-XXXXXXXX-XXXXX"
                                    type="text"
                                    value={preregSearch}
                                />
                            </div>

                            <div className="flex flex-col divide-y divide-border">
                                {loadingPreregs ? (
                                    <p className="py-3 text-[12px] text-muted-foreground">
                                        Chargement des pré-enregistrements...
                                    </p>
                                ) : preregFailed ? (
                                    <p role="alert">
                                        Impossible de charger les
                                        pré-enregistrements.{' '}
                                        <button
                                            type="button"
                                            className="underline"
                                            onClick={onRetryPreregs}
                                        >
                                            Réessayer
                                        </button>
                                    </p>
                                ) : preregistrations.length === 0 ? (
                                    <p className="py-3 text-[12px] text-muted-foreground">
                                        Aucun pré-enregistrement en attente.
                                    </p>
                                ) : (
                                    preregistrations.map((pre) => (
                                        <div
                                            key={pre.uuid}
                                            className="flex items-center justify-between gap-2 py-3"
                                        >
                                            <div className="flex min-w-0 flex-col">
                                                <span className="truncate text-[14px] font-semibold text-foreground">
                                                    {pre.sender_name}
                                                </span>
                                                <span className="text-[12px] text-muted-foreground tabular-nums">
                                                    {(
                                                        (pre.weight_grams ??
                                                            pre.declared_grams) /
                                                        1000
                                                    ).toLocaleString(
                                                        'fr-FR',
                                                    )}{' '}
                                                    kg · {pre.reference}
                                                </span>
                                            </div>
                                            {selection.preregItem?.uuid ===
                                            pre.uuid ? (
                                                <span className="shrink-0 text-xs font-semibold text-muted-foreground">
                                                    En cours
                                                </span>
                                            ) : (
                                                <Link
                                                    className="shrink-0 cursor-pointer rounded-lg border border-border bg-muted px-2.5 py-1.5 text-[11px] font-bold text-foreground transition-all duration-150 hover:bg-gold"
                                                    href={guichet.url({
                                                        query: {
                                                            preregistration:
                                                                pre.uuid,
                                                        },
                                                    })}
                                                >
                                                    Prendre en charge
                                                </Link>
                                            )}
                                        </div>
                                    ))
                                )}
                            </div>
                        </section>

                        <section className="flex flex-col gap-3 rounded-xl bg-kora p-5 text-white">
                            <div className="flex items-center justify-between">
                                <span className="text-[11px] font-bold tracking-wider text-gold">
                                    RÉSUMÉ TRAJET SÉLECTIONNÉ
                                </span>
                                <Mi
                                    name="directions_bus"
                                    className="text-gold"
                                />
                            </div>
                            <div className="flex items-center justify-between">
                                <span className="text-[18px] leading-[24px] font-semibold">
                                    {depositHub.city} →{' '}
                                    {selection.destination.city}
                                </span>
                            </div>
                            <div className="flex items-center justify-between border-t border-white/15 pt-2 text-[12px] text-blue-300">
                                <span>Départ choisi :</span>
                                <span className="font-semibold text-white tabular-nums">
                                    {selection.freeDeposit
                                        ? 'Dépôt libre (prochain car)'
                                        : selection.departure
                                          ? `${selection.departure.legs[0]?.line_code ?? 'CAR'} (${dayLabel(selection.departure.departure_at)} ${clockLabel(selection.departure.departure_at)})`
                                          : 'Choisissez un départ ou cochez le dépôt libre'}
                                </span>
                            </div>
                        </section>
                    </aside>
                </div>
            </div>

            <footer className="sticky bottom-0 z-30 border-t border-border bg-card">
                <div className="flex w-full flex-col items-center justify-between gap-3 py-3.5 sm:flex-row">
                    <div className="flex items-center gap-2 text-muted-foreground">
                        <Mi name="info" className="text-lg text-digital" />
                        <span className="text-[14px]">
                            Poids maximum par colis standard :{' '}
                            <strong className="text-foreground">30 kg</strong>
                        </span>
                    </div>
                    <button
                        className="flex w-full cursor-pointer items-center justify-center gap-2 rounded-lg bg-gold px-6 py-3 text-[13px] leading-[18px] font-semibold text-kora transition-all duration-150 hover:bg-gold/80 active:scale-95 disabled:cursor-not-allowed disabled:opacity-50 sm:w-auto"
                        disabled={!routeReady}
                        onClick={onContinue}
                        type="button"
                    >
                        <span>
                            Continuer vers la pesée et les coordonnées
                            (Alt+Enter)
                        </span>
                        <Mi name="arrow_forward" className="text-lg" />
                    </button>
                </div>
            </footer>
        </>
    );
}
