import { Check, ChevronDown, MapPin, Search, X } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useRef, useState } from 'react';
import { ProgrammingInput as Input } from '@/components/programming/shared';
import { cn } from '@/lib/utils';
import type { StopOption } from './one-off';

type SearchOption = {
    value: string;
    label: string;
    detail?: string;
    disabled?: boolean;
};

function searchKey(text: string) {
    return text
        .normalize('NFD')
        .replace(/\p{Diacritic}/gu, '')
        .toLocaleLowerCase('fr');
}

export function OneOffStopPicker({
    id,
    value,
    options,
    onSelect,
}: {
    id: string;
    value: string;
    options: StopOption[];
    onSelect: (value: string) => void;
}) {
    return (
        <OneOffSearchPicker
            id={id}
            value={value}
            onSelect={onSelect}
            required
            options={options.map((option) => ({
                value: option.label,
                label: option.label,
                detail: [option.city, option.country, ...option.lines]
                    .filter(Boolean)
                    .join(' · '),
            }))}
            placeholder="Rechercher un point d’arrêt"
            listLabel="Points d’arrêt disponibles"
            icon={MapPin}
        />
    );
}

export function OneOffSearchPicker({
    id,
    value,
    options,
    onSelect,
    placeholder,
    listLabel,
    icon: Icon,
    required,
}: {
    id: string;
    value: string;
    options: SearchOption[];
    onSelect: (value: string) => void;
    placeholder: string;
    listLabel: string;
    icon: LucideIcon;
    required?: boolean;
}) {
    const [open, setOpen] = useState(false);
    const [openAbove, setOpenAbove] = useState(false);
    const [query, setQuery] = useState('');
    const [active, setActive] = useState(-1);
    const input = useRef<HTMLInputElement>(null);
    const listId = `${id}-options`;
    const words = searchKey(query.trim()).split(/\s+/);
    const matches = options.filter((option) => {
        const search = searchKey([option.label, option.detail].join(' '));

        return words.every((word) => search.includes(word));
    });
    const visible = matches.slice(0, 50);
    const selectedLabel = options.find(
        (option) => option.value === value,
    )?.label;
    const enabled = visible.flatMap((option, index) =>
        option.disabled ? [] : [index],
    );

    function openList() {
        if (open) {
            return;
        }

        if (input.current) {
            const rect = input.current.getBoundingClientRect();
            const footer = input.current
                .closest('[data-one-off-editor]')
                ?.querySelector('[data-editor-actions]');
            const bottom = Math.min(
                window.innerHeight,
                footer?.getBoundingClientRect().top ?? window.innerHeight,
            );
            const roomBelow = bottom - rect.bottom;

            setOpenAbove(roomBelow < 236 && rect.top > roomBelow);
        }

        setOpen(true);
    }

    function close() {
        setOpen(false);
        setQuery('');
        setActive(-1);
    }

    function choose(option: SearchOption) {
        if (option.disabled) {
            return;
        }

        onSelect(option.value);
        close();
    }

    function keyDown(event: React.KeyboardEvent<HTMLInputElement>) {
        if (event.key === 'Escape' && open) {
            event.preventDefault();
            close();

            return;
        }

        if (event.key === 'Enter' && open) {
            event.preventDefault();
            const option =
                visible[active] ??
                (enabled.length === 1 ? visible[enabled[0]] : undefined);

            if (option) {
                choose(option);
            }

            return;
        }

        if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') {
            return;
        }

        event.preventDefault();
        openList();

        if (enabled.length === 0) {
            return;
        }

        const position = enabled.indexOf(active);
        const next =
            event.key === 'ArrowDown'
                ? enabled[(position + 1) % enabled.length]
                : enabled[position <= 0 ? enabled.length - 1 : position - 1];
        setActive(next);
        requestAnimationFrame(() =>
            document
                .getElementById(`${listId}-${next}`)
                ?.scrollIntoView({ block: 'nearest' }),
        );
    }

    return (
        <div className="relative min-w-0">
            <div className="relative">
                <Search
                    aria-hidden="true"
                    className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                    strokeWidth={1.65}
                />
                <Input
                    ref={input}
                    id={id}
                    role="combobox"
                    type="text"
                    autoComplete="off"
                    required={required}
                    aria-autocomplete="list"
                    aria-expanded={open}
                    aria-controls={open ? listId : undefined}
                    aria-activedescendant={
                        open && active >= 0 ? `${listId}-${active}` : undefined
                    }
                    className="pr-16 pl-9 font-normal"
                    value={open ? query : (selectedLabel ?? '')}
                    placeholder={selectedLabel ?? placeholder}
                    onClick={() => {
                        if (!open) {
                            openList();
                        }
                    }}
                    onChange={(event) => {
                        setQuery(event.target.value);
                        setActive(-1);
                        openList();
                    }}
                    onBlur={close}
                    onKeyDown={keyDown}
                />
                <div className="absolute inset-y-0 right-1.5 flex items-center gap-0.5">
                    {value && (
                        <button
                            type="button"
                            onMouseDown={(event) => event.preventDefault()}
                            onClick={() => {
                                onSelect('');
                                close();
                                input.current?.focus();
                            }}
                            className="grid size-7 place-items-center rounded-md text-muted-foreground hover:bg-gold/15 hover:text-foreground"
                            aria-label={`Effacer la sélection · ${listLabel}`}
                        >
                            <X size={15} />
                        </button>
                    )}
                    <button
                        type="button"
                        tabIndex={-1}
                        aria-label={
                            open
                                ? `Fermer · ${listLabel}`
                                : `Ouvrir · ${listLabel}`
                        }
                        onMouseDown={(event) => event.preventDefault()}
                        onClick={() => {
                            if (open) {
                                close();
                            } else {
                                input.current?.focus();
                                openList();
                            }
                        }}
                        className="grid size-7 place-items-center rounded-md text-muted-foreground hover:bg-gold/15 hover:text-foreground"
                    >
                        <ChevronDown
                            size={14}
                            className={cn(open && 'rotate-180')}
                        />
                    </button>
                </div>
            </div>
            {open && (
                <div
                    className={cn(
                        'one-off-pop absolute inset-x-0 z-20 overflow-hidden rounded-2xl border border-border bg-card text-foreground shadow-[0_8px_30px_rgba(0,29,78,0.12)]',
                        openAbove ? 'bottom-full mb-1.5' : 'top-full mt-1.5',
                    )}
                >
                    <div
                        role="listbox"
                        id={listId}
                        aria-label={listLabel}
                        className="max-h-56 overflow-y-auto p-1.5"
                    >
                        {visible.map((option, index) => (
                            <div
                                id={`${listId}-${index}`}
                                key={option.value}
                                role="option"
                                aria-selected={option.value === value}
                                aria-disabled={option.disabled || undefined}
                                className={cn(
                                    'flex cursor-pointer items-center gap-2.5 rounded-lg px-2.5 py-2',
                                    option.disabled
                                        ? 'cursor-not-allowed opacity-65'
                                        : index === active
                                          ? 'bg-gold/15'
                                          : 'hover:bg-muted',
                                )}
                                onMouseDown={(event) => event.preventDefault()}
                                onClick={() => choose(option)}
                            >
                                <span className="grid size-8 shrink-0 place-items-center rounded-lg bg-muted text-kora dark:text-gold">
                                    <Icon size={15} strokeWidth={1.65} />
                                </span>
                                <span className="min-w-0 flex-1">
                                    <span className="block text-xs font-bold break-words">
                                        {option.label}
                                    </span>
                                    <span className="block truncate text-xs text-muted-foreground">
                                        {option.detail}
                                    </span>
                                </span>
                                {option.value === value && (
                                    <Check
                                        className="one-off-pop size-4 shrink-0 text-emerald-600 dark:text-emerald-400"
                                        aria-hidden="true"
                                    />
                                )}
                            </div>
                        ))}
                    </div>
                    {visible.length === 0 && (
                        <p
                            role="status"
                            className="px-3 pb-3 text-sm text-muted-foreground"
                        >
                            {options.length
                                ? 'Aucun résultat. Essayez un autre terme.'
                                : 'Aucun résultat disponible pour ce champ.'}
                        </p>
                    )}
                    {matches.length > visible.length && (
                        <p className="border-t border-border px-3 py-2 text-xs text-muted-foreground">
                            Précisez la recherche pour afficher les autres
                            résultats.
                        </p>
                    )}
                </div>
            )}
        </div>
    );
}
