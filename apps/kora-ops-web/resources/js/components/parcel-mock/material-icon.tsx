type MiProps = {
    name: string;
    className?: string;
    fill?: boolean;
};

export function Mi({ name, className, fill }: MiProps) {
    return (
        <span
            aria-hidden="true"
            className={`material-symbols-outlined ${className ?? ''}`}
            style={fill ? { fontVariationSettings: "'FILL' 1" } : undefined}
        >
            {name}
        </span>
    );
}
