import { useState } from 'react';
import { formatFcfa, formatFcfaShort } from '@/components/parcel-guichet/api';
import { Mi } from '@/components/parcel-guichet/material-icon';
import type {
    HubItem,
    OutOfGaugeCatalogueItem,
    OutOfGaugeSelection,
} from '@/components/parcel-guichet/types';

const GROUPS = [
    { id: 'all', label: 'Tous' },
    {
        id: 'vehicles',
        label: 'Deux-roues',
        families: ['cycles', 'motos'],
        icon: 'two_wheeler',
    },
    {
        id: 'bags',
        label: 'Sacs et ballots',
        families: ['marchandises'],
        icon: 'inventory_2',
    },
    {
        id: 'appliances',
        label: 'Électroménager & TV',
        families: ['électroménager'],
        icon: 'kitchen',
    },
    {
        id: 'furniture',
        label: 'Mobilier & Matelas',
        families: ['mobilier'],
        icon: 'chair',
    },
    { id: 'other', label: 'Sur-mesure', families: [], icon: 'construction' },
];

function groupFor(item: OutOfGaugeCatalogueItem) {
    return (
        GROUPS.find((group) =>
            group.families?.includes(item.family.toLocaleLowerCase('fr')),
        ) ?? GROUPS[5]
    );
}

export function OutOfGaugeCatalogue({
    items,
    selected,
    pricingZone,
    version,
    onChange,
}: {
    items: OutOfGaugeCatalogueItem[];
    selected: OutOfGaugeSelection[];
    pricingZone: HubItem['pricing_zone'];
    version: number | null;
    onChange: (items: OutOfGaugeSelection[]) => void;
}) {
    const [search, setSearch] = useState('');
    const [group, setGroup] = useState('all');
    const query = search.trim().toLocaleLowerCase('fr');
    const getPrice = (item: OutOfGaugeCatalogueItem) =>
        pricingZone == null ? null : item.prices[pricingZone];
    const filtered = items.filter(
        (item) =>
            (group === 'all' || groupFor(item).id === group) &&
            (item.label.toLocaleLowerCase('fr').includes(query) ||
                item.code.toLowerCase().includes(query)),
    );
    const lot = selected.flatMap((line) => {
        const item = items.find((entry) => entry.code === line.code);

        return item ? [{ line, item }] : [];
    });

    const remove = (code: string) =>
        onChange(selected.filter((line) => line.code !== code));
    const update = (code: string, patch: Partial<OutOfGaugeSelection>) =>
        onChange(
            selected.map((line) =>
                line.code === code ? { ...line, ...patch } : line,
            ),
        );

    return (
        <div className="mb-6 space-y-4 rounded-xl border-2 border-gold/40 bg-gold/5 p-4">
            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border/60 pb-3">
                <div className="flex items-center gap-2">
                    <Mi name="inventory_2" className="text-xl text-digital" />
                    <div>
                        <h3 className="text-[14px] font-bold text-foreground">
                            Catalogue International &amp; National
                            {version !== null && ` V${version}`} ({items.length}{' '}
                            articles répertoriés)
                        </h3>
                        <p className="text-[12px] text-muted-foreground">
                            Prix par pièce calculé pour{' '}
                            <strong className="text-foreground">
                                {pricingZone === 'national'
                                    ? 'National (même pays)'
                                    : pricingZone
                                      ? `Zone ${pricingZone}`
                                      : 'Aucune zone tarifaire'}
                            </strong>
                        </p>
                    </div>
                </div>
                <span className="rounded bg-gold px-2.5 py-1 text-[11px] font-bold text-kora">
                    {selected.reduce((total, line) => total + line.quantity, 0)}{' '}
                    pièce(s) sélectionnée(s)
                </span>
            </div>

            <div className="flex flex-wrap items-center justify-between gap-2">
                <div
                    className="flex flex-wrap items-center gap-1.5"
                    role="group"
                    aria-label="Familles du catalogue"
                >
                    {GROUPS.map((tab) => (
                        <button
                            key={tab.id}
                            aria-pressed={group === tab.id}
                            className={`rounded-lg px-2.5 py-1 text-[11px] font-semibold transition-all ${group === tab.id ? 'bg-kora text-white shadow-sm' : 'border border-border bg-card text-muted-foreground hover:text-foreground'}`}
                            onClick={() => setGroup(tab.id)}
                            type="button"
                        >
                            {tab.label}
                        </button>
                    ))}
                </div>
                <div className="relative min-w-44">
                    <Mi
                        name="search"
                        className="absolute top-1/2 left-2.5 -translate-y-1/2 text-sm text-muted-foreground"
                    />
                    <input
                        aria-label="Filtrer les articles"
                        className="w-full rounded-lg border border-border bg-card py-1 pr-2.5 pl-8 text-[12px] text-foreground placeholder:text-muted-foreground focus:border-digital focus:outline-none"
                        onChange={(event) => setSearch(event.target.value)}
                        placeholder="Filtrer article..."
                        type="search"
                        value={search}
                    />
                </div>
            </div>

            {filtered.length === 0 ? (
                <p className="rounded-lg border border-dashed border-border bg-card p-3 text-[12px] text-muted-foreground">
                    {items.length === 0
                        ? 'Aucun article tarifé dans la grille active.'
                        : 'Aucun article ne correspond à cette recherche.'}
                </p>
            ) : (
                <div className="grid max-h-72 grid-cols-1 gap-2.5 overflow-y-auto pr-1 sm:grid-cols-2 lg:grid-cols-3">
                    {filtered.map((item) => {
                        const line = selected.find(
                            (entry) => entry.code === item.code,
                        );
                        const price = getPrice(item);

                        return (
                            <div
                                key={item.code}
                                className={`flex flex-col justify-between rounded-lg border p-3 transition-all ${line ? 'border-2 border-kora bg-card shadow-sm' : 'border-border bg-card hover:border-border/80'}`}
                            >
                                <div>
                                    <div className="flex items-start justify-between gap-2">
                                        <div className="flex items-center gap-1.5">
                                            <Mi
                                                name={
                                                    groupFor(item).icon ??
                                                    'inventory_2'
                                                }
                                                className="text-lg text-digital"
                                            />
                                            <span className="text-[12px] font-bold text-foreground">
                                                {item.label}
                                            </span>
                                        </div>
                                        <span className="shrink-0 rounded bg-muted px-1.5 py-0.5 text-[11px] font-extrabold text-foreground tabular-nums">
                                            {price === null
                                                ? 'Sur devis'
                                                : formatFcfaShort(price)}
                                        </span>
                                    </div>
                                    {item.handling_label ? (
                                        <p className="mt-1 line-clamp-2 text-[11px] text-muted-foreground">
                                            {item.handling_label}
                                        </p>
                                    ) : null}
                                </div>

                                <div className="mt-3 flex items-center justify-between border-t border-border/40 pt-2">
                                    <span className="font-mono text-[10px] text-muted-foreground">
                                        {item.code}
                                    </span>
                                    {line ? (
                                        <div className="flex items-center gap-2">
                                            <button
                                                aria-label={`Diminuer la quantité de ${item.label}`}
                                                className="flex h-6 w-6 items-center justify-center rounded bg-muted text-foreground"
                                                onClick={() =>
                                                    line.quantity === 1
                                                        ? remove(item.code)
                                                        : update(item.code, {
                                                              quantity:
                                                                  line.quantity -
                                                                  1,
                                                          })
                                                }
                                                type="button"
                                            >
                                                -
                                            </button>
                                            <span className="min-w-4 text-center text-[12px] font-bold text-foreground">
                                                {line.quantity}
                                            </span>
                                            <button
                                                aria-label={`Augmenter la quantité de ${item.label}`}
                                                className="flex h-6 w-6 items-center justify-center rounded bg-muted text-foreground disabled:opacity-50"
                                                disabled={
                                                    price === null ||
                                                    line.quantity >= 99
                                                }
                                                onClick={() =>
                                                    update(item.code, {
                                                        quantity:
                                                            line.quantity + 1,
                                                    })
                                                }
                                                type="button"
                                            >
                                                +
                                            </button>
                                        </div>
                                    ) : (
                                        <button
                                            className="rounded bg-muted px-2.5 py-1 text-[11px] font-bold text-foreground hover:bg-gold hover:text-kora disabled:opacity-50"
                                            disabled={
                                                price === null ||
                                                selected.length >= 20
                                            }
                                            onClick={() =>
                                                onChange([
                                                    ...selected,
                                                    {
                                                        code: item.code,
                                                        quantity: 1,
                                                    },
                                                ])
                                            }
                                            type="button"
                                        >
                                            {price === null
                                                ? 'Devis dédié requis'
                                                : '+ Ajouter'}
                                        </button>
                                    )}
                                </div>
                            </div>
                        );
                    })}
                </div>
            )}

            {selected.length > 0 && (
                <div className="rounded-lg border border-border bg-card p-3">
                    <span className="text-[12px] font-bold text-foreground">
                        Lot sélectionné pour l&apos;expédition :
                    </span>
                    <div className="mt-2 flex flex-wrap gap-2">
                        {selected.map((line) => {
                            const item = items.find(
                                (entry) => entry.code === line.code,
                            );
                            const price = item ? getPrice(item) : null;

                            return (
                                <span
                                    key={line.code}
                                    className="inline-flex items-center gap-1.5 rounded-full border border-kora/20 bg-kora/5 px-3 py-1 text-[12px] font-semibold text-kora dark:text-foreground"
                                >
                                    <strong>{line.quantity}×</strong>{' '}
                                    {item?.label ?? line.code} (
                                    {price === null
                                        ? 'Devis dédié requis'
                                        : formatFcfa(price * line.quantity)}
                                    )
                                    <button
                                        aria-label={`Supprimer ${item?.label ?? line.code}`}
                                        className="ml-1 text-muted-foreground hover:text-destructive"
                                        onClick={() => remove(line.code)}
                                        type="button"
                                    >
                                        ×
                                    </button>
                                </span>
                            );
                        })}
                    </div>
                </div>
            )}

            {lot.map(
                ({ line, item }) =>
                    (item.requires_registration_number ||
                        item.requires_fuel_drained) && (
                        <div
                            key={item.code}
                            className="rounded-lg border-2 border-amber-500/40 bg-amber-500/10 p-3.5"
                        >
                            <div className="flex items-center gap-2 text-amber-700 dark:text-amber-300">
                                <Mi name="two_wheeler" className="text-xl" />
                                <span className="text-[13px] font-bold">
                                    Contrôles de prise en charge · {item.label}
                                </span>
                            </div>
                            <div className="mt-2.5 grid grid-cols-1 gap-3 sm:grid-cols-2">
                                {item.requires_registration_number && (
                                    <div>
                                        <label
                                            htmlFor={`oog-registration-${item.code}`}
                                            className="mb-1 block text-[11px] font-bold text-foreground"
                                        >
                                            <Mi name="badge" className="mr-1" />{' '}
                                            N° carte grise ou certificat{' '}
                                            <span className="text-destructive">
                                                *
                                            </span>
                                        </label>
                                        <input
                                            id={`oog-registration-${item.code}`}
                                            className="w-full rounded border border-border bg-card px-2.5 py-1.5 text-[13px] font-semibold text-foreground focus:outline-none"
                                            onChange={(event) =>
                                                update(item.code, {
                                                    registration_number:
                                                        event.target.value,
                                                })
                                            }
                                            maxLength={80}
                                            required
                                            placeholder="Ex. BJ-2024-CG-99120"
                                            type="text"
                                            value={
                                                line.registration_number ?? ''
                                            }
                                        />
                                    </div>
                                )}
                                {item.requires_fuel_drained && (
                                    <label className="flex cursor-pointer items-center gap-2 text-[12px] font-bold text-foreground">
                                        <input
                                            checked={line.fuel_drained === true}
                                            className="h-4 w-4 rounded border-border focus:ring-digital"
                                            onChange={(event) =>
                                                update(item.code, {
                                                    fuel_drained:
                                                        event.target.checked,
                                                })
                                            }
                                            required
                                            type="checkbox"
                                        />
                                        <Mi name="local_gas_station" />{' '}
                                        Réservoir vidangé au dépôt{' '}
                                        <span className="text-destructive">
                                            *
                                        </span>
                                    </label>
                                )}
                            </div>
                        </div>
                    ),
            )}

            {lot.map(
                ({ item }) =>
                    item.handling_label && (
                        <div
                            key={item.code}
                            className="flex items-center gap-2 rounded-lg border border-digital/30 bg-digital/10 p-2.5 text-[12px] text-digital"
                        >
                            <Mi name="vertical_align_top" className="text-lg" />
                            <span>
                                <strong>{item.label} :</strong>{' '}
                                {item.handling_label}
                            </span>
                        </div>
                    ),
            )}
        </div>
    );
}
