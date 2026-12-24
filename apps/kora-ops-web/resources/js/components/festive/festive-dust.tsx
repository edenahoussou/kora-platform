import './festive.css';

const GRAINS = [
    { left: -10, top: 13, size: 6 },
    { left: -20, top: 17, size: 5 },
    { left: -30, top: 12, size: 4 },
    { left: -41, top: 18, size: 3 },
    { left: -53, top: 14, size: 3 },
] as const;

/** Golden trail left behind the bus (parent must be positioned). */
export function FestiveDust() {
    return (
        <span aria-hidden="true" className="pointer-events-none">
            {GRAINS.map((grain, index) => (
                <span
                    key={grain.left}
                    className="festive-dust"
                    style={{
                        left: grain.left,
                        top: grain.top,
                        width: grain.size,
                        height: grain.size,
                        animationDelay: `${index * 180}ms`,
                    }}
                />
            ))}
        </span>
    );
}
