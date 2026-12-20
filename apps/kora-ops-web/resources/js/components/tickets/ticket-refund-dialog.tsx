import type { HttpExceptionResponse } from '@inertiajs/core';
import { useHttp } from '@inertiajs/react';
import {
    AlertTriangle,
    Banknote,
    Building2,
    Check,
    CircleAlert,
    Hash,
    Landmark,
    LoaderCircle,
    NotebookText,
    ShieldCheck,
    User,
    Wallet,
} from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import type { FormEvent } from 'react';
import type { TicketDetailData } from '@/components/tickets/ticket-detail-drawer';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogOverlay,
    DialogPortal,
    DialogTitle,
} from '@/components/ui/dialog';
import { cn } from '@/lib/utils';
import { refund, refundPreview } from '@/routes/tickets';

type RefundDestination =
    'wallet_cash' | 'agency_cash' | 'provider_external' | 'company_credit';

type RefundPreview = {
    payer: string;
    payerPhone: string | null;
    payerEmail: string | null;
    amount: number;
    currency: string;
    options: RefundDestination[];
    wallet: { points: number; cash: number };
    register: string | null;
    company: string | null;
    provider: string | null;
    paymentReference: string | null;
    quote: string;
    reasons: Record<string, string>;
};

export type TicketRefundResult = {
    reference: string;
    destination: string;
    date: string;
};

type RefundPayload = {
    quote: string;
    reason: string;
    comment: string;
    destination: RefundDestination | '';
    reference: string;
    attested: boolean;
};

const destinationMeta: Record<
    RefundDestination,
    {
        label: string;
        icon: typeof Wallet;
        className: string;
        description: (preview: RefundPreview) => string;
    }
> = {
    wallet_cash: {
        label: 'Wallet du payeur',
        icon: Wallet,
        className: 'bg-kora text-white',
        description: (preview) => {
            const parts = [];

            if (preview.wallet.points > 0) {
                parts.push(`${preview.wallet.points} points`);
            }

            if (preview.wallet.cash > 0) {
                parts.push(
                    `${money(preview.wallet.cash, preview.currency)} cash`,
                );
            }

            return parts.join(' et ') || 'Crédit sur le solde cash';
        },
    },
    agency_cash: {
        label: 'Espèces à la caisse',
        icon: Banknote,
        className: 'bg-gold text-kora',
        description: (preview) =>
            preview.register
                ? `Sortie immédiate depuis ${preview.register}`
                : 'Caisse ouverte disponible',
    },
    provider_external: {
        label: 'Déjà remboursé chez le fournisseur',
        icon: Landmark,
        className: 'bg-slate-800 text-white dark:bg-slate-700',
        description: (preview) =>
            [preview.provider, preview.paymentReference]
                .filter(Boolean)
                .join(' · ') || 'Fournisseur du paiement initial',
    },
    company_credit: {
        label: 'Crédit entreprise',
        icon: Building2,
        className: 'bg-indigo-700 text-white',
        description: (preview) =>
            preview.company ?? 'Compte entreprise de la réservation',
    },
};

function money(amount: number, currency: string) {
    return `${new Intl.NumberFormat('fr-FR', {
        maximumFractionDigits: 0,
    }).format(amount)} ${currency}`;
}

function responseMessage(
    response: HttpExceptionResponse,
    fallback: string,
): string {
    const data = response.data;

    if (typeof data === 'object' && data !== null && 'message' in data) {
        const message = data.message;

        return typeof message === 'string' ? message : fallback;
    }

    if (typeof data === 'string' && data !== '') {
        try {
            const parsed = JSON.parse(data) as { message?: unknown };

            return typeof parsed.message === 'string'
                ? parsed.message
                : fallback;
        } catch {
            return fallback;
        }
    }

    return fallback;
}

function firstError(errors: Record<string, string | string[]>): string | null {
    const first = Object.values(errors)[0];

    return Array.isArray(first) ? first[0] : (first ?? null);
}

export function TicketRefundDialog({
    ticket,
    onClose,
    onRefunded,
}: {
    ticket: TicketDetailData;
    onClose: () => void;
    onRefunded: (result: TicketRefundResult) => void;
}) {
    const previewRequest = useHttp<Record<string, never>, RefundPreview>({});
    const form = useHttp<RefundPayload, TicketRefundResult>({
        quote: '',
        reason: 'customer',
        comment: '',
        destination: '',
        reference: '',
        attested: false,
    });
    const [preview, setPreview] = useState<RefundPreview | null>(null);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [submitError, setSubmitError] = useState<string | null>(null);
    const requestedTicket = useRef<string | null>(null);
    const busy = previewRequest.processing || form.processing;
    const external = form.data.destination === 'provider_external';
    const validExternal =
        !external || (form.data.reference.trim() !== '' && form.data.attested);
    const canSubmit =
        preview !== null &&
        form.data.destination !== '' &&
        form.data.reason !== '' &&
        validExternal;

    const loadPreview = useCallback(() => {
        requestedTicket.current = ticket.uuid;
        setLoadError(null);
        void previewRequest
            .get(refundPreview.url(ticket.uuid), {
                onSuccess: (response) => {
                    setPreview(response);
                    form.setData((data) => ({
                        ...data,
                        quote: response.quote,
                        destination: response.options[0] ?? '',
                    }));
                },
                onHttpException: (response) => {
                    setLoadError(
                        responseMessage(
                            response,
                            'Impossible de préparer ce remboursement.',
                        ),
                    );
                },
            })
            .catch(() => undefined);
    }, [form, previewRequest, ticket.uuid]);

    useEffect(() => {
        if (requestedTicket.current !== ticket.uuid) {
            loadPreview();
        }
    }, [loadPreview, ticket.uuid]);

    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        if (!canSubmit || form.processing) {
            return;
        }

        setSubmitError(null);
        form.transform((data) => ({
            ...data,
            comment: data.comment.trim() || null,
            reference: data.reference.trim(),
        }));
        void form
            .post(refund.url(ticket.uuid), {
                onSuccess: onRefunded,
                onError: (errors) => {
                    setSubmitError(
                        firstError(errors) ??
                            'Les informations transmises sont refusées.',
                    );
                },
                onHttpException: (response) => {
                    setSubmitError(
                        responseMessage(
                            response,
                            'Le remboursement n’a pas abouti. Rechargez la fiche avant tout nouvel essai.',
                        ),
                    );
                },
            })
            .catch(() => undefined);
    };

    const retry = () => {
        requestedTicket.current = null;
        loadPreview();
    };

    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open && !busy) {
                    onClose();
                }
            }}
        >
            <DialogPortal>
                <DialogOverlay className="bg-kora/55 backdrop-blur-sm" />
            </DialogPortal>
            <DialogContent
                overlay={false}
                showClose={!busy}
                className="flex max-h-[94dvh] flex-col gap-0 overflow-hidden rounded-2xl bg-card p-0 shadow-2xl motion-safe:animate-in motion-safe:zoom-in-95 motion-safe:fade-in sm:max-w-[680px]"
            >
                <header className="flex items-center gap-3 border-b px-5 py-4 pr-12 sm:pl-6">
                    <span className="grid size-11 shrink-0 place-items-center rounded-xl bg-destructive text-white">
                        <AlertTriangle className="size-5" />
                    </span>
                    <div>
                        <DialogTitle className="text-xl font-extrabold tracking-tight">
                            Annuler et rembourser
                        </DialogTitle>
                        <DialogDescription className="mt-1 break-words">
                            Billet{' '}
                            <span className="font-mono">
                                {ticket.shortCode}
                            </span>{' '}
                            · {ticket.passengerName}
                        </DialogDescription>
                    </div>
                </header>

                <form
                    className="flex min-h-0 flex-1 flex-col"
                    onSubmit={submit}
                >
                    <div className="space-y-4 overflow-y-auto p-4 text-[13px] sm:px-6 sm:py-5">
                        {previewRequest.processing && (
                            <div className="grid place-items-center gap-3 rounded-xl border border-dashed p-10 text-muted-foreground">
                                <LoaderCircle className="size-6 animate-spin" />
                                <p>Vérification du billet et des droits...</p>
                            </div>
                        )}

                        {loadError && (
                            <div className="rounded-xl border border-destructive/30 bg-destructive/10 p-4">
                                <p className="font-bold text-destructive">
                                    {loadError}
                                </p>
                                <button
                                    type="button"
                                    className="btn btn-ghost mt-3"
                                    onClick={retry}
                                >
                                    Réessayer
                                </button>
                            </div>
                        )}

                        {preview && (
                            <>
                                <section className="grid gap-3 sm:grid-cols-3">
                                    <div className="rounded-xl border bg-muted/40 p-3">
                                        <span className="flex items-center gap-1.5 text-[0.625rem] font-bold tracking-wider text-muted-foreground uppercase">
                                            <User className="size-3.5" />
                                            Voyageur
                                        </span>
                                        <strong className="mt-2 block">
                                            {ticket.passengerName}
                                        </strong>
                                    </div>
                                    <div className="rounded-xl border bg-muted/40 p-3">
                                        <span className="flex items-center gap-1.5 text-[0.625rem] font-bold tracking-wider text-muted-foreground uppercase">
                                            <Wallet className="size-3.5" />
                                            Payeur
                                        </span>
                                        <strong className="mt-2 block">
                                            {preview.payer}
                                        </strong>
                                        {preview.payerPhone && (
                                            <span className="mt-0.5 block font-mono text-xs text-muted-foreground">
                                                {preview.payerPhone}
                                            </span>
                                        )}
                                        {preview.payerEmail && (
                                            <span className="mt-0.5 block truncate text-xs text-muted-foreground">
                                                {preview.payerEmail}
                                            </span>
                                        )}
                                    </div>
                                    <div className="rounded-xl border bg-muted/40 p-3">
                                        <span className="flex items-center gap-1.5 text-[0.625rem] font-bold tracking-wider text-muted-foreground uppercase">
                                            <Banknote className="size-3.5" />
                                            Montant intégral
                                        </span>
                                        <strong className="mt-2 block text-base">
                                            {money(
                                                preview.amount,
                                                preview.currency,
                                            )}
                                        </strong>
                                    </div>
                                </section>

                                <section className="rounded-xl border bg-muted/30 p-3.5">
                                    <h3 className="mb-2 text-xs font-black tracking-wide uppercase">
                                        Trajets concernés
                                    </h3>
                                    <ul className="space-y-1.5">
                                        {ticket.legs?.map((leg, index) => (
                                            <li
                                                key={`${leg.departureDate}-${leg.seatCode}-${index}`}
                                                className="flex flex-wrap items-center gap-x-2 text-xs"
                                            >
                                                <strong>
                                                    {leg.originCity} →{' '}
                                                    {leg.destinationCity}
                                                </strong>
                                                <span className="text-muted-foreground">
                                                    {leg.departureDate} à{' '}
                                                    {leg.departureTime} · Siège{' '}
                                                    {leg.seatCode}
                                                </span>
                                            </li>
                                        ))}
                                    </ul>
                                </section>

                                <fieldset disabled={busy}>
                                    <legend className="mb-2 flex items-center gap-2 font-bold">
                                        <Wallet className="size-4" />
                                        Destination du remboursement
                                        <span className="text-destructive">
                                            *
                                        </span>
                                    </legend>
                                    <div className="grid gap-3 sm:grid-cols-2">
                                        {preview.options.map((option) => {
                                            const meta =
                                                destinationMeta[option];
                                            const Icon = meta.icon;
                                            const selected =
                                                form.data.destination ===
                                                option;

                                            return (
                                                <button
                                                    key={option}
                                                    type="button"
                                                    aria-pressed={selected}
                                                    onClick={() => {
                                                        form.setData(
                                                            'destination',
                                                            option,
                                                        );
                                                        form.clearErrors(
                                                            'destination',
                                                        );
                                                        setSubmitError(null);
                                                    }}
                                                    className={cn(
                                                        'rounded-xl p-3.5 text-left transition hover:brightness-105 aria-pressed:ring-2 aria-pressed:ring-gold aria-pressed:ring-offset-2 aria-pressed:ring-offset-card',
                                                        meta.className,
                                                    )}
                                                >
                                                    <span className="flex items-center justify-between">
                                                        <Icon className="size-5" />
                                                        {selected && (
                                                            <span className="grid size-5 place-items-center rounded-full bg-white/95 text-kora">
                                                                <Check
                                                                    className="size-3.5"
                                                                    strokeWidth={
                                                                        3
                                                                    }
                                                                />
                                                            </span>
                                                        )}
                                                    </span>
                                                    <strong className="mt-2 block text-[15px]">
                                                        {meta.label}
                                                    </strong>
                                                    <span className="mt-1 block text-xs opacity-85">
                                                        {meta.description(
                                                            preview,
                                                        )}
                                                    </span>
                                                </button>
                                            );
                                        })}
                                    </div>
                                    {form.errors.destination && (
                                        <p className="mt-1 text-xs text-destructive">
                                            {form.errors.destination}
                                        </p>
                                    )}
                                </fieldset>

                                <div className="grid gap-4 sm:grid-cols-2">
                                    <div className="field">
                                        <label
                                            htmlFor="refund-reason"
                                            className="flex items-center gap-2 text-[13px] font-bold"
                                        >
                                            <CircleAlert className="size-4" />
                                            Motif
                                            <span className="text-destructive">
                                                *
                                            </span>
                                        </label>
                                        <select
                                            id="refund-reason"
                                            className="control w-full"
                                            required
                                            value={form.data.reason}
                                            onChange={(event) =>
                                                form.setData(
                                                    'reason',
                                                    event.target.value,
                                                )
                                            }
                                        >
                                            {Object.entries(
                                                preview.reasons,
                                            ).map(([value, label]) => (
                                                <option
                                                    key={value}
                                                    value={value}
                                                >
                                                    {label}
                                                </option>
                                            ))}
                                        </select>
                                        {form.errors.reason && (
                                            <small className="text-destructive">
                                                {form.errors.reason}
                                            </small>
                                        )}
                                    </div>
                                    <div className="field">
                                        <label
                                            htmlFor="refund-comment"
                                            className="flex items-center gap-2 text-[13px] font-bold"
                                        >
                                            <NotebookText className="size-4" />
                                            Commentaire interne
                                        </label>
                                        <input
                                            id="refund-comment"
                                            className="control w-full"
                                            maxLength={500}
                                            value={form.data.comment}
                                            onChange={(event) =>
                                                form.setData(
                                                    'comment',
                                                    event.target.value,
                                                )
                                            }
                                            placeholder="Note visible dans l’audit"
                                        />
                                        {form.errors.comment && (
                                            <small className="text-destructive">
                                                {form.errors.comment}
                                            </small>
                                        )}
                                    </div>
                                </div>

                                {external && (
                                    <section className="space-y-3 rounded-xl border border-slate-300 bg-slate-50 p-4 dark:border-slate-700 dark:bg-slate-950/40">
                                        <div className="field">
                                            <label
                                                htmlFor="provider-refund-reference"
                                                className="flex items-center gap-2 text-[13px] font-bold"
                                            >
                                                <Hash className="size-4" />
                                                Référence du remboursement
                                                fournisseur
                                                <span className="text-destructive">
                                                    *
                                                </span>
                                            </label>
                                            <input
                                                id="provider-refund-reference"
                                                className="control w-full font-mono"
                                                required
                                                maxLength={128}
                                                value={form.data.reference}
                                                onChange={(event) =>
                                                    form.setData(
                                                        'reference',
                                                        event.target.value,
                                                    )
                                                }
                                                placeholder="Référence relevée chez le fournisseur"
                                            />
                                            {form.errors.reference && (
                                                <small className="text-destructive">
                                                    {form.errors.reference}
                                                </small>
                                            )}
                                        </div>
                                        <label className="flex cursor-pointer items-start gap-3 rounded-xl border bg-card p-3">
                                            <input
                                                type="checkbox"
                                                className="mt-0.5 size-4 rounded border-input accent-[var(--kora)]"
                                                required
                                                checked={form.data.attested}
                                                onChange={(event) =>
                                                    form.setData(
                                                        'attested',
                                                        event.target.checked,
                                                    )
                                                }
                                            />
                                            <span className="flex items-start gap-2">
                                                <ShieldCheck className="mt-0.5 size-4 shrink-0 text-emerald-700" />
                                                <span>
                                                    J’atteste que le montant
                                                    réellement payé a déjà été
                                                    remboursé chez le
                                                    fournisseur.
                                                </span>
                                            </span>
                                        </label>
                                        {form.errors.attested && (
                                            <small className="block text-destructive">
                                                {form.errors.attested}
                                            </small>
                                        )}
                                    </section>
                                )}

                                <p className="rounded-xl border border-amber-300 bg-amber-50 p-3 text-xs leading-5 text-amber-950 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-100">
                                    L’annulation libère immédiatement les sièges
                                    de ce voyageur. Les autres voyageurs de la
                                    réservation sont conservés.
                                </p>
                            </>
                        )}

                        {(submitError || form.errors.quote) && (
                            <p role="alert" className="text-destructive">
                                {submitError ?? form.errors.quote}
                            </p>
                        )}
                    </div>

                    <footer className="flex flex-wrap justify-end gap-2 border-t bg-muted/40 px-5 py-4 sm:px-6">
                        <button
                            type="button"
                            className="btn btn-ghost"
                            disabled={busy}
                            onClick={onClose}
                        >
                            Retour à la fiche
                        </button>
                        <button
                            type="submit"
                            className="btn btn-danger"
                            disabled={!canSubmit || busy}
                        >
                            {form.processing ? (
                                <LoaderCircle className="size-4 animate-spin" />
                            ) : (
                                <AlertTriangle className="size-4" />
                            )}
                            {preview
                                ? `Confirmer et rembourser ${money(preview.amount, preview.currency)}`
                                : 'Confirmer le remboursement'}
                        </button>
                    </footer>
                </form>
            </DialogContent>
        </Dialog>
    );
}
