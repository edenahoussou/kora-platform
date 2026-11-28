import { ArrowLeft, ArrowRight, BusFront } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import { Skeleton } from '@/components/ui/skeleton';
import { cn } from '@/lib/utils';
import { ItineraryCard } from './itinerary-card';
import type { SaleItinerary } from './sale-types';
import { formatIsoDate, getIsoTimestamp, isToday } from './sale-utils';

type Props = {
    itineraries: SaleItinerary[];
    selectedLegsKey: string | null;
    onSelect: (itinerary: SaleItinerary) => void;
    disabled?: boolean;
    busMotionPaused?: boolean;
    hasDate?: boolean;
    direction?: 'outbound' | 'inbound';
    emptyReason?: 'incompatible-with-outbound';
};

function itineraryKey(itinerary: SaleItinerary): string {
    return itinerary.legs
        .map(
            (leg) =>
                `${leg.departureUuid}:${leg.originStop.uuid}:${leg.destinationStop.uuid}`,
        )
        .join('|');
}

/**
 * Détecte si au moins un itinéraire de la liste a une tarification
 * dynamique appliquée (base ≠ final sur au moins une jambe).
 */
function hasDynamicPricingInList(itineraries: SaleItinerary[]): boolean {
    return itineraries.some((itinerary) =>
        itinerary.legs.some(
            (leg) =>
                leg.baseAmount != null &&
                leg.finalAmount != null &&
                leg.baseAmount !== leg.finalAmount,
        ),
    );
}

export function ItineraryList({
    itineraries,
    selectedLegsKey,
    onSelect,
    hasDate = true,
    disabled = false,
    busMotionPaused,
    direction = 'outbound',
    emptyReason,
}: Props) {
    const [now, setNow] = useState(() => Date.now());
    const nextItineraryKey = useMemo(() => {
        const next = itineraries
            .map((itinerary) => {
                const firstLeg = itinerary.legs[0];

                if (!firstLeg) {
                    return null;
                }

                return {
                    key: itineraryKey(itinerary),
                    timestamp: getIsoTimestamp(firstLeg.departureAt),
                };
            })
            .filter(
                (
                    item,
                ): item is {
                    key: string;
                    timestamp: number;
                } => {
                    if (
                        item === null ||
                        item.timestamp === null ||
                        item.timestamp <= now
                    ) {
                        return false;
                    }

                    const itinerary = itineraries.find(
                        (i) => itineraryKey(i) === item.key,
                    );

                    return isToday(
                        formatIsoDate(itinerary?.legs[0]?.departureAt ?? null),
                    );
                },
            )
            .sort((first, second) => first.timestamp - second.timestamp)[0];

        return next?.key ?? null;
    }, [itineraries, now]);

    useEffect(() => {
        const interval = window.setInterval(() => {
            setNow(Date.now());
        }, 60_000);

        return () => window.clearInterval(interval);
    }, []);

    const hasDynamic = hasDynamicPricingInList(itineraries);

    return (
        <section
            className={cn(
                'departure-results',
                direction === 'inbound' && 'departure-results-inbound',
            )}
        >
            <div className="results-head">
                <div>
                    <span className="section-kicker">
                        {direction === 'inbound'
                            ? hasDate
                                ? `Retour disponibles (${itineraries.length})`
                                : `Prochains retours (${itineraries.length})`
                            : hasDate
                              ? `Aller disponibles (${itineraries.length})`
                              : `Prochains allers (${itineraries.length})`}
                    </span>
                    <h2 className="results-title">
                        {direction === 'inbound' ? (
                            <>
                                <ArrowLeft className="size-4 text-gold" />
                                {hasDate
                                    ? 'Choisissez le retour'
                                    : 'Retours à venir'}
                                <BusFront className="size-4 text-gold" />
                            </>
                        ) : (
                            <>
                                <BusFront className="size-4 text-gold" />
                                {hasDate
                                    ? "Choisissez l'aller"
                                    : 'Départs à venir'}
                                <ArrowRight className="size-4 text-gold" />
                            </>
                        )}
                    </h2>
                </div>
                {hasDynamic && (
                    <span className="service-promise">
                        <i>✓</i> Prix final garanti
                    </span>
                )}
            </div>
            {hasDynamic && (
                <div className="pricing-intelligence-strip" role="status">
                    <span
                        className="pricing-intelligence-pulse"
                        aria-hidden="true"
                    >
                        <i className="pricing-intelligence-dot" />
                    </span>
                    <div className="pricing-intelligence-body">
                        <span className="pricing-intelligence-eyebrow">
                            Tarification dynamique
                        </span>
                        <strong className="pricing-intelligence-title">
                            Prix calculés en temps réel
                        </strong>
                        <small className="pricing-intelligence-desc">
                            Les prix affichés intègrent les majorations et
                            réductions dynamiques. Les billets déjà achetés
                            restent inchangés.
                        </small>
                    </div>
                    <span
                        className="pricing-intelligence-sheen"
                        aria-hidden="true"
                    />
                </div>
            )}
            {itineraries.length > 0 ? (
                <div className="departure-list">
                    {itineraries.map((itinerary, index) => (
                        <ItineraryCard
                            key={itineraryKey(itinerary)}
                            itinerary={itinerary}
                            selected={
                                itineraryKey(itinerary) === selectedLegsKey
                            }
                            isNextDeparture={
                                itineraryKey(itinerary) === nextItineraryKey
                            }
                            now={now}
                            direction={direction}
                            busAnimationDelayMs={
                                -(
                                    index * 1900 +
                                    (direction === 'inbound' ? 950 : 0)
                                )
                            }
                            busMotionPaused={busMotionPaused}
                            disabled={disabled}
                            onSelect={() => onSelect(itinerary)}
                        />
                    ))}
                </div>
            ) : (
                <div className="grid min-h-48 place-items-center rounded-[1.1rem] border border-dashed border-border bg-card p-8 text-center">
                    <span className="grid size-11 place-items-center rounded-full bg-muted text-muted-foreground">
                        <BusFront className="size-5" />
                    </span>
                    <div className="mt-3">
                        <strong className="block text-[0.8rem] font-extrabold text-foreground">
                            {emptyReason === 'incompatible-with-outbound'
                                ? 'Aucun retour compatible'
                                : direction === 'inbound'
                                  ? 'Aucun retour trouvé'
                                  : 'Aucun itinéraire trouvé'}
                        </strong>
                        <span className="mt-1 block text-[0.6875rem] text-muted-foreground">
                            {emptyReason === 'incompatible-with-outbound'
                                ? "Les retours disponibles partent avant ou en même temps que l'aller sélectionné. Choisissez un aller plus tôt ou une autre date de retour."
                                : hasDate
                                  ? 'Modifiez vos critères puis relancez la recherche.'
                                  : 'Sélectionnez une date précise ou élargissez la ville de départ/descente.'}
                        </span>
                    </div>
                </div>
            )}
        </section>
    );
}

export function ItineraryListSkeleton({ roundTrip }: { roundTrip: boolean }) {
    return (
        <div className="sale-itineraries">
            <p role="status" className="sr-only">
                Recherche des itinéraires en cours.
            </p>
            <div aria-hidden="true" className="sale-itineraries">
                {(roundTrip ? ['outbound', 'inbound'] : ['outbound']).map(
                    (direction) => (
                        <section
                            key={direction}
                            className={cn(
                                'departure-results',
                                direction === 'inbound' &&
                                    'departure-results-inbound',
                            )}
                        >
                            <div className="results-head">
                                <div className="grid gap-2">
                                    <Skeleton className="h-3 w-28 motion-reduce:animate-none" />
                                    <Skeleton className="h-5 w-44 motion-reduce:animate-none" />
                                </div>
                            </div>
                            <div className="departure-list">
                                {[1, 2, 3].map((row) => (
                                    <div
                                        key={row}
                                        className="grid gap-4 rounded-[1.1rem] border border-border bg-card p-4 sm:grid-cols-[5rem_minmax(0,1fr)_7rem] sm:items-center"
                                    >
                                        <div className="grid gap-2">
                                            <Skeleton className="h-6 w-16 motion-reduce:animate-none" />
                                            <Skeleton className="h-3 w-12 motion-reduce:animate-none" />
                                        </div>
                                        <div className="grid gap-3">
                                            <Skeleton className="h-4 w-2/3 motion-reduce:animate-none" />
                                            <Skeleton className="h-1 w-full motion-reduce:animate-none" />
                                            <div className="flex justify-between gap-3">
                                                <Skeleton className="h-3 w-1/3 motion-reduce:animate-none" />
                                                <Skeleton className="h-3 w-1/4 motion-reduce:animate-none" />
                                            </div>
                                        </div>
                                        <div className="grid gap-2 sm:justify-items-end">
                                            <Skeleton className="h-5 w-20 motion-reduce:animate-none" />
                                            <Skeleton className="h-8 w-24 motion-reduce:animate-none" />
                                        </div>
                                    </div>
                                ))}
                            </div>
                        </section>
                    ),
                )}
            </div>
        </div>
    );
}
