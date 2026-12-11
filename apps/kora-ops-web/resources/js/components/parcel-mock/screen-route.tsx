import { useMemo, useState } from 'react';
import { Mi } from '@/components/parcel-mock/material-icon';
import {
    DEPARTURES_BY_DESTINATION,
    DESTINATIONS,
    PREREGISTRATIONS,
} from '@/components/parcel-mock/mock-data';
import type { MockDestination } from '@/components/parcel-mock/mock-data';

export type RouteSelection = {
    destination: MockDestination;
    departureId: string | null;
    freeDeposit: boolean;
    mode: 'direct' | 'prereg';
    preregRef: string | null;
    preregName: string | null;
};

type ScreenRouteProps = {
    selection: RouteSelection;
    onChange: (next: RouteSelection) => void;
    onContinue: () => void;
    showToast: (message: string) => void;
};

const WINDOWS = ["Aujourd'hui", 'Demain', 'Tous'] as const;

export function ScreenRoute({
    selection,
    onChange,
    onContinue,
    showToast,
}: ScreenRouteProps) {
    const [windowPill, setWindowPill] =
        useState<(typeof WINDOWS)[number]>("Aujourd'hui");
    const [destOpen, setDestOpen] = useState(false);
    const [destFilter, setDestFilter] = useState('');

    const departures =
        DEPARTURES_BY_DESTINATION[selection.destination.id] ?? [];
    const selectedDeparture = departures.find(
        (d) => d.id === selection.departureId,
    );

    const filteredDestinations = useMemo(() => {
        const query = destFilter.trim().toLowerCase();

        if (!query) {
            return DESTINATIONS;
        }

        return DESTINATIONS.filter((d) => d.full.toLowerCase().includes(query));
    }, [destFilter]);

    const pickDestination = (dest: MockDestination) => {
        const first = (DEPARTURES_BY_DESTINATION[dest.id] ?? [])[0];
        onChange({
            ...selection,
            destination: dest,
            departureId: selection.freeDeposit ? null : (first?.id ?? null),
        });
        setDestFilter('');
        setDestOpen(false);
    };

    return (
        <>
            <div className="flex w-full flex-1 flex-col gap-5 py-6">
                <div className="grid grid-cols-1 items-start gap-5 lg:grid-cols-12">
                    <div className="flex flex-col gap-5 lg:col-span-8">
                        <section className="flex flex-col gap-5 rounded-xl border border-pg-line bg-white p-6">
                            <div className="flex items-center justify-between border-b border-pg-line pb-3">
                                <div className="flex items-center gap-2.5">
                                    <Mi name="route" className="text-kora" />
                                    <h2 className="text-[18px] leading-[24px] font-semibold text-kora">
                                        Point de Départ &amp; Destination
                                    </h2>
                                </div>
                                <span className="text-[12px] text-pg-ink">
                                    Réseau KORA Interurbain · 27 hubs
                                </span>
                            </div>
                            <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                                <div className="flex flex-col gap-1.5">
                                    <span className="flex items-center justify-between text-[13px] leading-[18px] font-semibold text-kora">
                                        <span>
                                            Agence de départ (verrouillée)
                                        </span>
                                        <span className="inline-flex items-center gap-1 rounded-full bg-pg-ok/10 px-2 py-0.5 text-[11px] font-bold text-pg-ok">
                                            <span className="h-1.5 w-1.5 rounded-full bg-pg-ok" />
                                            Site actif
                                        </span>
                                    </span>
                                    <div className="flex items-center gap-2.5 rounded-lg border border-pg-line bg-pg-low px-3.5 py-2.5 text-kora">
                                        <Mi
                                            name="lock"
                                            className="text-lg text-pg-ink"
                                        />
                                        <span className="truncate text-[14px] font-semibold">
                                            Cotonou — Agence Étoile
                                            (HUB-COTO-01)
                                        </span>
                                    </div>
                                </div>
                                <div className="relative flex flex-col gap-1.5">
                                    <label
                                        className="text-[13px] leading-[18px] font-semibold text-kora"
                                        htmlFor="dest-search"
                                    >
                                        Destination finale
                                    </label>
                                    <div className="relative">
                                        <Mi
                                            name="search"
                                            className="absolute top-1/2 left-3 -translate-y-1/2 text-lg text-pg-ink"
                                        />
                                        <input
                                            className="w-full rounded-lg border border-pg-line bg-white py-2.5 pr-9 pl-10 text-[14px] font-semibold text-kora placeholder:text-pg-ink focus:border-digital focus:ring-2 focus:ring-digital focus:outline-none"
                                            id="dest-search"
                                            onChange={(event) => {
                                                setDestFilter(
                                                    event.target.value,
                                                );
                                                setDestOpen(true);
                                            }}
                                            onFocus={() => setDestOpen(true)}
                                            placeholder="Rechercher parmi 27 agences et hubs..."
                                            type="text"
                                            value={
                                                destFilter !== ''
                                                    ? destFilter
                                                    : selection.destination.full
                                            }
                                        />
                                        <Mi
                                            name="expand_more"
                                            className="absolute top-1/2 right-3 -translate-y-1/2 text-lg text-pg-ink"
                                        />
                                    </div>
                                    {destOpen && (
                                        <div className="absolute top-full right-0 left-0 z-20 mt-1 overflow-hidden rounded-lg border border-pg-line bg-white shadow-lg">
                                            {filteredDestinations.map((d) => (
                                                <button
                                                    key={d.id}
                                                    className="w-full px-3.5 py-2.5 text-left text-[14px] font-semibold text-kora hover:bg-pg-low"
                                                    onClick={() =>
                                                        pickDestination(d)
                                                    }
                                                    type="button"
                                                >
                                                    {d.full}
                                                </button>
                                            ))}
                                            {filteredDestinations.length ===
                                                0 && (
                                                <p className="px-3.5 py-2.5 text-[12px] text-pg-ink">
                                                    Aucune destination ne
                                                    correspond (données de
                                                    démonstration).
                                                </p>
                                            )}
                                        </div>
                                    )}
                                </div>
                            </div>
                            <div className="flex flex-col gap-2">
                                <span className="text-[11px] font-bold text-pg-ink">
                                    Destinations fréquentes :
                                </span>
                                <div className="flex flex-wrap gap-2">
                                    {DESTINATIONS.map((d) => (
                                        <button
                                            key={d.id}
                                            className={`rounded-full px-3 py-1.5 text-[13px] leading-[18px] font-semibold transition-all duration-150 hover:-translate-y-0.5 hover:shadow-sm ${
                                                selection.destination.id ===
                                                d.id
                                                    ? 'bg-kora text-white'
                                                    : 'border border-pg-line bg-pg-low text-kora hover:bg-pg-mid'
                                            }`}
                                            onClick={() => pickDestination(d)}
                                            type="button"
                                        >
                                            {d.city}
                                        </button>
                                    ))}
                                </div>
                            </div>
                            <div className="flex flex-wrap items-center justify-between gap-3 border-t border-pg-line pt-2">
                                <span className="text-[13px] leading-[18px] font-semibold text-kora">
                                    Fenêtre d&apos;expédition :
                                </span>
                                <div className="flex items-center gap-2">
                                    {WINDOWS.map((w) => (
                                        <button
                                            key={w}
                                            className={`rounded-lg px-3.5 py-1.5 text-[13px] leading-[18px] font-semibold transition-all duration-150 ${
                                                windowPill === w
                                                    ? 'bg-gold text-kora'
                                                    : 'border border-pg-line bg-pg-low text-pg-ink hover:text-kora'
                                            }`}
                                            onClick={() => setWindowPill(w)}
                                            type="button"
                                        >
                                            {w === "Aujourd'hui"
                                                ? `Aujourd'hui (${departures.length} départs)`
                                                : w}
                                        </button>
                                    ))}
                                </div>
                            </div>
                        </section>

                        <section className="flex flex-col gap-4 rounded-xl border border-pg-line bg-white p-6">
                            <div className="flex items-center justify-between border-b border-pg-line pb-3">
                                <div className="flex items-center gap-2.5">
                                    <Mi
                                        name="directions_bus"
                                        className="text-kora"
                                    />
                                    <h2 className="text-[18px] leading-[24px] font-semibold text-kora">
                                        Départs Disponibles &amp; Capacité Soute
                                    </h2>
                                </div>
                                <span className="text-[12px] text-pg-ink">
                                    Sélectionnez le car d&apos;acheminement
                                </span>
                            </div>
                            <div className="flex flex-col gap-3">
                                {departures.map((dep) => {
                                    const isSelected =
                                        !selection.freeDeposit &&
                                        selection.departureId === dep.id;
                                    const lowCapacity =
                                        dep.remainingKg / dep.totalKg <= 0.55;

                                    return (
                                        <button
                                            key={dep.id}
                                            className={`flex w-full flex-col justify-between gap-3 rounded-xl p-4 text-left transition-all duration-150 hover:-translate-y-0.5 hover:shadow-sm active:scale-[0.995] md:flex-row md:items-center ${
                                                isSelected
                                                    ? 'border-2 border-gold bg-pg-low/60'
                                                    : 'border border-pg-line bg-white hover:bg-pg-low'
                                            }`}
                                            onClick={() =>
                                                onChange({
                                                    ...selection,
                                                    departureId: dep.id,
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
                                                    className={`mt-0.5 ${isSelected ? 'text-gold' : 'text-pg-ink'}`}
                                                />
                                                <div className="flex flex-col gap-1">
                                                    <div className="flex flex-wrap items-center gap-2">
                                                        <span className="text-[14px] font-semibold text-kora tabular-nums">
                                                            {dep.time} (Bus{' '}
                                                            {dep.bus})
                                                        </span>
                                                        <span className="text-pg-ink">
                                                            ·
                                                        </span>
                                                        <span className="text-[14px] text-kora">
                                                            Cotonou →{' '}
                                                            {
                                                                selection
                                                                    .destination
                                                                    .city
                                                            }
                                                        </span>
                                                        {dep.direct && (
                                                            <span className="rounded bg-digital/10 px-2 py-0.5 text-[11px] font-bold text-digital">
                                                                Direct
                                                            </span>
                                                        )}
                                                    </div>
                                                    <div className="flex flex-wrap items-center gap-3 text-[12px] text-pg-ink tabular-nums">
                                                        <span>
                                                            Soute restante :{' '}
                                                            <strong
                                                                className={
                                                                    lowCapacity
                                                                        ? 'text-pg-warn'
                                                                        : 'text-pg-ok'
                                                                }
                                                            >
                                                                {
                                                                    dep.remainingKg
                                                                }{' '}
                                                                kg /{' '}
                                                                {dep.totalKg} kg
                                                            </strong>
                                                        </span>
                                                        {dep.arrival && (
                                                            <>
                                                                <span>·</span>
                                                                <span>
                                                                    Arrivée
                                                                    estimée{' '}
                                                                    {
                                                                        dep.arrival
                                                                    }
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
                                                            ? 'bg-pg-ok/10 text-pg-ok'
                                                            : 'bg-pg-mid text-pg-ink'
                                                    }`}
                                                >
                                                    {isSelected
                                                        ? 'Sélectionné'
                                                        : 'Disponible'}
                                                </span>
                                            </div>
                                        </button>
                                    );
                                })}
                            </div>
                            <label className="flex cursor-pointer items-center gap-3 border-t border-pg-line pt-3 select-none">
                                <input
                                    checked={selection.freeDeposit}
                                    className="h-4 w-4 rounded border-pg-line text-kora focus:ring-digital"
                                    onChange={(event) =>
                                        onChange({
                                            ...selection,
                                            freeDeposit: event.target.checked,
                                        })
                                    }
                                    type="checkbox"
                                />
                                <span className="text-[14px] text-kora">
                                    Mettre en dépôt libre (acheminer sur le
                                    prochain car disponible)
                                </span>
                            </label>
                        </section>
                    </div>

                    <aside className="flex flex-col gap-5 lg:sticky lg:top-20 lg:col-span-4">
                        <section className="flex flex-col gap-4 rounded-xl border border-pg-line bg-white p-5">
                            <div className="flex items-center justify-between">
                                <div className="flex items-center gap-2">
                                    <Mi
                                        name="qr_code_scanner"
                                        className="text-kora"
                                    />
                                    <h2 className="text-[18px] leading-[24px] font-semibold text-kora">
                                        Scanner QR Client / Recherche
                                    </h2>
                                </div>
                                <span className="rounded-full bg-gold/20 px-2 py-0.5 text-[11px] font-bold text-kora">
                                    5 en attente
                                </span>
                            </div>
                            <button
                                className="flex flex-col items-center justify-center gap-2 rounded-xl border-2 border-dashed border-pg-line bg-pg-low p-4 text-center"
                                onClick={() =>
                                    showToast(
                                        'Lecteur optique simulé : aucun scan réel.',
                                    )
                                }
                                type="button"
                            >
                                <div className="flex h-12 w-12 items-center justify-center rounded-full border border-pg-line bg-white">
                                    <Mi
                                        name="qr_code_scanner"
                                        className="text-2xl text-kora"
                                    />
                                </div>
                                <p className="text-[13px] leading-[18px] font-semibold text-kora">
                                    Scanner le QR du client
                                </p>
                                <p className="text-[12px] text-pg-ink">
                                    Lecteur optique simulé · aucune caméra
                                    n&apos;est utilisée
                                </p>
                            </button>
                            <div className="relative">
                                <Mi
                                    name="search"
                                    className="absolute top-1/2 left-3 -translate-y-1/2 text-lg text-pg-ink"
                                />
                                <input
                                    className="w-full rounded-lg border border-pg-line bg-white py-2 pr-3 pl-9 text-[14px] text-kora placeholder:text-pg-ink focus:border-digital focus:ring-2 focus:ring-digital focus:outline-none"
                                    placeholder="Saisir Réf. KC-XXXXXXXX-XXXXX ou Tél..."
                                    type="text"
                                />
                            </div>
                            <div className="flex flex-col divide-y divide-pg-line">
                                {PREREGISTRATIONS.map((pre) => (
                                    <div
                                        key={pre.detail}
                                        className="flex items-center justify-between gap-2 py-3"
                                    >
                                        <div className="flex min-w-0 flex-col">
                                            <span className="truncate text-[14px] font-semibold text-kora">
                                                {pre.name}
                                            </span>
                                            <span className="text-[12px] text-pg-ink tabular-nums">
                                                {pre.detail}
                                            </span>
                                        </div>
                                        <button
                                            className="shrink-0 rounded-lg border border-pg-line bg-pg-low px-2.5 py-1.5 text-[11px] font-bold text-kora transition-all duration-150 hover:bg-gold"
                                            onClick={() => {
                                                const ref =
                                                    pre.detail
                                                        .split('·')[2]
                                                        ?.trim() ?? '';
                                                onChange({
                                                    ...selection,
                                                    mode: 'prereg',
                                                    preregRef: ref,
                                                    preregName: pre.name,
                                                });
                                                showToast(
                                                    `Pré-enregistrement ${ref} chargé (simulation).`,
                                                );
                                            }}
                                            type="button"
                                        >
                                            Prendre en charge
                                        </button>
                                    </div>
                                ))}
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
                                    Cotonou → {selection.destination.city}
                                </span>
                                <span className="rounded-full bg-white/10 px-2.5 py-1 text-[11px] font-bold text-gold tabular-nums">
                                    {selection.destination.transit}
                                </span>
                            </div>
                            <div className="flex items-center justify-between border-t border-white/15 pt-2 text-[12px] text-pg-bluefix-dim">
                                <span>Départ assigné :</span>
                                <span className="font-semibold text-white tabular-nums">
                                    {selection.freeDeposit
                                        ? 'Dépôt libre (prochain car)'
                                        : selectedDeparture
                                          ? `${selectedDeparture.bus} (${selectedDeparture.time})`
                                          : 'Aucun départ choisi'}
                                </span>
                            </div>
                        </section>
                    </aside>
                </div>
            </div>
            <footer className="sticky bottom-0 z-30 border-t border-pg-line bg-white">
                <div className="flex w-full flex-col items-center justify-between gap-3 py-3.5 sm:flex-row">
                    <div className="flex items-center gap-2 text-pg-ink">
                        <Mi name="info" className="text-lg text-digital" />
                        <span className="text-[14px]">
                            Poids maximum par colis standard :{' '}
                            <strong className="text-kora">30 kg</strong>
                        </span>
                    </div>
                    <button
                        className="flex w-full items-center justify-center gap-2 rounded-lg bg-gold px-6 py-3 text-[13px] leading-[18px] font-semibold text-kora transition-all duration-150 hover:bg-pg-golddim active:scale-95 sm:w-auto"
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
