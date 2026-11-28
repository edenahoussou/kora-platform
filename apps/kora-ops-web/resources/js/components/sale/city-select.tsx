import { Check, ChevronDown, Search } from 'lucide-react';
import { useId, useRef, useState } from 'react';
import type { KeyboardEvent } from 'react';
import { cn } from '@/lib/utils';
import type { SaleCity } from './sale-types';

type Props = {
    labelledBy: string;
    cities: SaleCity[];
    value: string | null;
    disabled: boolean;
    onChange: (value: string | null) => void;
};

const allCitiesLabel = 'Toutes les villes';

function normalizeCity(value: string) {
    return value
        .normalize('NFD')
        .replace(/\p{M}/gu, '')
        .toLocaleLowerCase('fr')
        .trim();
}

export function CitySelect({
    labelledBy,
    cities,
    value,
    disabled,
    onChange,
}: Props) {
    const listId = useId();
    const trigger = useRef<HTMLButtonElement>(null);
    const [open, setOpen] = useState(false);
    const [query, setQuery] = useState('');
    const [activeIndex, setActiveIndex] = useState(-1);
    const expanded = open && !disabled;
    const search = normalizeCity(query);
    const options = [
        { label: allCitiesLabel, value: null },
        ...cities.map(({ city }) => ({ label: city, value: city })),
    ].filter((option) => normalizeCity(option.label).includes(search));

    const close = () => {
        setOpen(false);
        setQuery('');
        setActiveIndex(-1);
    };

    const select = (city: string | null) => {
        close();
        onChange(city);
        trigger.current?.focus();
    };

    const handleSearchKey = (event: KeyboardEvent<HTMLInputElement>) => {
        if (event.nativeEvent.isComposing) {
            return;
        }

        if (event.key === 'Escape') {
            event.preventDefault();
            close();
            trigger.current?.focus();
        }

        if (event.key === 'Enter') {
            event.preventDefault();

            const option = options[Math.max(0, activeIndex)];

            if (option) {
                select(option.value);
            }
        }

        if (
            (event.key === 'ArrowDown' || event.key === 'ArrowUp') &&
            options.length > 0
        ) {
            event.preventDefault();

            const next =
                event.key === 'ArrowDown'
                    ? Math.min(activeIndex + 1, options.length - 1)
                    : activeIndex <= 0
                      ? options.length - 1
                      : activeIndex - 1;

            setActiveIndex(next);
            document
                .getElementById(`${listId}-${next}`)
                ?.scrollIntoView({ block: 'nearest' });
        }
    };

    return (
        <div
            className="relative min-w-0"
            onBlur={(event) => {
                if (!event.currentTarget.contains(event.relatedTarget)) {
                    close();
                }
            }}
        >
            <button
                ref={trigger}
                id={`${listId}-trigger`}
                type="button"
                disabled={disabled}
                aria-labelledby={`${labelledBy} ${listId}-trigger`}
                aria-haspopup="listbox"
                aria-expanded={expanded}
                onClick={() => (expanded ? close() : setOpen(true))}
                onKeyDown={(event) => {
                    if (event.key === 'ArrowDown' && !expanded) {
                        event.preventDefault();
                        setOpen(true);
                    }
                }}
                className="flex h-12 w-full cursor-pointer items-center justify-between gap-2 rounded-[0.8rem] border border-white/15 bg-white/10 px-3 text-left text-xs font-bold text-white outline-none focus-visible:border-gold focus-visible:ring-2 focus-visible:ring-gold/30 disabled:cursor-not-allowed disabled:opacity-70"
            >
                <span className="truncate">{value ?? allCitiesLabel}</span>
                <ChevronDown aria-hidden="true" className="size-4 shrink-0" />
            </button>
            {expanded && (
                <div className="absolute inset-x-0 top-full z-20 mt-1 min-w-0 overflow-hidden rounded-xl border border-border bg-popover text-popover-foreground shadow-lg">
                    <div className="flex items-center gap-2 border-b border-border px-3">
                        <Search
                            aria-hidden="true"
                            className="size-4 shrink-0 text-muted-foreground"
                        />
                        <input
                            ref={(input) => {
                                input?.focus();
                            }}
                            type="text"
                            role="combobox"
                            aria-labelledby={labelledBy}
                            aria-expanded="true"
                            aria-controls={listId}
                            aria-autocomplete="list"
                            aria-activedescendant={
                                activeIndex >= 0 && activeIndex < options.length
                                    ? `${listId}-${activeIndex}`
                                    : undefined
                            }
                            autoComplete="off"
                            value={query}
                            onChange={(event) => {
                                setQuery(event.target.value);
                                setActiveIndex(-1);
                            }}
                            onKeyDown={handleSearchKey}
                            placeholder="Rechercher une ville…"
                            className="h-10 min-w-0 flex-1 border-0 bg-transparent text-xs text-popover-foreground outline-none placeholder:text-muted-foreground"
                        />
                    </div>
                    <ul
                        id={listId}
                        role="listbox"
                        aria-labelledby={labelledBy}
                        className="max-h-48 overflow-y-auto p-1"
                    >
                        {options.map((option, index) => (
                            <li
                                key={option.value ?? ''}
                                id={`${listId}-${index}`}
                                role="option"
                                aria-selected={option.value === value}
                                className={cn(
                                    'flex cursor-pointer items-center justify-between gap-2 rounded-md px-2 py-2 text-xs hover:bg-accent hover:text-accent-foreground',
                                    index === activeIndex &&
                                        'bg-accent text-accent-foreground',
                                )}
                                onMouseDown={(event) => event.preventDefault()}
                                onClick={() => select(option.value)}
                            >
                                <span>{option.label}</span>
                                {option.value === value && (
                                    <Check
                                        aria-hidden="true"
                                        className="size-4 shrink-0"
                                    />
                                )}
                            </li>
                        ))}
                    </ul>
                    {options.length === 0 && (
                        <p
                            role="status"
                            className="px-3 pb-3 text-xs text-muted-foreground"
                        >
                            Aucune ville trouvée.
                        </p>
                    )}
                </div>
            )}
        </div>
    );
}
