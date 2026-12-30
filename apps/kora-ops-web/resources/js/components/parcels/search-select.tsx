import { Check, ChevronDown, Search } from 'lucide-react';
import { useEffect, useId, useMemo, useRef, useState } from 'react';
import { CORRIDOR_COUNTRIES } from '@/components/corridor-flags';
import { cn } from '@/lib/utils';

export type SearchSelectOption = {
    value: string;
    label: string;
    detail?: string | null;
    country?: string | null;
    codes?: string[];
};

type Props = {
    id: string;
    label: string;
    value: string;
    options: SearchSelectOption[];
    onChange: (value: string) => void;
    placeholder: string;
    emptyText: string;
    disabled?: boolean;
    invalid?: boolean;
    describedBy?: string;
};

const MAX_VISIBLE_CODES = 3;

function normalize(text: string): string {
    return text
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase();
}

export function CountryFlag({
    code,
    className,
}: {
    code?: string | null;
    className?: string;
}) {
    const Flag = CORRIDOR_COUNTRIES.find(
        (country) => country.code === code?.toUpperCase(),
    )?.flag;

    return Flag ? <Flag className={cn('size-4', className)} /> : null;
}

/** Single choice with search, for lists whose options need more than one line of text. */
export function SearchSelect({
    id,
    label,
    value,
    options,
    onChange,
    placeholder,
    emptyText,
    disabled = false,
    invalid = false,
    describedBy,
}: Props) {
    const [open, setOpen] = useState(false);
    const [query, setQuery] = useState('');
    const [activeIndex, setActiveIndex] = useState(0);
    const rootRef = useRef<HTMLDivElement>(null);
    const triggerRef = useRef<HTMLButtonElement>(null);
    const listRef = useRef<HTMLUListElement>(null);
    const listId = useId();

    const selected = options.find((option) => option.value === value);

    const results = useMemo(() => {
        const words = normalize(query).split(/\s+/).filter(Boolean);

        return options.filter((option) => {
            const text = normalize(
                [option.label, option.detail, ...(option.codes ?? [])].join(
                    ' ',
                ),
            );

            return words.every((word) => text.includes(word));
        });
    }, [options, query]);

    useEffect(() => {
        if (!open) {
            return;
        }

        const closeOutside = (event: PointerEvent) => {
            if (!rootRef.current?.contains(event.target as Node)) {
                setOpen(false);
            }
        };

        document.addEventListener('pointerdown', closeOutside);

        return () => document.removeEventListener('pointerdown', closeOutside);
    }, [open]);

    useEffect(() => {
        if (open) {
            listRef.current?.children[activeIndex]?.scrollIntoView({
                block: 'nearest',
            });
        }
    }, [activeIndex, open]);

    const show = () => {
        setQuery('');
        setActiveIndex(
            Math.max(
                0,
                options.findIndex((option) => option.value === value),
            ),
        );
        setOpen(true);
    };

    const close = () => {
        setOpen(false);
        triggerRef.current?.focus();
    };

    const choose = (option: SearchSelectOption | undefined) => {
        if (option) {
            onChange(option.value);
            close();
        }
    };

    const onKeyDown = (event: React.KeyboardEvent) => {
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            const step = event.key === 'ArrowDown' ? 1 : -1;
            setActiveIndex((index) =>
                Math.min(Math.max(index + step, 0), results.length - 1),
            );
        } else if (event.key === 'Enter') {
            event.preventDefault();
            choose(results[activeIndex]);
        } else if (event.key === 'Escape') {
            event.preventDefault();
            close();
        } else if (event.key === 'Tab') {
            setOpen(false);
        }
    };

    return (
        <div ref={rootRef} className="relative">
            <button
                ref={triggerRef}
                id={id}
                type="button"
                disabled={disabled}
                aria-haspopup="listbox"
                aria-expanded={open}
                aria-describedby={describedBy}
                onClick={() => (open ? close() : show())}
                aria-invalid={invalid}
                className="control flex w-full items-center gap-2.5 py-1.5 text-left disabled:cursor-not-allowed disabled:opacity-55"
            >
                {selected ? (
                    <>
                        <CountryFlag
                            code={selected.country}
                            className="size-5"
                        />
                        <span className="min-w-0 flex-1">
                            <span className="block truncate font-semibold">
                                {selected.label}
                            </span>
                            {selected.detail && (
                                <span className="block truncate text-[0.6875rem] font-normal text-muted-foreground">
                                    {selected.detail}
                                </span>
                            )}
                        </span>
                    </>
                ) : (
                    <span className="flex-1 truncate font-normal text-muted-foreground">
                        {placeholder}
                    </span>
                )}
                <ChevronDown
                    aria-hidden="true"
                    className={cn(
                        'size-4 shrink-0 text-muted-foreground transition-transform',
                        open && 'rotate-180',
                    )}
                />
            </button>

            {open && (
                <div className="absolute inset-x-0 top-full z-30 mt-1.5 overflow-hidden rounded-xl border border-border bg-popover text-popover-foreground shadow-[0_18px_44px_rgba(0,29,78,0.2)]">
                    <div className="flex items-center gap-2.5 border-b border-border px-3.5">
                        <Search
                            aria-hidden="true"
                            className="size-4 shrink-0 text-muted-foreground"
                        />
                        <input
                            autoFocus
                            role="combobox"
                            aria-label={`Rechercher : ${label}`}
                            aria-expanded="true"
                            aria-controls={listId}
                            aria-activedescendant={
                                results[activeIndex]
                                    ? `${listId}-${activeIndex}`
                                    : undefined
                            }
                            value={query}
                            onChange={(event) => {
                                setQuery(event.target.value);
                                setActiveIndex(0);
                            }}
                            onKeyDown={onKeyDown}
                            placeholder="Rechercher"
                            className="h-11 w-full bg-transparent text-sm outline-none placeholder:text-muted-foreground"
                        />
                    </div>

                    <ul
                        ref={listRef}
                        id={listId}
                        role="listbox"
                        aria-label={label}
                        className="max-h-60 overflow-y-auto overscroll-contain p-1.5"
                    >
                        {results.map((option, index) => {
                            const codes = option.codes ?? [];
                            const isSelected = option.value === value;

                            return (
                                <li
                                    key={option.value}
                                    id={`${listId}-${index}`}
                                    role="option"
                                    aria-selected={isSelected}
                                    onPointerMove={() => setActiveIndex(index)}
                                    onClick={() => choose(option)}
                                    className={cn(
                                        'flex cursor-pointer items-center gap-3 rounded-lg px-2.5 py-2',
                                        index === activeIndex && 'bg-muted',
                                    )}
                                >
                                    <CountryFlag
                                        code={option.country}
                                        className="size-5"
                                    />
                                    <span className="min-w-0 flex-1">
                                        <span className="block truncate text-sm font-semibold">
                                            {option.label}
                                        </span>
                                        {option.detail && (
                                            <span className="block truncate text-xs text-muted-foreground">
                                                {option.detail}
                                            </span>
                                        )}
                                    </span>
                                    {codes.length > 0 && (
                                        <span className="max-w-40 truncate font-mono text-xs text-muted-foreground">
                                            {codes
                                                .slice(0, MAX_VISIBLE_CODES)
                                                .join(', ')}
                                            {codes.length > MAX_VISIBLE_CODES &&
                                                ` +${codes.length - MAX_VISIBLE_CODES}`}
                                        </span>
                                    )}
                                    <Check
                                        aria-hidden="true"
                                        className={cn(
                                            'size-4 shrink-0 text-digital',
                                            !isSelected && 'invisible',
                                        )}
                                    />
                                </li>
                            );
                        })}
                    </ul>
                    {results.length === 0 && (
                        <p
                            role="status"
                            className="px-4 pb-4 text-sm text-muted-foreground"
                        >
                            {query ? 'Aucun résultat.' : emptyText}
                        </p>
                    )}
                </div>
            )}
        </div>
    );
}
