import { BusFront } from 'lucide-react';
import { useEffect, useRef } from 'react';
import type { ComponentType } from 'react';
import flags from 'react-phone-number-input/flags';
import { cn } from '@/lib/utils';
import type { SaleStop } from './sale-types';

function journeyAnimation(stopCount: number) {
    const fadeIn = 750;
    const travelPerSegment = 9000 / (stopCount - 1);
    const stopDuration = 1000;
    const duration = 12500 + (stopCount - 2) * stopDuration;
    const keyframes: Keyframe[] = [
        { left: '0%', opacity: 0, offset: 0 },
        { left: '0%', opacity: 1, offset: fadeIn / duration },
    ];

    const stopArrivals: number[] = [];
    let elapsed = fadeIn;

    for (let index = 1; index < stopCount; index++) {
        const left = `${(100 * index) / (stopCount - 1)}%`;

        elapsed += travelPerSegment;
        keyframes.push({ left, opacity: 1, offset: elapsed / duration });

        if (index < stopCount - 1) {
            stopArrivals.push(elapsed);
            elapsed += stopDuration;
            keyframes.push({ left, opacity: 1, offset: elapsed / duration });
        }
    }

    keyframes.push(
        { left: '100%', opacity: 0, offset: (duration - 1000) / duration },
        { left: '100%', opacity: 0, offset: 1 },
    );

    return { duration, keyframes, stopArrivals, stopDuration };
}

export function ItineraryRouteLine({
    stops,
    delay,
    paused,
}: {
    stops: SaleStop[];
    delay: number;
    paused?: boolean;
}) {
    const bus = useRef<HTMLElement>(null);
    const track = useRef<HTMLDivElement>(null);
    const stopCount = stops.length;

    useEffect(() => {
        if (!bus.current || !track.current || paused !== false) {
            return;
        }

        const { duration, keyframes, stopArrivals, stopDuration } =
            journeyAnimation(stopCount);
        const timing = { duration, delay, iterations: Infinity };
        const animations = [bus.current.animate(keyframes, timing)];
        const badges = track.current.querySelectorAll<HTMLElement>(
            '[data-route-stop-badge]',
        );

        badges.forEach((badge, index) => {
            const arrival = stopArrivals[index] / duration;
            const enter = (stopArrivals[index] + 150) / duration;
            const leave = (stopArrivals[index] + stopDuration - 150) / duration;
            const departure = (stopArrivals[index] + stopDuration) / duration;

            animations.push(
                badge.animate(
                    [
                        { opacity: 0, translate: '0 4px', offset: 0 },
                        { opacity: 0, translate: '0 4px', offset: arrival },
                        { opacity: 1, translate: '0 0', offset: enter },
                        { opacity: 1, translate: '0 0', offset: leave },
                        { opacity: 0, translate: '0 4px', offset: departure },
                        { opacity: 0, translate: '0 4px', offset: 1 },
                    ],
                    timing,
                ),
            );
        });

        const start = document.timeline.currentTime;

        if (start !== null) {
            animations.forEach((animation) => {
                animation.startTime = start;
            });
        }

        return () => animations.forEach((animation) => animation.cancel());
    }, [delay, paused, stopCount]);

    return (
        <div
            className="route-line itinerary-route-line"
            aria-label="Arrêts du trajet"
        >
            <div ref={track} className="absolute inset-x-[4.5px] inset-y-0">
                {stops.map((stop, index) => {
                    const first = index === 0;
                    const last = index === stopCount - 1;
                    const country = stop.country.toUpperCase();
                    const Flag = (
                        flags as Record<
                            string,
                            ComponentType<{ title: string }>
                        >
                    )[country];
                    const label = [
                        first ? 'Départ' : last ? 'Arrivée' : 'Arrêt',
                        stop.city === stop.name
                            ? stop.city
                            : `${stop.city} · ${stop.name}`,
                    ].join(' · ');

                    return (
                        <span
                            key={`${stop.uuid}-${index}`}
                            role="img"
                            aria-label={label}
                            tabIndex={0}
                            onClick={(event) => event.stopPropagation()}
                            style={{
                                left: `${(100 * index) / (stopCount - 1)}%`,
                            }}
                            className="itinerary-route-stop absolute top-1/2 z-10 grid size-5 -translate-x-1/2 -translate-y-1/2 cursor-help place-items-center rounded-full outline-none hover:z-20 focus-visible:z-20 focus-visible:ring-2 focus-visible:ring-gold"
                        >
                            <span className="size-[9px] rounded-full border-2 border-digital bg-card" />
                            {!first && !last && paused !== undefined && (
                                <span
                                    data-route-stop-badge=""
                                    aria-hidden="true"
                                    className="pointer-events-none absolute bottom-[calc(100%+4px)] left-1/2 z-20 flex w-max max-w-44 -translate-x-1/2 items-center gap-2 rounded-md border border-border bg-popover px-2 py-1.5 text-left text-popover-foreground opacity-0 shadow-md"
                                >
                                    {Flag ? (
                                        <span className="w-5 shrink-0 overflow-hidden rounded-sm [&>svg]:block [&>svg]:w-full">
                                            <Flag title={country} />
                                        </span>
                                    ) : (
                                        <span className="shrink-0 text-xs font-semibold text-muted-foreground">
                                            {country}
                                        </span>
                                    )}
                                    <span className="grid gap-0.5">
                                        <strong className="text-xs leading-tight">
                                            {stop.name}
                                        </strong>
                                        <small className="text-[10px] leading-tight text-muted-foreground">
                                            {stop.city}
                                        </small>
                                    </span>
                                </span>
                            )}
                            <span
                                aria-hidden="true"
                                className={cn(
                                    'itinerary-route-stop-label pointer-events-none absolute bottom-full hidden w-max max-w-48 rounded-md border border-border bg-popover px-2 py-1 text-xs font-semibold text-popover-foreground shadow-md',
                                    first
                                        ? 'left-0'
                                        : last
                                          ? 'right-0'
                                          : 'left-1/2 -translate-x-1/2',
                                )}
                            >
                                {label}
                            </span>
                        </span>
                    );
                })}
                <i
                    ref={bus}
                    className="moving-bus pointer-events-none z-[11]"
                    aria-hidden="true"
                >
                    <BusFront className="size-3.5" />
                </i>
            </div>
        </div>
    );
}
