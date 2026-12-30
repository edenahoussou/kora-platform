import PhoneInput from 'react-phone-number-input';
import phoneLabels from 'react-phone-number-input/locale/fr.json';
import { formatFcfa } from '@/components/parcel-guichet/api';
import { Mi } from '@/components/parcel-guichet/material-icon';
import { OutOfGaugeCatalogue } from '@/components/parcel-guichet/out-of-gauge-catalogue';
import { ParcelChoiceButton } from '@/components/parcel-guichet/parcel-choice-button';
import type {
    ApiItinerary,
    GoodsCategoryItem,
    HubItem,
    LiveQuote,
    OutOfGaugeCatalogueItem,
} from '@/components/parcel-guichet/types';

export type DetailsState = {
    senderName: string;
    depositorName: string;
    senderPhone: string;
    senderNotify: boolean;
    recipientName: string;
    recipientPhone: string;
    pickupPointUuid: string;
    recipientNotify: boolean;
    weightKg: number;
    dimension: string;
    nature: string;
    goodsCategory: string;
    declaredValue: number;
    securityOk: boolean;
    outOfGaugeItems: Array<{
        code: string;
        quantity: number;
        registration_number?: string | null;
        fuel_drained?: boolean | null;
    }>;
};

type ScreenDetailsProps = {
    canContinue: boolean;
    details: DetailsState;
    isOutOfGauge: boolean;
    onChange: (next: DetailsState) => void;
    depositHub: HubItem;
    destination: HubItem;
    pickupPoints: HubItem[];
    goodsCategories: GoodsCategoryItem[];
    outOfGaugeItems: OutOfGaugeCatalogueItem[];
    tariffVersionNumber: number | null;
    departure: ApiItinerary | null;
    freeDeposit: boolean;
    quote: LiveQuote | null;
    loadingQuote: boolean;
    onBack: () => void;
    onContinue: () => void;
};

export const OUT_OF_GAUGE_DIMENSION = 'Hors Gabarit / Sac (Soute Spéciale)';

export const DIMENSIONS = [
    'Enveloppe / Document (30 × 22 × 2 cm)',
    'Carton S (25 × 20 × 12 cm)',
    'Carton M (35 × 25 × 15 cm)',
    'Carton L (50 × 40 × 30 cm)',
    OUT_OF_GAUGE_DIMENSION,
];

/** Au-delà, le serveur refuse le colis standard : il passe en hors gabarit. */
export const STANDARD_MAX_WEIGHT_KG = 30;

export const WEIGHT_PRESETS = [0.5, 1, 2.5, 5, 10, 12.5, 15, 25];

const CATEGORY_TILE_STYLES: Record<
    string,
    { icon: string; iconClass: string; hint: string }
> = {
    staple_food: {
        icon: 'eco',
        iconClass: 'text-emerald-600 dark:text-emerald-400',
        hint: 'Denrées et première nécessité',
    },
    personal_goods: {
        icon: 'package_2',
        iconClass: 'text-foreground',
        hint: 'Biens courants du quotidien',
    },
    electronics_valuables: {
        icon: 'devices',
        iconClass: 'text-digital',
        hint: 'Manutention soignée requise',
    },
};

const FALLBACK_TILE_STYLE = {
    icon: 'inventory_2',
    iconClass: 'text-foreground',
    hint: 'Catégorie du moteur tarifaire',
};

const REQUIRED = <span className="text-destructive"> *</span>;

export function ScreenDetails({
    canContinue,
    details,
    isOutOfGauge,
    onChange,
    depositHub,
    destination,
    pickupPoints,
    goodsCategories,
    outOfGaugeItems,
    tariffVersionNumber,
    quote,
    loadingQuote,
    onBack,
    onContinue,
}: Omit<ScreenDetailsProps, 'departure' | 'freeDeposit'>) {
    const insurance =
        details.declaredValue > 0
            ? Math.round(details.declaredValue * 0.015)
            : 0;

    const set = (patch: Partial<DetailsState>) =>
        onChange({ ...details, ...patch });

    const isInternational =
        depositHub.country !== '' &&
        destination.country !== '' &&
        depositHub.country !== destination.country;
    const pricingZone = destination.pricing_zone ?? null;

    return (
        <>
            <div className="w-full flex-1 py-6">
                <div className="grid grid-cols-1 items-start gap-5 lg:grid-cols-12">
                    <div className="flex flex-col gap-5 lg:col-span-8">
                        <section className="rounded-xl border border-border bg-card p-6">
                            <div className="mb-4 flex flex-wrap items-center justify-between gap-2 border-b border-border pb-3">
                                <div className="flex items-center gap-2.5">
                                    <span className="flex h-7 w-7 items-center justify-center rounded-lg bg-kora text-[13px] font-semibold text-white">
                                        1
                                    </span>
                                    <h2 className="text-[18px] leading-[24px] font-semibold text-foreground">
                                        1 · Expéditeur
                                    </h2>
                                </div>
                            </div>

                            <div className="mb-4 grid grid-cols-1 gap-4 md:grid-cols-2">
                                <div>
                                    <label
                                        className="mb-1.5 block text-[13px] leading-[18px] font-semibold text-foreground"
                                        htmlFor="sender-name"
                                    >
                                        Nom &amp; Prénoms{REQUIRED}
                                    </label>
                                    <input
                                        className="w-full rounded-lg border border-border bg-card px-3.5 py-2.5 text-[14px] font-semibold text-foreground focus:border-digital focus:ring-2 focus:ring-digital focus:outline-none"
                                        id="sender-name"
                                        onChange={(e) =>
                                            set({ senderName: e.target.value })
                                        }
                                        placeholder="Ex: Bio Salifou"
                                        type="text"
                                        value={details.senderName}
                                    />
                                </div>
                                <div>
                                    <label
                                        className="mb-1.5 block text-[13px] leading-[18px] font-semibold text-foreground"
                                        htmlFor="sender-phone"
                                    >
                                        Téléphone{REQUIRED}
                                    </label>
                                    <PhoneInput
                                        id="sender-phone"
                                        className="phone-field-control control min-h-11 w-full rounded-lg border border-border bg-card text-[14px] font-semibold text-foreground"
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
                            <div className="mb-4">
                                <label
                                    className="mb-1.5 flex items-center gap-1.5 text-[13px] font-semibold text-foreground"
                                    htmlFor="depositor-name"
                                >
                                    <Mi name="person" className="text-base" />{' '}
                                    Nom du déposant, si différent de
                                    l’expéditeur
                                </label>
                                <input
                                    id="depositor-name"
                                    className="w-full rounded-lg border border-border bg-card px-3.5 py-2.5 text-[14px] font-semibold text-foreground focus:border-digital focus:ring-2 focus:ring-digital focus:outline-none"
                                    value={details.depositorName}
                                    maxLength={120}
                                    onChange={(event) =>
                                        set({
                                            depositorName: event.target.value,
                                        })
                                    }
                                />
                            </div>
                            <label className="inline-flex cursor-pointer items-center gap-2.5 select-none">
                                <input
                                    checked={details.senderNotify}
                                    className="h-4 w-4 rounded border-border text-foreground focus:ring-digital"
                                    onChange={(e) =>
                                        set({ senderNotify: e.target.checked })
                                    }
                                    type="checkbox"
                                />
                                <span className="text-[14px] text-foreground">
                                    Envoyer confirmation de dépôt par SMS &amp;
                                    WhatsApp
                                </span>
                            </label>
                        </section>

                        <section className="rounded-xl border border-border bg-card p-6">
                            <div className="mb-4 flex flex-wrap items-center justify-between gap-2 border-b border-border pb-3">
                                <div className="flex items-center gap-2.5">
                                    <span className="flex h-7 w-7 items-center justify-center rounded-lg bg-kora text-[13px] font-semibold text-white">
                                        2
                                    </span>
                                    <h2 className="text-[18px] leading-[24px] font-semibold text-foreground">
                                        2 · Destinataire (Retrait à{' '}
                                        {destination.city})
                                    </h2>
                                </div>
                                <span className="rounded border border-border bg-muted px-2.5 py-1 text-[11px] font-bold text-foreground">
                                    Destination : {destination.city}
                                </span>
                            </div>
                            <div className="mb-4 grid grid-cols-1 gap-4 md:grid-cols-2">
                                <div>
                                    <label
                                        className="mb-1.5 block text-[13px] leading-[18px] font-semibold text-foreground"
                                        htmlFor="recipient-name"
                                    >
                                        Nom &amp; Prénoms{REQUIRED}
                                    </label>
                                    <input
                                        className="w-full rounded-lg border border-border bg-card px-3.5 py-2.5 text-[14px] font-semibold text-foreground focus:border-digital focus:ring-2 focus:ring-digital focus:outline-none"
                                        id="recipient-name"
                                        onChange={(e) =>
                                            set({
                                                recipientName: e.target.value,
                                            })
                                        }
                                        placeholder="Ex: Ousmane Traoré"
                                        type="text"
                                        value={details.recipientName}
                                    />
                                </div>
                                <div>
                                    <label
                                        className="mb-1.5 block text-[13px] leading-[18px] font-semibold text-foreground"
                                        htmlFor="recipient-phone"
                                    >
                                        Téléphone{REQUIRED}
                                    </label>
                                    <PhoneInput
                                        id="recipient-phone"
                                        className="phone-field-control control min-h-11 w-full rounded-lg border border-border bg-card text-[14px] font-semibold text-foreground"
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
                                        className="mb-1.5 block text-[13px] leading-[18px] font-semibold text-foreground"
                                        htmlFor="pickup-point"
                                    >
                                        Point de retrait à destination{REQUIRED}
                                    </label>
                                    <select
                                        className="w-full rounded-lg border border-border bg-card px-3.5 py-2.5 text-[14px] font-semibold text-foreground focus:border-digital focus:ring-2 focus:ring-digital focus:outline-none"
                                        id="pickup-point"
                                        onChange={(e) =>
                                            set({
                                                pickupPointUuid: e.target.value,
                                            })
                                        }
                                        value={details.pickupPointUuid}
                                    >
                                        <option value={destination.uuid}>
                                            {destination.name} (
                                            {destination.city})
                                        </option>
                                        {pickupPoints
                                            .filter(
                                                (p) =>
                                                    p.uuid !== destination.uuid,
                                            )
                                            .map((point) => (
                                                <option
                                                    key={point.uuid}
                                                    value={point.uuid}
                                                >
                                                    {point.name} ({point.city})
                                                </option>
                                            ))}
                                    </select>
                                </div>
                                <div className="pb-2 md:col-span-5">
                                    <label className="inline-flex cursor-pointer items-center gap-2.5 select-none">
                                        <input
                                            checked={details.recipientNotify}
                                            className="h-4 w-4 rounded border-border text-foreground focus:ring-digital"
                                            onChange={(e) =>
                                                set({
                                                    recipientNotify:
                                                        e.target.checked,
                                                })
                                            }
                                            type="checkbox"
                                        />
                                        <span className="text-[14px] text-foreground">
                                            Notification téléphonique à
                                            l&apos;arrivée
                                        </span>
                                    </label>
                                </div>
                            </div>
                        </section>

                        <section className="rounded-xl border border-border bg-card p-6">
                            <div className="mb-4 flex flex-wrap items-center justify-between gap-2 border-b border-border pb-3">
                                <div className="flex items-center gap-2.5">
                                    <span className="flex h-7 w-7 items-center justify-center rounded-lg bg-kora text-[13px] font-semibold text-white">
                                        3
                                    </span>
                                    <h2 className="text-[18px] leading-[24px] font-semibold text-foreground">
                                        3 · Qualification du Produit &amp; Pesée
                                    </h2>
                                </div>
                                <span className="inline-flex items-center gap-1.5 rounded-full border border-emerald-500/20 bg-emerald-500/10 px-2.5 py-1 text-[11px] font-bold text-emerald-600 dark:text-emerald-400">
                                    <Mi name="route" className="text-sm" />
                                    {pricingZone === 'national'
                                        ? 'Corridor national'
                                        : pricingZone
                                          ? `Corridor zone ${pricingZone}`
                                          : 'Zone à définir'}
                                </span>
                            </div>
                            <div className="mb-6 grid grid-cols-1 gap-3 sm:grid-cols-2">
                                <ParcelChoiceButton
                                    hint="Choisir le colis standard, tarifé au poids."
                                    aria-pressed={!isOutOfGauge}
                                    className={`flex items-start gap-3 rounded-xl p-4 text-left transition-all ${
                                        !isOutOfGauge
                                            ? 'border-2 border-gold bg-gold/10 shadow-sm'
                                            : 'border border-border bg-muted opacity-80 hover:opacity-100'
                                    }`}
                                    onClick={() => {
                                        if (isOutOfGauge) {
                                            set({ dimension: DIMENSIONS[2] });
                                        }
                                    }}
                                    type="button"
                                >
                                    <div
                                        className={`mt-0.5 flex h-9 w-9 shrink-0 items-center justify-center rounded-lg ${
                                            !isOutOfGauge
                                                ? 'bg-gold text-kora'
                                                : 'bg-muted text-muted-foreground'
                                        }`}
                                    >
                                        <Mi
                                            name="touch_app"
                                            className="text-xl"
                                        />
                                    </div>
                                    <div>
                                        <div className="flex items-center gap-2">
                                            <span className="text-[14px] font-bold text-foreground">
                                                Colis Standard
                                            </span>
                                            {!isOutOfGauge && (
                                                <span className="py-0.2 rounded bg-kora px-1.5 text-[10px] font-bold text-white">
                                                    ACTIF
                                                </span>
                                            )}
                                        </div>
                                        <p className="mt-0.5 text-[12px] text-muted-foreground">
                                            Poids mesuré · Prix par tranche de
                                            poids × coefficient de zone
                                        </p>
                                    </div>
                                </ParcelChoiceButton>

                                <ParcelChoiceButton
                                    hint="Ouvrir le catalogue hors gabarit pour composer un lot."
                                    aria-pressed={isOutOfGauge}
                                    className={`flex items-start gap-3 rounded-xl p-4 text-left transition-all ${
                                        isOutOfGauge
                                            ? 'border-2 border-gold bg-gold/10 shadow-sm'
                                            : 'border border-border bg-muted opacity-80 hover:opacity-100'
                                    }`}
                                    onClick={() => {
                                        if (!isOutOfGauge) {
                                            set({
                                                dimension:
                                                    OUT_OF_GAUGE_DIMENSION,
                                            });
                                        }
                                    }}
                                    type="button"
                                >
                                    <div
                                        className={`mt-0.5 flex h-9 w-9 shrink-0 items-center justify-center rounded-lg ${
                                            isOutOfGauge
                                                ? 'bg-gold text-kora'
                                                : 'bg-muted text-muted-foreground'
                                        }`}
                                    >
                                        <Mi
                                            name="touch_app"
                                            className="text-xl"
                                        />
                                    </div>
                                    <div>
                                        <div className="flex items-center gap-2">
                                            <span className="text-[14px] font-bold text-foreground">
                                                Article Hors Gabarit / Soute
                                            </span>
                                            {isOutOfGauge && (
                                                <span className="py-0.2 rounded bg-gold px-1.5 text-[10px] font-bold text-kora">
                                                    CATALOGUE
                                                </span>
                                            )}
                                        </div>
                                        <p className="mt-0.5 text-[12px] text-muted-foreground">
                                            Motos, vélos, frigos, sacs 50-100 kg
                                            · Facturé à la pièce selon la grille
                                            active
                                        </p>
                                    </div>
                                </ParcelChoiceButton>
                            </div>

                            {!isOutOfGauge ? (
                                <div className="mb-6 grid grid-cols-1 gap-4 rounded-xl border border-border bg-muted/40 p-4 md:grid-cols-12">
                                    <div className="flex flex-col justify-between rounded-xl border border-white/15 bg-kora p-4 text-white md:col-span-5">
                                        <div className="flex items-center justify-between">
                                            <span className="text-[11px] font-bold tracking-wider text-blue-300 uppercase">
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
                                                        weightKg: Math.max(
                                                            0,
                                                            Number(
                                                                e.target.value,
                                                            ) || 0,
                                                        ),
                                                    })
                                                }
                                                step="0.1"
                                                type="number"
                                                onFocus={(event) =>
                                                    event.target.select()
                                                }
                                                onWheel={(event) =>
                                                    event.currentTarget.blur()
                                                }
                                                value={details.weightKg}
                                            />
                                            <span className="text-[18px] leading-[24px] font-semibold text-white">
                                                kg
                                            </span>
                                        </div>
                                        <div className="flex items-center justify-between text-[12px] text-blue-200">
                                            <span>Tare : 0.00 kg</span>
                                            <button
                                                className="underline hover:text-gold"
                                                onClick={() =>
                                                    set({ weightKg: 0 })
                                                }
                                                type="button"
                                            >
                                                Remise à zéro
                                            </button>
                                        </div>
                                    </div>
                                    {details.weightKg >
                                        STANDARD_MAX_WEIGHT_KG && (
                                        <p
                                            className="text-[13px] font-semibold text-destructive md:order-last md:col-span-12"
                                            role="alert"
                                        >
                                            Un colis standard pèse au maximum{' '}
                                            {STANDARD_MAX_WEIGHT_KG} kg.
                                            Choisissez « Article Hors Gabarit »
                                            ou répartissez l’envoi en plusieurs
                                            colis.
                                        </p>
                                    )}
                                    <div className="flex flex-col justify-between gap-3 md:col-span-7">
                                        <div>
                                            <span className="mb-2 block text-[13px] leading-[18px] font-semibold text-foreground">
                                                Préréglages rapides de poids
                                            </span>
                                            <div className="grid grid-cols-4 gap-2">
                                                {WEIGHT_PRESETS.map(
                                                    (preset) => {
                                                        const isActive =
                                                            details.weightKg ===
                                                            preset;

                                                        return (
                                                            <button
                                                                key={preset}
                                                                className={`rounded-lg px-2.5 py-2 text-[13px] leading-[18px] font-semibold text-foreground tabular-nums transition-all ${
                                                                    isActive
                                                                        ? 'border-2 border-gold bg-gold/15 font-bold'
                                                                        : 'border border-border bg-muted hover:bg-muted'
                                                                }`}
                                                                onClick={() =>
                                                                    set({
                                                                        weightKg:
                                                                            preset,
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
                                                    },
                                                )}
                                            </div>
                                        </div>
                                        <div>
                                            <label
                                                className="mb-1.5 block text-[13px] leading-[18px] font-semibold text-foreground"
                                                htmlFor="dimensions-select"
                                            >
                                                Format carton normalisé
                                            </label>
                                            <select
                                                className="w-full rounded-lg border border-border bg-card px-3.5 py-2 text-[14px] font-semibold text-foreground focus:border-digital focus:ring-2 focus:ring-digital focus:outline-none"
                                                id="dimensions-select"
                                                onChange={(e) =>
                                                    set({
                                                        dimension:
                                                            e.target.value,
                                                    })
                                                }
                                                value={details.dimension}
                                            >
                                                {DIMENSIONS.filter(
                                                    (dim) =>
                                                        dim !==
                                                        OUT_OF_GAUGE_DIMENSION,
                                                ).map((dim) => (
                                                    <option
                                                        key={dim}
                                                        value={dim}
                                                    >
                                                        {dim}
                                                    </option>
                                                ))}
                                            </select>
                                        </div>
                                    </div>
                                </div>
                            ) : (
                                <>
                                    <OutOfGaugeCatalogue
                                        items={outOfGaugeItems}
                                        selected={details.outOfGaugeItems}
                                        pricingZone={pricingZone}
                                        version={tariffVersionNumber}
                                        onChange={(items) =>
                                            set({ outOfGaugeItems: items })
                                        }
                                    />
                                    <div className="mb-5 flex flex-wrap items-center justify-between gap-3 rounded-xl bg-kora px-4 py-3 text-white">
                                        <label
                                            htmlFor="oog-weight"
                                            className="flex items-center gap-2 text-[12px] font-bold text-blue-200"
                                        >
                                            <Mi
                                                name="scale"
                                                className="text-gold"
                                            />{' '}
                                            Poids mesuré du lot{' '}
                                            <span className="text-gold">*</span>
                                        </label>
                                        <div className="flex items-baseline gap-2">
                                            <input
                                                id="oog-weight"
                                                className="w-24 rounded border border-white/20 bg-transparent px-2 py-1 text-right font-bold text-gold tabular-nums"
                                                min="0.1"
                                                max="1000"
                                                step="0.1"
                                                type="number"
                                                required
                                                onFocus={(event) =>
                                                    event.target.select()
                                                }
                                                onWheel={(event) =>
                                                    event.currentTarget.blur()
                                                }
                                                value={details.weightKg}
                                                onChange={(event) =>
                                                    set({
                                                        weightKg: Math.max(
                                                            0,
                                                            Number(
                                                                event.target
                                                                    .value,
                                                            ) || 0,
                                                        ),
                                                    })
                                                }
                                            />
                                            <span className="text-[13px]">
                                                kg
                                            </span>
                                        </div>
                                    </div>
                                </>
                            )}

                            <div className="mb-5">
                                <span className="mb-2 flex items-center gap-1.5 text-[13px] leading-[18px] font-semibold text-foreground">
                                    <Mi name="category" className="text-sm" />
                                    Nature de la marchandise{REQUIRED}
                                </span>
                                {goodsCategories.length === 0 ? (
                                    <p className="rounded-lg border border-dashed border-border p-4 text-center text-[13px] text-muted-foreground">
                                        Aucune catégorie de marchandise active.
                                    </p>
                                ) : (
                                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                                        {goodsCategories.map((category) => {
                                            const isActive =
                                                details.goodsCategory ===
                                                category.code;
                                            const style =
                                                CATEGORY_TILE_STYLES[
                                                    category.code
                                                ] ?? FALLBACK_TILE_STYLE;

                                            return (
                                                <button
                                                    key={category.code}
                                                    className={`cursor-pointer rounded-xl p-3 text-left transition-all duration-150 hover:-translate-y-0.5 hover:shadow-sm active:scale-[0.995] ${
                                                        isActive
                                                            ? 'border-2 border-gold bg-gold/10'
                                                            : 'border border-border bg-muted hover:bg-muted'
                                                    }`}
                                                    onClick={() =>
                                                        set({
                                                            nature: category.label,
                                                            goodsCategory:
                                                                category.code,
                                                        })
                                                    }
                                                    type="button"
                                                >
                                                    <div className="mb-1.5 flex items-center justify-between">
                                                        <Mi
                                                            name={style.icon}
                                                            className={
                                                                style.iconClass
                                                            }
                                                        />
                                                        <span
                                                            className={`flex h-4 w-4 items-center justify-center rounded-full ${
                                                                isActive
                                                                    ? 'bg-gold'
                                                                    : 'border border-border'
                                                            }`}
                                                        >
                                                            {isActive && (
                                                                <span className="h-1.5 w-1.5 rounded-full bg-kora" />
                                                            )}
                                                        </span>
                                                    </div>
                                                    <p className="text-[13px] leading-[18px] font-semibold text-foreground">
                                                        {category.label}
                                                    </p>
                                                    <p className="text-[12px] text-muted-foreground">
                                                        {style.hint}
                                                    </p>
                                                </button>
                                            );
                                        })}
                                    </div>
                                )}
                            </div>

                            <div className="grid grid-cols-1 items-center gap-4 border-t border-border pt-4 md:grid-cols-12">
                                <div className="md:col-span-5">
                                    <label
                                        className="mb-1 block text-[13px] leading-[18px] font-semibold text-foreground"
                                        htmlFor="declared-value"
                                    >
                                        Valeur Déclarée (FCFA)
                                    </label>
                                    <div className="relative">
                                        <input
                                            className="w-full rounded-lg border border-border bg-card py-2.5 pr-16 pl-3.5 text-[14px] font-semibold text-foreground tabular-nums focus:border-digital focus:ring-2 focus:ring-digital focus:outline-none"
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
                                        <span className="absolute top-1/2 right-3 -translate-y-1/2 text-[11px] font-bold text-muted-foreground">
                                            FCFA
                                        </span>
                                    </div>
                                    <p className="mt-1 text-[12px] text-digital tabular-nums">
                                        {insurance > 0
                                            ? `Assurance estimée : ${formatFcfa(insurance)}`
                                            : 'Aucune assurance si valeur non renseignée'}
                                    </p>
                                </div>
                                <div className="md:col-span-7">
                                    <label className="flex cursor-pointer items-start gap-3 rounded-xl border border-emerald-500/30 bg-emerald-500/5 p-3.5 select-none">
                                        <input
                                            checked={details.securityOk}
                                            className="mt-0.5 h-4 w-4 rounded border-emerald-600 text-emerald-600 focus:ring-emerald-600 dark:text-emerald-400"
                                            onChange={(e) =>
                                                set({
                                                    securityOk:
                                                        e.target.checked,
                                                })
                                            }
                                            type="checkbox"
                                        />
                                        <span className="text-[14px] text-foreground">
                                            <strong className="font-semibold text-emerald-600 dark:text-emerald-400">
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
                        <div className="overflow-hidden rounded-xl border border-border bg-card">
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
                                    {loadingQuote ? 'CALCUL...' : 'INDICATIF'}
                                </span>
                            </div>
                            <div className="p-5">
                                <div className="mb-3 flex items-center justify-between border-b border-border pb-3">
                                    <span className="text-[12px] text-muted-foreground">
                                        Itinéraire
                                    </span>
                                    <span className="text-[13px] leading-[18px] font-semibold text-foreground">
                                        {depositHub.city} → {destination.city}{' '}
                                        {isInternational
                                            ? '(International)'
                                            : '(Zone Nationale)'}
                                    </span>
                                </div>
                                {loadingQuote || !quote ? (
                                    <p role="status">
                                        {loadingQuote
                                            ? 'Calcul du devis en cours…'
                                            : details.weightKg <= 0
                                              ? 'Saisissez le poids pour obtenir un devis.'
                                              : 'Devis indisponible. Vérifiez les informations du colis.'}
                                    </p>
                                ) : (
                                    <>
                                        <dl className="space-y-2.5 text-[14px]">
                                            <div className="flex items-center justify-between">
                                                <dt className="text-muted-foreground">
                                                    {isOutOfGauge
                                                        ? 'Fret catalogue hors gabarit'
                                                        : `Fret de base (${details.weightKg} kg)`}
                                                </dt>
                                                <dd className="font-semibold text-foreground tabular-nums">
                                                    {formatFcfa(
                                                        quote?.components
                                                            .transport ?? 0,
                                                    )}
                                                </dd>
                                            </div>
                                            {(quote?.components
                                                .value_surcharge ?? 0) > 0 && (
                                                <div className="flex items-center justify-between">
                                                    <dt className="text-muted-foreground">
                                                        Majoration valeur
                                                    </dt>
                                                    <dd className="font-semibold text-foreground tabular-nums">
                                                        {formatFcfa(
                                                            quote?.components
                                                                .value_surcharge ??
                                                                0,
                                                        )}
                                                    </dd>
                                                </div>
                                            )}
                                            {(quote?.components
                                                .customs_provision ?? 0) >
                                                0 && (
                                                <div className="flex items-center justify-between">
                                                    <dt className="text-muted-foreground">
                                                        Provision douanière
                                                    </dt>
                                                    <dd className="font-semibold text-foreground tabular-nums">
                                                        {formatFcfa(
                                                            quote?.components
                                                                .customs_provision ??
                                                                0,
                                                        )}
                                                    </dd>
                                                </div>
                                            )}
                                            <div className="flex items-center justify-between border-t border-border pt-2.5">
                                                <dt className="font-semibold text-foreground">
                                                    Sous-total HT
                                                </dt>
                                                <dd className="font-semibold text-foreground tabular-nums">
                                                    {formatFcfa(
                                                        quote?.net ?? 0,
                                                    )}
                                                </dd>
                                            </div>
                                            <div className="flex items-center justify-between">
                                                <dt className="text-muted-foreground">
                                                    TVA 18% e-MECeF (Groupe B)
                                                </dt>
                                                <dd className="font-semibold text-foreground tabular-nums">
                                                    {formatFcfa(
                                                        quote?.tax ?? 0,
                                                    )}
                                                </dd>
                                            </div>
                                        </dl>
                                        <div className="mt-4 rounded-xl border-l-4 border-gold bg-kora p-4 text-white">
                                            <div className="text-[11px] font-bold tracking-wider text-gold uppercase">
                                                TOTAL ESTIMÉ TTC
                                            </div>
                                            <div className="mt-1 text-[28px] leading-[34px] font-extrabold tabular-nums">
                                                {formatFcfa(quote?.total ?? 0)}{' '}
                                                <span className="text-[13px] font-semibold text-blue-300">
                                                    TTC
                                                </span>
                                            </div>
                                        </div>
                                    </>
                                )}{' '}
                            </div>
                        </div>
                    </aside>
                </div>
            </div>

            <footer className="sticky bottom-0 z-30 border-t border-border bg-card">
                <div className="flex w-full flex-wrap items-center justify-between gap-4 py-3.5">
                    <button
                        className="flex items-center gap-2 rounded-lg border border-border bg-card px-4 py-2.5 text-[13px] leading-[18px] font-semibold text-foreground transition-all duration-150 hover:bg-muted active:scale-95"
                        onClick={onBack}
                        type="button"
                    >
                        <Mi name="arrow_back" className="text-lg" />
                        <span>Retour (Étape 1)</span>
                    </button>
                    <button
                        className="flex items-center gap-2 rounded-lg bg-gold px-6 py-3 text-[13px] leading-[18px] font-semibold text-kora transition-all duration-150 hover:bg-gold/80 active:scale-95 disabled:cursor-not-allowed disabled:opacity-50"
                        disabled={!canContinue}
                        onClick={onContinue}
                        type="button"
                    >
                        <span>Continuer vers la tarification (Alt+Enter)</span>
                        <Mi name="arrow_forward" className="text-lg" />
                    </button>
                </div>
            </footer>
        </>
    );
}
