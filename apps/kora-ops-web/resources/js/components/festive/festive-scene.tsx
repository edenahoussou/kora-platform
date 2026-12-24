import type { FestiveSeasonKey } from '@/types/festive';
import './festive.css';

type FestiveSceneProps = {
    season: FestiveSeasonKey;
    /** Where the text sits decides which stars are kept clear of it. */
    surface: 'banner' | 'card';
};

// Percentages of the scene. Fixed positions keep the sky composed and
// identical between renders.
const STARS = [
    { x: 6, y: 27, size: 12 },
    { x: 17, y: 16, size: 8 },
    { x: 31, y: 21, size: 9 },
    { x: 46, y: 14, size: 12 },
    { x: 58, y: 24, size: 8 },
    { x: 67, y: 15, size: 9 },
    { x: 79, y: 27, size: 15 },
    { x: 90, y: 19, size: 9 },
    { x: 95, y: 41, size: 12 },
    { x: 86, y: 55, size: 8 },
    { x: 93, y: 72, size: 10 },
    { x: 3, y: 62, size: 8 },
    { x: 4, y: 88, size: 10 },
    { x: 72, y: 91, size: 8 },
] as const;

const FIREWORKS = [
    { x: 80, y: 24, size: 220, delay: 0.3 },
    { x: 58, y: 14, size: 130, delay: 1.1 },
    { x: 95, y: 43, size: 120, delay: 1.8 },
] as const;

const SKY = {
    banner: STARS.filter((star) => star.x >= 58),
    card: STARS.filter((star) => star.y <= 41),
} as const;

const BULB_COLORS = ['#f6b000', '#fff1cc', '#e0525e'] as const;
const BULBS_PER_SWAG = 5;
const RAYS = Array.from({ length: 14 }, (_, index) => (index * 360) / 14);

/** Night sky, garland or fireworks laid behind a navy KORA panel. */
export function FestiveScene({ season, surface }: FestiveSceneProps) {
    const compact = surface === 'card';

    return (
        <div
            aria-hidden="true"
            className="pointer-events-none absolute inset-0 overflow-hidden"
        >
            {SKY[surface].map((star, index) => (
                <svg
                    key={`${star.x}-${star.y}`}
                    viewBox="0 0 12 12"
                    className="festive-star"
                    style={{
                        left: `${star.x}%`,
                        top: `${star.y}%`,
                        width: star.size,
                        height: star.size,
                        animationDelay: `${(index % 5) * -0.9}s`,
                    }}
                >
                    <path
                        d="M6 0c.5 3.6 2.4 5.5 6 6-3.6.5-5.5 2.4-6 6-.5-3.6-2.4-5.5-6-6 3.6-.5 5.5-2.4 6-6Z"
                        fill={index % 3 === 0 ? '#f6b000' : '#fff1cc'}
                    />
                </svg>
            ))}

            {season === 'christmas' && <Garland swags={compact ? 3 : 5} />}

            {season === 'new_year' &&
                FIREWORKS.slice(0, compact ? 1 : undefined).map((firework) => (
                    <Firework key={firework.x} {...firework} />
                ))}
        </div>
    );
}

function Garland({ swags }: { swags: number }) {
    const wire = Array.from(
        { length: swags },
        (_, swag) => `Q${swag * 100 + 50} 50 ${(swag + 1) * 100} 4`,
    ).join(' ');

    return (
        <div className="absolute inset-x-0 top-0 h-12">
            <svg
                viewBox={`0 0 ${swags * 100} 48`}
                preserveAspectRatio="none"
                className="absolute inset-0 size-full"
            >
                <path
                    d={`M0 4 ${wire}`}
                    fill="none"
                    stroke="rgba(255,255,255,0.32)"
                    strokeWidth="1.25"
                    vectorEffect="non-scaling-stroke"
                />
            </svg>
            {Array.from({ length: swags * BULBS_PER_SWAG }, (_, index) => {
                const t = ((index % BULBS_PER_SWAG) + 0.5) / BULBS_PER_SWAG;
                const swag = Math.floor(index / BULBS_PER_SWAG);

                return (
                    <span
                        key={index}
                        className="festive-bulb"
                        style={{
                            left: `${((swag + t) / swags) * 100}%`,
                            // Same quadratic curve as the wire.
                            top: 4 + 92 * t * (1 - t),
                            color: BULB_COLORS[index % BULB_COLORS.length],
                            animationDelay: `${index * 70}ms, ${2.4 + (index % 4) * 0.8}s`,
                        }}
                    />
                );
            })}
        </div>
    );
}

function Firework({ x, y, size, delay }: (typeof FIREWORKS)[number]) {
    return (
        <svg
            viewBox="-50 -50 100 100"
            className="absolute -translate-x-1/2 -translate-y-1/2"
            style={{ left: `${x}%`, top: `${y}%`, width: size, height: size }}
        >
            {RAYS.map((angle, index) => {
                const reach = index % 2 === 0 ? 46 : 34;
                const color = index % 2 === 0 ? '#f6b000' : '#fff1cc';

                return (
                    <g key={angle} transform={`rotate(${angle})`}>
                        <circle
                            cx={reach}
                            r="1"
                            fill={color}
                            className="festive-ember"
                            style={{ animationDelay: `${delay}s` }}
                        />
                        <line
                            x1="7"
                            x2={reach}
                            pathLength="1"
                            stroke={color}
                            strokeWidth="1.2"
                            strokeLinecap="round"
                            className="festive-ray"
                            style={{ animationDelay: `${delay}s` }}
                        />
                    </g>
                );
            })}
        </svg>
    );
}
