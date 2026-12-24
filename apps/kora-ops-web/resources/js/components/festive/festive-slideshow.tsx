import { useEffect, useState } from 'react';
import { cn } from '@/lib/utils';
import type { FestiveSeasonKey } from '@/types/festive';
import './festive.css';

type Slide = {
    src: string;
    /** Vertical framing: keeps the scene and the KORA logo in view on wide panels. */
    position: string;
};

const SLIDE_DURATION_MS = 6000;

const driver: Slide = {
    src: '/images/festive/christmas-driver.webp',
    position: '50% 62%',
};
const passengers: Slide = {
    src: '/images/festive/christmas-passengers.webp',
    position: '50% 62%',
};
const arrival: Slide = {
    src: '/images/festive/christmas-arrival.webp',
    position: '50% 38%',
};
const newYear: Slide = {
    src: '/images/festive/new-year.webp',
    position: '50% 55%',
};

const slidesBySeason: Record<FestiveSeasonKey, Slide[]> = {
    christmas: [driver, passengers, arrival],
    holidays: [driver, passengers, arrival],
    new_year: [newYear, arrival],
};

/**
 * Full-bleed festive photos sliding behind the login brand panel.
 *
 * The first photo loads lazily, so nothing is downloaded while the panel is
 * hidden (below `lg`); the others are only requested once it is displayed.
 */
export function FestiveSlideshow({ season }: { season: FestiveSeasonKey }) {
    const slides = slidesBySeason[season];
    const [ready, setReady] = useState(false);
    const [{ current, previous }, setPosition] = useState<{
        current: number;
        previous: number | null;
    }>({ current: 0, previous: null });

    useEffect(() => {
        if (!ready) {
            return;
        }

        const timer = window.setInterval(() => {
            setPosition(({ current }) => ({
                current: (current + 1) % slides.length,
                previous: current,
            }));
        }, SLIDE_DURATION_MS);

        return () => window.clearInterval(timer);
    }, [ready, slides.length]);

    return (
        <div className="absolute inset-0 overflow-hidden">
            {slides.map(({ src, position }, index) =>
                index === 0 || ready ? (
                    <img
                        key={src}
                        src={src}
                        alt=""
                        loading={index === 0 ? 'lazy' : 'eager'}
                        decoding="async"
                        onLoad={index === 0 ? () => setReady(true) : undefined}
                        style={{ objectPosition: position }}
                        className={cn(
                            'festive-slide',
                            index === current && 'festive-slide-current',
                            index === current &&
                                previous !== null &&
                                'festive-slide-enter',
                            index === previous && 'festive-slide-leave',
                        )}
                    />
                ) : null,
            )}
            <div className="festive-slide-veil" />
        </div>
    );
}
