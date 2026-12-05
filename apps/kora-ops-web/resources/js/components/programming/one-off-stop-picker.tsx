import { Check, ChevronDown, MapPin, Search, X } from 'lucide-react';
import { useRef, useState } from 'react';
import { ProgrammingInput as Input } from '@/components/programming/shared';
import { cn } from '@/lib/utils';
import type { StopOption } from './one-off-demo';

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
    const [open, setOpen] = useState(false);
    const [query, setQuery] = useState('');
    const [active, setActive] = useState(-1);
    const input = useRef<HTMLInputElement>(null);
    const listId = `${id}-options`;
    const words = searchKey(query.trim()).split(/\s+/);
    const matches = options.filter((option) => {
        const search = searchKey(
            [option.label, option.country, ...option.lines].join(' '),
        );

        return words.every((word) => search.includes(word));
    });
    const visible = matches.slice(0, 50);

    function close() {
        setOpen(false);
        setQuery('');
        setActive(-1);
    }

    function choose(option: StopOption) {
        onSelect(option.label);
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
                (visible.length === 1 ? visible[0] : undefined);

            if (option) {
                choose(option);
            }

            return;
        }

        if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') {
            return;
        }

        event.preventDefault();
        setOpen(true);

        if (visible.length === 0) {
            return;
        }

        const next =
            event.key === 'ArrowDown'
                ? (active + 1) % visible.length
                : active <= 0
                  ? visible.length - 1
                  : active - 1;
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
                    required
                    aria-autocomplete="list"
                    aria-expanded={open}
                    aria-controls={open ? listId : undefined}
                    aria-activedescendant={
                        open && active >= 0 ? `${listId}-${active}` : undefined
                    }
                    className="pr-16 pl-9 font-normal"
                    value={open ? query : value}
                    placeholder={value || 'Rechercher un point d’arrêt'}
                    onClick={() => {
                        if (!open) {
                            setOpen(true);
                        }
                    }}
                    onChange={(event) => {
                        setQuery(event.target.value);
                        setActive(-1);
                        setOpen(true);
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
                            aria-label="Effacer le point sélectionné"
                        >
                            <X size={15} />
                        </button>
                    )}
                    <button
                        type="button"
                        tabIndex={-1}
                        aria-label={
                            open
                                ? 'Fermer la liste des arrêts'
                                : 'Afficher la liste des arrêts'
                        }
                        onMouseDown={(event) => event.preventDefault()}
                        onClick={() => {
                            if (open) {
                                close();
                            } else {
                                input.current?.focus();
                                setOpen(true);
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
                <div className="absolute inset-x-0 top-full z-20 mt-1.5 overflow-hidden rounded-2xl border border-border bg-card text-foreground shadow-[0_8px_30px_rgba(0,29,78,0.12)]">
                    <div
                        role="listbox"
                        id={listId}
                        aria-label="Points d’arrêt disponibles"
                        className="max-h-56 overflow-y-auto p-1.5"
                    >
                        {visible.map((option, index) => (
                            <div
                                id={`${listId}-${index}`}
                                key={option.label}
                                role="option"
                                aria-selected={option.label === value}
                                className={cn(
                                    'flex cursor-pointer items-center gap-2.5 rounded-lg px-2.5 py-2',
                                    index === active
                                        ? 'bg-gold/15'
                                        : 'hover:bg-muted',
                                )}
                                onMouseDown={(event) => event.preventDefault()}
                                onClick={() => choose(option)}
                            >
                                <span className="grid size-8 shrink-0 place-items-center rounded-lg bg-muted text-kora dark:text-gold">
                                    <MapPin size={15} strokeWidth={1.65} />
                                </span>
                                <span className="min-w-0 flex-1">
                                    <span className="block text-xs font-bold break-words">
                                        {option.label}
                                    </span>
                                    <span className="block truncate text-xs text-muted-foreground">
                                        {[option.country, ...option.lines]
                                            .filter(Boolean)
                                            .join(' · ')}
                                    </span>
                                </span>
                                {option.label === value && (
                                    <Check
                                        className="size-4 shrink-0 text-emerald-600 dark:text-emerald-400"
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
                                ? 'Aucun arrêt trouvé. Essayez un autre nom ou code de ligne.'
                                : 'Aucun point disponible dans le catalogue pour ce champ.'}
                        </p>
                    )}
                    {matches.length > visible.length && (
                        <p className="border-t border-border px-3 py-2 text-xs text-muted-foreground">
                            Précisez la recherche pour afficher les autres
                            arrêts.
                        </p>
                    )}
                </div>
            )}
        </div>
    );
}
