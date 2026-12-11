import PhoneInput from 'react-phone-number-input';
import phoneLabels from 'react-phone-number-input/locale/fr.json';
import { Mi } from '@/components/parcel-mock/material-icon';
import {
    DIMENSIONS,
    formatFcfa,
    PICKUP_POINTS,
    RECENT_CLIENTS,
    WEIGHT_PRESETS,
} from '@/components/parcel-mock/mock-data';
import type {
    MockDeparture,
    MockDestination,
    MockQuote,
    ParcelNature,
} from '@/components/parcel-mock/mock-data';

export type DetailsState = {
    senderName: string;
    senderPhone: string;
    senderNotify: boolean;
    recipientName: string;
    recipientPhone: string;
    pickupPoint: number;
    recipientNotify: boolean;
    weight: number;
    dimension: number;
    nature: ParcelNature;
    declaredValue: number;
    securityOk: boolean;
};

type ScreenDetailsProps = {
    details: DetailsState;
    onChange: (next: DetailsState) => void;
    destination: MockDestination;
    departure: MockDeparture | null;
    freeDeposit: boolean;
    quote: MockQuote;
    onBack: () => void;
    onContinue: () => void;
};

const NATURE_TILES: {
    key: ParcelNature;
    label: string;
    hint: string;
    icon: string;
    iconClass: string;
}[] = [
    {
        key: 'standard',
        label: 'Standard',
        hint: 'Marchandises générales',
        icon: 'package_2',
        iconClass: 'text-kora',
    },
    {
        key: 'fragile',
        label: 'Fragile',
        hint: 'Verre / Électronique · Manutention soignée',
        icon: 'wine_bar',
        iconClass: 'text-pg-warn',
    },
    {
        key: 'perissable',
        label: 'Périssable',
        hint: 'Vivres fraîches · Priorité soute',
        icon: 'eco',
        iconClass: 'text-pg-ok',
    },
    {
        key: 'valeur',
        label: 'Valeur Déclarée',
        hint: 'Assurance perte/avarie',
        icon: 'verified_user',
        iconClass: 'text-digital',
    },
];

export function ScreenDetails({
    details,
    onChange,
    destination,
    departure,
    freeDeposit,
    quote,
    onBack,
    onContinue,
}: ScreenDetailsProps) {
    const pickupPoints = PICKUP_POINTS[destination.id] ?? [];
    const cargoTotal = departure?.totalKg ?? 200;
    const cargoRemaining = departure?.remainingKg ?? cargoTotal;
    const cargoAfter = Math.max(cargoRemaining - details.weight, 0);
    const cargoPct = Math.min(
        100,
        Math.round((details.weight / cargoTotal) * 100),
    );
    const insurance =
        details.declaredValue > 0
            ? Math.round(details.declaredValue * 0.015)
            : 0;

    const set = (patch: Partial<DetailsState>) =>
        onChange({ ...details, ...patch });

    return (
        <>
            <div className="w-full flex-1 py-6">
                <div className="grid grid-cols-1 items-start gap-5 lg:grid-cols-12">
                    <div className="flex flex-col gap-5 lg:col-span-8">
                        <section className="rounded-xl border border-pg-line bg-white p-6">
                            <div className="mb-4 flex flex-wrap items-center justify-between gap-2 border-b border-pg-line pb-3">
                                <div className="flex items-center gap-2.5">
                                    <span className="flex h-7 w-7 items-center justify-center rounded-lg bg-kora text-[13px] font-semibold text-white">
                                        1
                                    </span>
                                    <h2 className="text-[18px] leading-[24px] font-semibold text-kora">
                                        1 · Expéditeur (Déposant)
                                    </h2>
                                </div>
                                <span className="text-[12px] text-pg-ink">
                                    Raccourci :{' '}
                                    <kbd className="rounded border border-pg-line bg-pg-mid px-1.5 py-0.5 text-[11px] font-bold text-kora">
                                        F2
                                    </kbd>
                                </span>
                            </div>
                            <div className="mb-4">
                                <label
                                    className="mb-1.5 block text-[13px] leading-[18px] font-semibold text-kora"
                                    htmlFor="client-search"
                                >
                                    Recherche rapide client habituel ou compte
                                    B2B
                                </label>
                                <div className="relative">
                                    <Mi
                                        name="search"
                                        className="absolute top-1/2 left-3 -translate-y-1/2 text-xl text-pg-ink"
                                    />
                                    <input
                                        className="w-full rounded-lg border border-pg-line bg-pg-bright py-2.5 pr-4 pl-10 text-[14px] text-graphite placeholder:text-pg-ink focus:border-digital focus:ring-2 focus:ring-digital focus:outline-none"
                                        id="client-search"
                                        placeholder="Rechercher client habituel ou compte B2B..."
                                        type="text"
                                    />
                                </div>
                                <div className="mt-2.5 flex flex-wrap items-center gap-2">
                                    <span className="text-[12px] text-pg-ink">
                                        Comptes récents :
                                    </span>
                                    {RECENT_CLIENTS.map((client) => (
                                        <button
                                            key={client.name}
                                            className="rounded-full border border-pg-line bg-pg-low px-3 py-1 text-[11px] font-bold text-kora transition-colors hover:bg-pg-mid"
                                            onClick={() =>
                                                set({
                                                    senderName: client.name,
                                                    senderPhone: client.phone,
                                                })
                                            }
                                            type="button"
                                        >
                                            {client.name}
                                        </button>
                                    ))}
                                </div>
                            </div>
                            <div className="mb-4 grid grid-cols-1 gap-4 md:grid-cols-2">
                                <div>
                                    <label
                                        className="mb-1.5 block text-[13px] leading-[18px] font-semibold text-kora"
                                        htmlFor="sender-name"
                                    >
                                        Nom &amp; Prénoms
                                    </label>
                                    <input
                                        className="w-full rounded-lg border border-pg-line bg-white px-3.5 py-2.5 text-[14px] font-semibold text-graphite focus:border-digital focus:ring-2 focus:ring-digital focus:outline-none"
                                        id="sender-name"
                                        onChange={(e) =>
                                            set({
                                                senderName: e.target.value,
                                            })
                                        }
                                        type="text"
                                        value={details.senderName}
                                    />
                                </div>
                                <div>
                                    <label
                                        className="mb-1.5 block text-[13px] leading-[18px] font-semibold text-kora"
                                        htmlFor="sender-phone"
                                    >
                                        Téléphone
                                    </label>
                                    <PhoneInput
                                        id="sender-phone"
                                        className="phone-field-control control min-h-11 w-full rounded-lg border border-pg-line bg-white text-[14px] font-semibold text-graphite"
                                        defaultCountry="BJ"
                                        international
                                        labels={phoneLabels}
                                        value={details.senderPhone || undefined}
                                        onChange={(value) =>
                                            set({ senderPhone: value ?? '' })
                                        }
                                        numberInputProps={{
                                            placeholder: '+229 01 97 00 00 00',
                                            autoComplete: 'tel',
                                        }}
                                    />
                                </div>
                            </div>
                            <label className="inline-flex cursor-pointer items-center gap-2.5 select-none">
                                <input
                                    checked={details.senderNotify}
                                    className="h-4 w-4 rounded border-pg-line text-kora focus:ring-digital"
                                    onChange={(e) =>
                                        set({
                                            senderNotify: e.target.checked,
                                        })
                                    }
                                    type="checkbox"
                                />
                                <span className="text-[14px] text-graphite">
                                    Envoyer confirmation de dépôt par SMS &amp;
                                    WhatsApp
                                </span>
                            </label>
                        </section>

                        <section className="rounded-xl border border-pg-line bg-white p-6">
                            <div className="mb-4 flex flex-wrap items-center justify-between gap-2 border-b border-pg-line pb-3">
                                <div className="flex items-center gap-2.5">
                                    <span className="flex h-7 w-7 items-center justify-center rounded-lg bg-kora text-[13px] font-semibold text-white">
                                        2
                                    </span>
                                    <h2 className="text-[18px] leading-[24px] font-semibold text-kora">
                                        2 · Destinataire (Retrait à{' '}
                                        {destination.city})
                                    </h2>
                                </div>
                                <span className="rounded border border-pg-line bg-pg-low px-2.5 py-1 text-[11px] font-bold text-kora">
                                    Destination : {destination.city}
                                </span>
                            </div>
                            <div className="mb-4 grid grid-cols-1 gap-4 md:grid-cols-2">
                                <div>
                                    <label
                                        className="mb-1.5 block text-[13px] leading-[18px] font-semibold text-kora"
                                        htmlFor="recipient-name"
                                    >
                                        Nom &amp; Prénoms
                                    </label>
                                    <input
                                        className="w-full rounded-lg border border-pg-line bg-white px-3.5 py-2.5 text-[14px] font-semibold text-graphite focus:border-digital focus:ring-2 focus:ring-digital focus:outline-none"
                                        id="recipient-name"
                                        onChange={(e) =>
                                            set({
                                                recipientName: e.target.value,
                                            })
                                        }
                                        type="text"
                                        value={details.recipientName}
                                    />
                                </div>
                                <div>
                                    <label
                                        className="mb-1.5 block text-[13px] leading-[18px] font-semibold text-kora"
                                        htmlFor="recipient-phone"
                                    >
                                        Téléphone
                                    </label>
                                    <PhoneInput
                                        id="recipient-phone"
                                        className="phone-field-control control min-h-11 w-full rounded-lg border border-pg-line bg-white text-[14px] font-semibold text-graphite"
                                        defaultCountry="BJ"
                                        international
                                        labels={phoneLabels}
                                        value={
                                            details.recipientPhone || undefined
                                        }
                                        onChange={(value) =>
                                            set({ recipientPhone: value ?? '' })
                                        }
                                        numberInputProps={{
                                            placeholder: '+229 01 96 00 00 00',
                                            autoComplete: 'tel',
                                        }}
                                    />
                                </div>
                            </div>
                            <div className="grid grid-cols-1 items-end gap-4 md:grid-cols-12">
                                <div className="md:col-span-7">
                                    <label
                                        className="mb-1.5 block text-[13px] leading-[18px] font-semibold text-kora"
                                        htmlFor="pickup-point"
                                    >
                                        Point de retrait
                                    </label>
                                    <select
                                        className="w-full rounded-lg border border-pg-line bg-white px-3.5 py-2.5 text-[14px] font-semibold text-graphite focus:border-digital focus:ring-2 focus:ring-digital focus:outline-none"
                                        id="pickup-point"
                                        onChange={(e) =>
                                            set({
                                                pickupPoint: Number(
                                                    e.target.value,
                                                ),
                                            })
                                        }
                                        value={details.pickupPoint}
                                    >
                                        {pickupPoints.map((point, index) => (
                                            <option key={point} value={index}>
                                                {point}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                <div className="pb-2 md:col-span-5">
                                    <label className="inline-flex cursor-pointer items-center gap-2.5 select-none">
                                        <input
                                            checked={details.recipientNotify}
                                            className="h-4 w-4 rounded border-pg-line text-kora focus:ring-digital"
                                            onChange={(e) =>
                                                set({
                                                    recipientNotify:
                                                        e.target.checked,
                                                })
                                            }
                                            type="checkbox"
                                        />
                                        <span className="text-[14px] text-graphite">
                                            Notification téléphonique à
                                            l&apos;arrivée
                                        </span>
                                    </label>
                                </div>
                            </div>
                        </section>

                        <section className="rounded-xl border border-pg-line bg-white p-6">
                            <div className="mb-4 flex flex-wrap items-center justify-between gap-2 border-b border-pg-line pb-3">
                                <div className="flex items-center gap-2.5">
                                    <span className="flex h-7 w-7 items-center justify-center rounded-lg bg-kora text-[13px] font-semibold text-white">
                                        3
                                    </span>
                                    <h2 className="text-[18px] leading-[24px] font-semibold text-kora">
                                        3 · Pesée Physique, Dimensions &amp;
                                        Nature du Colis
                                    </h2>
                                </div>
                                <span className="inline-flex items-center gap-1.5 rounded-full border border-pg-ok/20 bg-pg-ok/10 px-2.5 py-1 text-[11px] font-bold text-pg-ok">
                                    <Mi name="usb" className="text-sm" />
                                    Balance simulée · Poids stable
                                </span>
                            </div>
                            <div className="mb-5 grid grid-cols-1 gap-4 md:grid-cols-12">
                                <div className="flex flex-col justify-between rounded-xl border border-kora bg-kora p-4 text-white md:col-span-5">
                                    <div className="flex items-center justify-between">
                                        <span className="text-[11px] font-bold tracking-wider text-pg-bluefix-dim uppercase">
                                            Poids Mesuré
                                        </span>
                                        <Mi
                                            name="scale"
                                            className="text-gold"
                                        />
                                    </div>
                                    <div className="my-2 flex items-baseline gap-2">
                                        <input
                                            aria-label="Poids mesuré en kilogrammes"
                                            className="w-32 [appearance:textfield] rounded bg-transparent text-[28px] leading-[34px] font-extrabold tracking-tight text-gold tabular-nums outline-none focus:bg-white/10 [&::-webkit-inner-spin-button]:appearance-none [&::-webkit-outer-spin-button]:appearance-none"
                                            min="0"
                                            onChange={(e) =>
                                                set({
                                                    weight: Math.max(
                                                        0,
                                                        Number(
                                                            e.target.value,
                                                        ) || 0,
                                                    ),
                                                })
                                            }
                                            step="0.1"
                                            type="number"
                                            value={details.weight}
                                        />
                                        <span className="text-[18px] leading-[24px] font-semibold text-white">
                                            kg
                                        </span>
                                    </div>
                                    <div className="flex items-center justify-between text-[12px] text-pg-bluefix">
                                        <span>Tare : 0.00 kg</span>
                                        <button
                                            className="underline hover:text-gold"
                                            onClick={() => set({ weight: 0 })}
                                            type="button"
                                        >
                                            Remise à zéro
                                        </button>
                                    </div>
                                </div>
                                <div className="flex flex-col justify-between gap-3 md:col-span-7">
                                    <div>
                                        <span className="mb-2 block text-[13px] leading-[18px] font-semibold text-kora">
                                            Préréglages rapides de poids
                                        </span>
                                        <div className="grid grid-cols-4 gap-2">
                                            {WEIGHT_PRESETS.map((preset) => {
                                                const isActive =
                                                    details.weight === preset;

                                                return (
                                                    <button
                                                        key={preset}
                                                        className={`rounded-lg px-2.5 py-2 text-[13px] leading-[18px] font-semibold text-kora tabular-nums transition-all ${
                                                            isActive
                                                                ? 'border-2 border-gold bg-gold/15 font-bold'
                                                                : 'border border-pg-line bg-pg-low hover:bg-pg-mid'
                                                        }`}
                                                        onClick={() =>
                                                            set({
                                                                weight: preset,
                                                            })
                                                        }
                                                        type="button"
                                                    >
                                                        {preset
                                                            .toString()
                                                            .replace(
                                                                '.',
                                                                ',',
                                                            )}{' '}
                                                        kg
                                                    </button>
                                                );
                                            })}
                                        </div>
                                    </div>
                                    <div>
                                        <label
                                            className="mb-1.5 block text-[13px] leading-[18px] font-semibold text-kora"
                                            htmlFor="dimensions-select"
                                        >
                                            Gabarit / Dimensions
                                        </label>
                                        <select
                                            className="w-full rounded-lg border border-pg-line bg-white px-3.5 py-2 text-[14px] font-semibold text-graphite focus:border-digital focus:ring-2 focus:ring-digital focus:outline-none"
                                            id="dimensions-select"
                                            onChange={(e) =>
                                                set({
                                                    dimension: Number(
                                                        e.target.value,
                                                    ),
                                                })
                                            }
                                            value={details.dimension}
                                        >
                                            {DIMENSIONS.map((dim, index) => (
                                                <option key={dim} value={index}>
                                                    {dim}
                                                </option>
                                            ))}
                                        </select>
                                    </div>
                                </div>
                            </div>
                            <div className="mb-5">
                                <span className="mb-2 block text-[13px] leading-[18px] font-semibold text-kora">
                                    Nature de la marchandise
                                </span>
                                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                    {NATURE_TILES.map((tile) => {
                                        const isActive =
                                            details.nature === tile.key;

                                        return (
                                            <button
                                                key={tile.key}
                                                className={`rounded-xl p-3 text-left transition-all duration-150 hover:-translate-y-0.5 hover:shadow-sm active:scale-[0.995] ${
                                                    isActive
                                                        ? 'border-2 border-gold bg-gold/10'
                                                        : 'border border-pg-line bg-pg-bright hover:bg-pg-low'
                                                }`}
                                                onClick={() =>
                                                    set({ nature: tile.key })
                                                }
                                                type="button"
                                            >
                                                <div className="mb-1.5 flex items-center justify-between">
                                                    <Mi
                                                        name={tile.icon}
                                                        className={
                                                            tile.iconClass
                                                        }
                                                    />
                                                    <span
                                                        className={`flex h-4 w-4 items-center justify-center rounded-full ${
                                                            isActive
                                                                ? 'bg-gold'
                                                                : 'border border-[#c5c6d0]'
                                                        }`}
                                                    >
                                                        {isActive && (
                                                            <span className="h-1.5 w-1.5 rounded-full bg-kora" />
                                                        )}
                                                    </span>
                                                </div>
                                                <p className="text-[13px] leading-[18px] font-semibold text-kora">
                                                    {tile.label}
                                                </p>
                                                <p className="text-[12px] text-pg-ink">
                                                    {tile.hint}
                                                </p>
                                            </button>
                                        );
                                    })}
                                </div>
                            </div>
                            <div className="grid grid-cols-1 items-center gap-4 border-t border-pg-line pt-4 md:grid-cols-12">
                                <div className="md:col-span-5">
                                    <label
                                        className="mb-1 block text-[13px] leading-[18px] font-semibold text-kora"
                                        htmlFor="declared-value"
                                    >
                                        Valeur Déclarée (FCFA)
                                    </label>
                                    <div className="relative">
                                        <input
                                            className="w-full rounded-lg border border-pg-line bg-white py-2.5 pr-16 pl-3.5 text-[14px] font-semibold text-kora tabular-nums focus:border-digital focus:ring-2 focus:ring-digital focus:outline-none"
                                            id="declared-value"
                                            min="0"
                                            onChange={(e) =>
                                                set({
                                                    declaredValue: Math.max(
                                                        0,
                                                        Number(
                                                            e.target.value,
                                                        ) || 0,
                                                    ),
                                                })
                                            }
                                            step="500"
                                            type="number"
                                            value={details.declaredValue}
                                        />
                                        <span className="absolute top-1/2 right-3 -translate-y-1/2 text-[11px] font-bold text-pg-ink">
                                            FCFA
                                        </span>
                                    </div>
                                    <p className="mt-1 text-[12px] text-digital tabular-nums">
                                        {insurance > 0
                                            ? `Assurance 1.5% calculée automatiquement : ${formatFcfa(insurance)}`
                                            : 'Aucune assurance si valeur non renseignée'}
                                    </p>
                                </div>
                                <div className="md:col-span-7">
                                    <label className="flex cursor-pointer items-start gap-3 rounded-xl border border-pg-ok/25 bg-pg-ok/5 p-3.5 select-none">
                                        <input
                                            checked={details.securityOk}
                                            className="mt-0.5 h-4 w-4 rounded border-pg-ok text-pg-ok focus:ring-pg-ok"
                                            onChange={(e) =>
                                                set({
                                                    securityOk:
                                                        e.target.checked,
                                                })
                                            }
                                            type="checkbox"
                                        />
                                        <span className="text-[14px] text-graphite">
                                            <strong className="font-semibold text-pg-ok">
                                                Déclaration de sécurité :
                                            </strong>{' '}
                                            Je certifie que le colis ne contient
                                            aucune matière dangereuse,
                                            inflammable ou prohibée
                                        </span>
                                    </label>
                                </div>
                            </div>
                        </section>
                    </div>

                    <aside className="flex flex-col gap-5 lg:sticky lg:top-20 lg:col-span-4">
                        <div className="overflow-hidden rounded-xl border border-pg-line bg-white">
                            <div className="flex items-center justify-between bg-kora px-5 py-3.5">
                                <div className="flex items-center gap-2">
                                    <Mi
                                        name="calculate"
                                        className="text-gold"
                                    />
                                    <h2 className="text-[13px] leading-[18px] font-semibold text-white">
                                        Estimation tarifaire
                                    </h2>
                                </div>
                                <span className="rounded bg-gold px-2 py-0.5 text-[11px] font-bold text-kora">
                                    INDICATIF
                                </span>
                            </div>
                            <div className="p-5">
                                <div className="mb-3 flex items-center justify-between border-b border-pg-line pb-3">
                                    <span className="text-[12px] text-pg-ink">
                                        Itinéraire
                                    </span>
                                    <span className="text-[13px] leading-[18px] font-semibold text-kora">
                                        Cotonou → {destination.city}{' '}
                                        {destination.international
                                            ? '(International TG)'
                                            : '(Zone Nationale BJ)'}
                                    </span>
                                </div>
                                <dl className="space-y-2.5 text-[14px]">
                                    <div className="flex items-center justify-between">
                                        <dt className="text-pg-ink">
                                            {quote.baseLabel}
                                        </dt>
                                        <dd className="font-semibold text-graphite tabular-nums">
                                            {formatFcfa(quote.base)}
                                        </dd>
                                    </div>
                                    {quote.extras.map((line) => (
                                        <div
                                            key={line.label}
                                            className="flex items-center justify-between"
                                        >
                                            <dt className="text-pg-ink">
                                                {line.label}
                                            </dt>
                                            <dd
                                                className={`font-semibold tabular-nums ${
                                                    line.amount === 0
                                                        ? 'text-pg-ok'
                                                        : 'text-graphite'
                                                }`}
                                            >
                                                {formatFcfa(line.amount)}
                                                {line.hint
                                                    ? ` (${line.hint})`
                                                    : ''}
                                            </dd>
                                        </div>
                                    ))}
                                    <div className="flex items-center justify-between border-t border-pg-line pt-2.5">
                                        <dt className="font-semibold text-kora">
                                            Sous-total HT
                                        </dt>
                                        <dd className="font-semibold text-kora tabular-nums">
                                            {formatFcfa(quote.ht)}
                                        </dd>
                                    </div>
                                    <div className="flex items-center justify-between">
                                        <dt className="text-pg-ink">
                                            TVA 18% e-MECeF (Groupe B)
                                        </dt>
                                        <dd className="font-semibold text-graphite tabular-nums">
                                            {formatFcfa(quote.vat)}
                                        </dd>
                                    </div>
                                </dl>
                                <div className="mt-4 flex items-center justify-between rounded-xl border-l-4 border-gold bg-kora p-4 text-white">
                                    <div>
                                        <span className="block text-[11px] font-bold text-pg-bluefix-dim uppercase">
                                            Total estimé TTC
                                        </span>
                                        <span className="text-[12px] text-pg-bluefix">
                                            Montant à confirmer avant
                                            encaissement
                                        </span>
                                    </div>
                                    <span className="text-[22px] leading-[28px] font-bold text-gold tabular-nums">
                                        {formatFcfa(quote.ttc)} TTC
                                    </span>
                                </div>
                            </div>
                        </div>

                        <div className="rounded-xl border border-pg-line bg-white p-5">
                            <div className="mb-3 flex items-center justify-between">
                                <div className="flex items-center gap-2">
                                    <Mi name="luggage" className="text-kora" />
                                    <h3 className="text-[13px] leading-[18px] font-semibold text-kora">
                                        {freeDeposit || !departure
                                            ? 'Capacité Soute (dépôt libre)'
                                            : `Capacité Soute Bus ${departure.bus}`}
                                    </h3>
                                </div>
                                <span className="rounded-full border border-pg-ok/20 bg-pg-ok/10 px-2.5 py-0.5 text-[11px] font-bold text-pg-ok">
                                    {cargoAfter > 0
                                        ? 'Soute Conforme · Chargement Garanti'
                                        : 'Soute saturée'}
                                </span>
                            </div>
                            <div className="mb-2 h-3 w-full overflow-hidden rounded-full bg-pg-high">
                                <div
                                    className={`h-full rounded-full transition-all duration-300 ${
                                        cargoAfter > 0
                                            ? 'bg-pg-ok'
                                            : 'bg-pg-error'
                                    }`}
                                    style={{ width: `${cargoPct}%` }}
                                />
                            </div>
                            <div className="flex items-center justify-between text-[12px]">
                                <span className="font-semibold text-kora tabular-nums">
                                    {details.weight
                                        .toString()
                                        .replace('.', ',')}{' '}
                                    kg ajoutés
                                </span>
                                <span className="text-pg-ink tabular-nums">
                                    Soute restante : {cargoAfter} kg /{' '}
                                    {cargoTotal} kg
                                </span>
                            </div>
                        </div>
                    </aside>
                </div>
            </div>
            <footer className="sticky bottom-0 z-30 border-t border-pg-line bg-white">
                <div className="flex w-full flex-wrap items-center justify-between gap-4 py-3.5">
                    <button
                        className="rounded-lg border border-pg-line bg-pg-low px-4 py-2.5 text-[13px] leading-[18px] font-semibold text-kora transition-all duration-150 hover:bg-pg-mid active:scale-95"
                        onClick={onBack}
                        type="button"
                    >
                        ← Modifier l&apos;itinéraire (Étape 1)
                    </button>
                    <button
                        className="inline-flex items-center gap-2 rounded-lg bg-gold px-6 py-3 text-[14px] font-semibold text-kora tabular-nums shadow-sm transition-all duration-150 hover:bg-pg-golddeep active:scale-95 disabled:cursor-not-allowed disabled:opacity-50"
                        disabled={
                            !details.senderName ||
                            !details.recipientName ||
                            !details.securityOk ||
                            details.weight <= 0
                        }
                        onClick={onContinue}
                        type="button"
                    >
                        Continuer vers la validation du tarif (Alt+Enter) →
                    </button>
                </div>
            </footer>
        </>
    );
}
