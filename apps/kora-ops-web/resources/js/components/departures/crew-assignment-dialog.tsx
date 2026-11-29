import { useForm } from '@inertiajs/react';
import {
    Info,
    LifeBuoy,
    LoaderCircle,
    ScanLine,
    User,
    UserCheck,
    Wrench,
    X,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import departures from '@/routes/departures';

export type CrewOption = { uuid: string; label: string };

export type CrewOptions = {
    drivers: CrewOption[];
    conductors: CrewOption[];
    mechanics: CrewOption[];
};

type CrewValues = {
    driver_uuid: string;
    secondary_driver_uuid: string;
    conductor_uuid: string;
    mechanic_uuid: string;
};

type CrewField = keyof CrewValues;

const fields: {
    field: CrewField;
    label: string;
    hint: string;
    icon: LucideIcon;
    pool: keyof CrewOptions;
}[] = [
    {
        field: 'driver_uuid',
        label: 'Conducteur',
        hint: 'Permis · titulaire du volant',
        icon: LifeBuoy,
        pool: 'drivers',
    },
    {
        field: 'secondary_driver_uuid',
        label: 'Conducteur secondaire',
        hint: 'Relève de conduite',
        icon: User,
        pool: 'drivers',
    },
    {
        field: 'conductor_uuid',
        label: 'Convoyeur',
        hint: 'Terminal P501 · contrôle billets',
        icon: ScanLine,
        pool: 'conductors',
    },
    {
        field: 'mechanic_uuid',
        label: 'Mécanicien',
        hint: 'Assistance technique à bord',
        icon: Wrench,
        pool: 'mechanics',
    },
];

export function CrewAssignmentDialog({
    departureUuid,
    contextLabel,
    initial,
    options,
    onClose,
}: {
    departureUuid: string;
    contextLabel: string;
    initial: Record<CrewField, string | null>;
    options: CrewOptions;
    onClose: () => void;
}) {
    const form = useForm<CrewValues>({
        driver_uuid: initial.driver_uuid ?? '',
        secondary_driver_uuid: initial.secondary_driver_uuid ?? '',
        conductor_uuid: initial.conductor_uuid ?? '',
        mechanic_uuid: initial.mechanic_uuid ?? '',
    });

    const submit = () => {
        form.transform((data) =>
            Object.fromEntries(
                Object.entries(data).map(([key, value]) => [
                    key,
                    value === '' ? null : value,
                ]),
            ),
        );
        form.patch(departures.crew.url(departureUuid), {
            preserveScroll: true,
            onSuccess: onClose,
        });
    };

    const dirty = fields.some(
        ({ field }) => form.data[field] !== (initial[field] ?? ''),
    );
    const generalErrors = Object.entries(form.errors as Record<string, string>)
        .filter(([key]) => !fields.some(({ field }) => field === key))
        .map(([, message]) => message);

    return (
        <div
            className="cash-modal-backdrop"
            role="presentation"
            onMouseDown={(e) => e.target === e.currentTarget && onClose()}
        >
            <section
                className="cash-modal cash-opening-modal w-[38rem]! max-w-[95vw]!"
                role="dialog"
                aria-modal="true"
                aria-labelledby="crew-assignment-title"
            >
                <div className="cash-modal-head">
                    <div className="flex items-start gap-3">
                        <span className="cash-opening-icon">
                            <UserCheck className="size-5" />
                        </span>
                        <div>
                            <div className="flex items-center gap-2">
                                <span className="section-kicker">
                                    Exploitation · Équipage
                                </span>
                                <span className="rounded bg-gold/15 px-2 py-0.5 font-mono text-[11px] font-bold text-[var(--kora)]">
                                    {contextLabel}
                                </span>
                            </div>
                            <h3 id="crew-assignment-title">
                                Affecter l'équipage
                            </h3>
                            <p>
                                Choisissez une personne habilitée par poste.
                                Chaque poste reste affectable jusqu'au départ
                                effectif.
                            </p>
                        </div>
                    </div>
                    <button
                        type="button"
                        className="cash-modal-close"
                        onClick={onClose}
                        aria-label="Fermer"
                        disabled={form.processing}
                    >
                        <X className="size-4" />
                    </button>
                </div>

                <div className="cash-opening-list">
                    <div className="flex items-start gap-3 rounded-xl border border-gold/30 bg-gold/10 p-3.5 text-xs">
                        <Info className="mt-0.5 size-4 shrink-0 text-gold" />
                        <div className="space-y-0.5">
                            <strong className="block font-bold text-foreground">
                                Postes distincts, affectation partielle acceptée
                            </strong>
                            <p className="text-[11px] leading-relaxed text-muted-foreground">
                                Une même personne ne peut pas occuper deux
                                postes. Laissez un poste sur « Non affecté »
                                pour le compléter plus tard.
                            </p>
                        </div>
                    </div>

                    <div className="grid gap-2.5 sm:grid-cols-2">
                        {fields.map(
                            ({ field, label, hint, icon: Icon, pool }) => {
                                const taken = fields
                                    .filter((other) => other.field !== field)
                                    .map((other) => form.data[other.field])
                                    .filter(Boolean);
                                const error = (
                                    form.errors as Record<string, string>
                                )[field];

                                return (
                                    <div
                                        key={field}
                                        className="cash-opening-row"
                                    >
                                        <div className="cash-opening-row-head">
                                            <span className="cash-opening-icon">
                                                <Icon className="size-4" />
                                            </span>
                                            <div>
                                                <strong>{label}</strong>
                                                <small>{hint}</small>
                                            </div>
                                        </div>
                                        <label className="field">
                                            <span className="sr-only">
                                                {label}
                                            </span>
                                            <select
                                                value={form.data[field]}
                                                aria-invalid={
                                                    error ? true : undefined
                                                }
                                                onChange={(e) =>
                                                    form.setData(
                                                        field,
                                                        e.target.value,
                                                    )
                                                }
                                                className="control w-full"
                                            >
                                                <option value="">
                                                    Non affecté
                                                </option>
                                                {options[pool]
                                                    .filter(
                                                        (person) =>
                                                            !taken.includes(
                                                                person.uuid,
                                                            ),
                                                    )
                                                    .map((person) => (
                                                        <option
                                                            key={person.uuid}
                                                            value={person.uuid}
                                                        >
                                                            {person.label}
                                                        </option>
                                                    ))}
                                            </select>
                                            {error && (
                                                <small className="field-error-text">
                                                    {error}
                                                </small>
                                            )}
                                        </label>
                                    </div>
                                );
                            },
                        )}
                    </div>

                    {generalErrors.length > 0 && (
                        <div className="flex items-start gap-3 rounded-xl border border-destructive/30 bg-destructive/10 p-3.5 text-xs font-semibold text-destructive">
                            <Info className="mt-0.5 size-4 shrink-0" />
                            <div className="space-y-1">
                                {generalErrors.map((error) => (
                                    <p key={error}>{error}</p>
                                ))}
                            </div>
                        </div>
                    )}
                </div>

                <div className="cash-modal-actions">
                    <button
                        type="button"
                        className="btn btn-navy"
                        onClick={onClose}
                        disabled={form.processing}
                    >
                        Annuler
                    </button>
                    <button
                        type="button"
                        className="btn btn-success"
                        onClick={submit}
                        disabled={form.processing || !dirty}
                        aria-busy={form.processing}
                    >
                        {form.processing && (
                            <LoaderCircle
                                aria-hidden="true"
                                className="size-4 motion-safe:animate-spin"
                            />
                        )}
                        {form.processing ? 'Enregistrement…' : 'Enregistrer'}
                    </button>
                </div>
            </section>
        </div>
    );
}
