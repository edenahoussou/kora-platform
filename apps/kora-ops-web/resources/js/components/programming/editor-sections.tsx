import { Check, Info } from 'lucide-react';
import type { ReactNode, Ref } from 'react';
import { cn } from '@/lib/utils';

export function EditorHelp({
    title,
    children,
    progress,
}: {
    title: string;
    children: ReactNode;
    progress: string;
}) {
    return (
        <div className="grid gap-3 rounded-2xl border border-border bg-card p-5 sm:grid-cols-[auto_1fr_auto] sm:items-center">
            <span className="grid size-11 place-items-center rounded-xl bg-gold/15 text-kora dark:text-gold">
                <Info size={20} strokeWidth={2} />
            </span>
            <div>
                <p className="text-sm font-extrabold text-foreground">
                    {title}
                </p>
                <p className="mt-0.5 text-xs leading-relaxed text-muted-foreground">
                    {children}
                </p>
            </div>
            <span className="hidden rounded-lg bg-gold px-3 py-1.5 text-xs font-extrabold text-kora sm:block">
                {progress}
            </span>
        </div>
    );
}

export function EditorSteps({
    steps,
    descriptions,
    step,
    onStep,
    lastEnabled = steps.length - 1,
    className,
    animated = false,
}: {
    steps: string[];
    descriptions: string[];
    step: number;
    onStep: (step: number) => void;
    lastEnabled?: number;
    className: string;
    animated?: boolean;
}) {
    return (
        <nav
            aria-label="Étapes de création"
            className={cn(
                'relative grid grid-cols-1 gap-2 rounded-2xl border border-border bg-card p-2',
                className,
            )}
        >
            {animated && (
                <div
                    className="pointer-events-none absolute inset-x-2 bottom-0 hidden h-0.5 sm:block"
                    aria-hidden="true"
                >
                    <div
                        className="h-full rounded-full bg-gold motion-safe:transition-transform motion-safe:duration-[220ms] motion-safe:ease-[cubic-bezier(0.22,1,0.36,1)]"
                        style={{
                            width: `${100 / steps.length}%`,
                            transform: `translateX(${step * 100}%)`,
                        }}
                    />
                </div>
            )}
            {steps.map((label, index) => (
                <button
                    key={label}
                    type="button"
                    disabled={index > lastEnabled}
                    onClick={() => onStep(index)}
                    aria-current={step === index ? 'step' : undefined}
                    title={descriptions[index]}
                    className={cn(
                        'flex items-center gap-3 rounded-xl px-3 py-3 text-left transition-all duration-200 enabled:cursor-pointer disabled:cursor-not-allowed',
                        step === index
                            ? 'bg-gold/15 text-foreground ring-1 ring-gold/40'
                            : 'text-muted-foreground enabled:hover:bg-muted/60 enabled:hover:text-foreground',
                    )}
                >
                    <span
                        className={cn(
                            'grid size-8 shrink-0 place-content-center rounded-full border text-xs font-extrabold transition-colors',
                            step > index
                                ? 'border-emerald-500 bg-emerald-500 text-white'
                                : step === index
                                  ? 'border-gold bg-gold text-kora'
                                  : 'border-border bg-card text-muted-foreground',
                        )}
                    >
                        {step > index ? (
                            <Check
                                size={14}
                                strokeWidth={3}
                                className={animated ? 'one-off-pop' : undefined}
                            />
                        ) : (
                            index + 1
                        )}
                    </span>
                    <span className="min-w-0">
                        <strong className="block text-xs font-extrabold text-foreground">
                            {label}
                        </strong>
                        <small className="mt-0.5 block truncate text-[0.6875rem] font-medium text-muted-foreground">
                            {descriptions[index]}
                        </small>
                    </span>
                </button>
            ))}
        </nav>
    );
}

export function EditorStepHeading({
    title,
    description,
    progress,
    badge,
    headingRef,
}: {
    title: string;
    description?: string;
    progress?: string;
    badge?: string;
    headingRef?: Ref<HTMLHeadingElement>;
}) {
    return (
        <div className="flex items-start justify-between gap-4 border-b border-border pb-5">
            <div>
                {progress && (
                    <span className="text-[0.6875rem] font-extrabold tracking-wider text-gold uppercase">
                        {progress}
                    </span>
                )}
                <h2
                    ref={headingRef}
                    tabIndex={headingRef ? -1 : undefined}
                    className="mt-1 text-lg font-extrabold tracking-[-0.03em] text-foreground outline-none"
                >
                    {title}
                </h2>
                {description && (
                    <p className="mt-0.5 text-xs text-muted-foreground">
                        {description}
                    </p>
                )}
            </div>
            {badge && (
                <span className="hidden rounded-full bg-muted px-3 py-1 text-xs font-bold text-muted-foreground sm:block">
                    {badge}
                </span>
            )}
        </div>
    );
}

export function EditorActions({
    status,
    children,
}: {
    status: string;
    children: ReactNode;
}) {
    return (
        <footer
            data-editor-actions
            className="sticky bottom-3 z-20 flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-border bg-card/95 p-4 shadow-[0_8px_30px_rgba(0,29,78,0.12)] backdrop-blur"
        >
            <span className="text-xs font-semibold text-muted-foreground">
                {status}
            </span>
            <div className="flex flex-wrap gap-2">{children}</div>
        </footer>
    );
}
