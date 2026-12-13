export function Mi({
    name,
    className = '',
    fill = false,
}: {
    name: string;
    className?: string;
    fill?: boolean;
}) {
    return (
        <span
            aria-hidden="true"
            className={`material-symbols-outlined select-none ${className}`}
            style={{
                fontVariationSettings: fill
                    ? "'FILL' 1, 'wght' 500"
                    : "'FILL' 0, 'wght' 400",
            }}
        >
            {name}
        </span>
    );
}
