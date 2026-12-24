import type { HttpExceptionResponse } from '@inertiajs/core';
import { useHttp } from '@inertiajs/react';
import {
    AlertTriangle,
    CalendarDays,
    Check,
    CircleAlert,
    Hash,
    History,
    LoaderCircle,
    NotebookText,
    ShieldCheck,
    Ticket as TicketIcon,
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
import { firstError, responseMessage } from '@/lib/inertia-errors';
import { cn } from '@/lib/utils';
import {
    regularize,
    regularizeBatch,
    regularizePreview,
} from '@/routes/tickets';

type RegularizationPreview = {
    ticketUuid: string;
    shortCode: string;
    passengerName: string;
    payer: string;
    payerPhone: string | null;
    payerEmail: string | null;
    amount: number;
    currency: string;
    paymentMethod: string;
    paymentReference: string | null;
    daysSinceDeparture: number;
    commentRequired: boolean;
    reasons: Record<string, string>;
    quote: string;
};

type RegularizationResult = {
    reference: string;
    amount: number;
    currency: string;
    date: string | null;
};

type RegularizationBatchResult = {
    results: Array<{
        uuid: string;
        shortCode: string | null;
        ok: boolean;
        reference?: string;
        message?: string;
    }>;
    summary: { ok: number; failed: number };
};

type RegularizationPayload = {
    quote: string;
    reason: string;
    real_cancelled_at: string;
    reference: string;
    comment: string;
    attested: boolean;
    tickets?: string[];
};

export type RegularizationSummary = { ok: number; failed: number };

function money(amount: number, currency: string) {
    return `${new Intl.NumberFormat('fr-FR', {
        maximumFractionDigits: 0,
    }).format(amount)} ${currency}`;
}

function todayIso(): string {
    const today = new Date();

    return `${today.getFullYear()}-${String(today.getMonth() + 1).padStart(2, '0')}-${String(today.getDate()).padStart(2, '0')}`;
}

export function TicketRegularizationDialog({
    tickets,
    reasons,
    onClose,
    onCompleted,
}: {
    tickets: TicketDetailData[];
    reasons: Record<string, string>;
    onClose: () => void;
    onCompleted: (summary: RegularizationSummary) => void;
}) {
    const mode = tickets.length > 1 ? 'batch' : 'single';
    const previewRequest = useHttp<
        Record<string, never>,
        RegularizationPreview
    >({});
    const form = useHttp<
        RegularizationPayload,
        RegularizationResult | RegularizationBatchResult
    >({
        quote: '',
        reason: 'customer',
        real_cancelled_at: todayIso(),
        reference: '',
        comment: '',
        attested: false,
    });
    const [preview, setPreview] = useState<RegularizationPreview | null>(null);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [submitError, setSubmitError] = useState<string | null>(null);
    const [batchResult, setBatchResult] =
        useState<RegularizationBatchResult | null>(null);
    const requestedTicket = useRef<string | null>(null);

    const busy = previewRequest.processing || form.processing;
    const commentRequired =
        mode === 'single'
            ? (preview?.commentRequired ?? false)
            : tickets.some((ticket) => ticket.commentRequired);
    const canSubmit =
        !busy &&
        tickets.length > 0 &&
        form.data.reason !== '' &&
        form.data.real_cancelled_at !== '' &&
        form.data.attested &&
        (!commentRequired || form.data.comment.trim() !== '') &&
        (mode === 'batch' || preview !== null);
    const failedTickets = batchResult
        ? batchResult.results
              .filter((result) => !result.ok)
              .map((result) => tickets.find((t) => t.uuid === result.uuid))
              .filter(
                  (ticket): ticket is TicketDetailData => ticket !== undefined,
              )
        : [];

    const loadPreview = useCallback(() => {
        const ticket = tickets[0];

        if (!ticket) {
            return;
        }

        requestedTicket.current = ticket.uuid;
        setLoadError(null);
        void previewRequest
            .get(regularizePreview.url(ticket.uuid), {
                onSuccess: (response) => {
                    setPreview(response);
                    form.setData((data) => ({
                        ...data,
                        quote: response.quote,
                    }));
                },
                onHttpException: (response) => {
                    setLoadError(
                        responseMessage(
                            response,
                            'Impossible de préparer cette régularisation.',
                        ),
                    );
                },
            })
            .catch(() => undefined);
    }, [form, previewRequest, tickets]);

    useEffect(() => {
        if (
            mode === 'single' &&
            tickets[0] &&
            requestedTicket.current !== tickets[0].uuid
        ) {
            loadPreview();
        }
    }, [loadPreview, mode, tickets]);

    const submit = (
        event?: FormEvent<HTMLFormElement>,
        queue?: TicketDetailData[],
    ) => {
        event?.preventDefault();

        if (!canSubmit || form.processing) {
            return;
        }

        setSubmitError(null);
        setBatchResult(null);

        const targets = queue ?? tickets;

        form.transform((data) => {
            const payload = {
                ...data,
                comment: data.comment.trim(),
                reference: data.reference.trim(),
            };

            return mode === 'batch'
                ? { ...payload, tickets: targets.map((ticket) => ticket.uuid) }
                : payload;
        });

        const options = {
            onSuccess: (
                response: RegularizationResult | RegularizationBatchResult,
            ) => {
                if ('summary' in response) {
                    setBatchResult(response);

                    if (response.summary.failed === 0) {
                        onCompleted(response.summary);
                    }

                    return;
                }

                onCompleted({ ok: 1, failed: 0 });
            },
            onError: (errors: Record<string, string | string[]>) => {
                setSubmitError(
                    firstError(errors) ??
                        'Les informations transmises sont refusées.',
                );
            },
            onHttpException: (response: HttpExceptionResponse) => {
                setSubmitError(
                    responseMessage(
                        response,
                        'La régularisation n’a pas abouti. Rechargez la fiche avant tout nouvel essai.',
                    ),
                );
            },
        };

        if (mode === 'batch') {
            void form
                .post(regularizeBatch.url(), options)
                .catch(() => undefined);
        } else {
            void form
                .post(regularize.url(tickets[0].uuid), options)
                .catch(() => undefined);
        }
    };

    const retryFailed = () => {
        if (failedTickets.length === 0) {
            return;
        }

        setBatchResult(null);
        submit(undefined, failedTickets);
    };

    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open && !busy) {
                    if (batchResult) {
                        onCompleted(batchResult.summary);

                        return;
                    }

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
                    <span className="grid size-11 shrink-0 place-items-center rounded-xl bg-gold text-kora">
                        <History className="size-5" />
                    </span>
                    <div>
                        <DialogTitle className="text-xl font-extrabold tracking-tight">
                            {mode === 'batch'
                                ? `Régulariser ${tickets.length} annulations passées`
                                : 'Régulariser une annulation passée'}
                        </DialogTitle>
                        <DialogDescription className="mt-1 break-words">
                            {mode === 'batch'
                                ? 'Un même motif et une même date réelle pour les billets sélectionnés.'
                                : `Billet ${tickets[0]?.shortCode ?? ''} · ${tickets[0]?.passengerName ?? ''}`}
                        </DialogDescription>
                    </div>
                </header>

                <form
                    className="flex min-h-0 flex-1 flex-col"
                    onSubmit={submit}
                >
                    <div className="space-y-4 overflow-y-auto p-4 text-[13px] sm:px-6 sm:py-5">
                        <div className="flex items-start gap-3 rounded-xl border border-gold/40 bg-gold/5 p-3.5">
                            <ShieldCheck className="mt-0.5 size-5 shrink-0 text-gold" />
                            <p className="text-xs leading-5 text-foreground">
                                Aucun mouvement de caisse ni crédit Wallet. La
                                déduction d’annulation est reconnue sur la
                                période courante.
                            </p>
                        </div>

                        {previewRequest.processing && mode === 'single' && (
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
                                    onClick={loadPreview}
                                >
                                    Réessayer
                                </button>
                            </div>
                        )}

                        {mode === 'single' && preview && (
                            <>
                                <section className="grid gap-3 sm:grid-cols-3">
                                    <div className="rounded-xl border bg-muted/40 p-3">
                                        <span className="flex items-center gap-1.5 text-[0.625rem] font-bold tracking-wider text-muted-foreground uppercase">
                                            <User className="size-3.5" />
                                            Voyageur
                                        </span>
                                        <strong className="mt-2 block">
                                            {preview.passengerName}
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
                                    </div>
                                    <div className="rounded-xl border bg-muted/40 p-3">
                                        <span className="flex items-center gap-1.5 text-[0.625rem] font-bold tracking-wider text-muted-foreground uppercase">
                                            <TicketIcon className="size-3.5" />
                                            Montant reconnu
                                        </span>
                                        <strong className="mt-2 block text-base">
                                            {money(
                                                preview.amount,
                                                preview.currency,
                                            )}
                                        </strong>
                                    </div>
                                </section>

                                {tickets[0]?.legs &&
                                    tickets[0].legs.length > 0 && (
                                        <section className="rounded-xl border bg-muted/30 p-3.5">
                                            <h3 className="mb-2 text-xs font-black tracking-wide uppercase">
                                                Trajet concerné
                                            </h3>
                                            <ul className="space-y-1.5">
                                                {tickets[0].legs.map(
                                                    (leg, index) => (
                                                        <li
                                                            key={`${leg.departureDate}-${leg.seatCode}-${index}`}
                                                            className="flex flex-wrap items-center gap-x-2 text-xs"
                                                        >
                                                            <strong>
                                                                {leg.originCity}{' '}
                                                                →{' '}
                                                                {
                                                                    leg.destinationCity
                                                                }
                                                            </strong>
                                                            <span className="text-muted-foreground">
                                                                {
                                                                    leg.departureDate
                                                                }{' '}
                                                                à{' '}
                                                                {
                                                                    leg.departureTime
                                                                }{' '}
                                                                · Siège{' '}
                                                                {leg.seatCode}
                                                            </span>
                                                        </li>
                                                    ),
                                                )}
                                            </ul>
                                        </section>
                                    )}
                            </>
                        )}

                        {mode === 'batch' && (
                            <section className="rounded-xl border bg-muted/30 p-3.5">
                                <h3 className="mb-2 text-xs font-black tracking-wide uppercase">
                                    Billets sélectionnés
                                </h3>
                                <ul className="space-y-1.5">
                                    {tickets.map((ticket) => (
                                        <li
                                            key={ticket.uuid}
                                            className="flex flex-wrap items-center justify-between gap-2 rounded-lg border bg-card px-3 py-2"
                                        >
                                            <span className="font-mono text-xs font-black">
                                                {ticket.shortCode}
                                            </span>
                                            <span className="text-xs text-muted-foreground">
                                                {ticket.passengerName}
                                            </span>
                                            <span className="font-mono text-xs font-bold">
                                                {ticket.amountLabel}
                                            </span>
                                        </li>
                                    ))}
                                </ul>
                                {tickets.some(
                                    (ticket) => ticket.commentRequired,
                                ) && (
                                    <p className="mt-2 text-xs font-bold text-amber-700 dark:text-amber-300">
                                        Au moins un billet a plus de 30 jours :
                                        le commentaire est obligatoire.
                                    </p>
                                )}
                            </section>
                        )}

                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="field">
                                <label
                                    htmlFor="regularize-reason"
                                    className="flex items-center gap-2 text-[13px] font-bold"
                                >
                                    <CircleAlert className="size-4" />
                                    Motif
                                    <span className="text-destructive">*</span>
                                </label>
                                <select
                                    id="regularize-reason"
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
                                    {Object.entries(reasons).map(
                                        ([value, label]) => (
                                            <option key={value} value={value}>
                                                {label}
                                            </option>
                                        ),
                                    )}
                                </select>
                                {form.errors.reason && (
                                    <small className="text-destructive">
                                        {form.errors.reason}
                                    </small>
                                )}
                            </div>
                            <div className="field">
                                <label
                                    htmlFor="regularize-real-date"
                                    className="flex items-center gap-2 text-[13px] font-bold"
                                >
                                    <CalendarDays className="size-4" />
                                    Date réelle de l’annulation
                                    <span className="text-destructive">*</span>
                                </label>
                                <input
                                    id="regularize-real-date"
                                    type="date"
                                    className="control w-full"
                                    required
                                    max={todayIso()}
                                    value={form.data.real_cancelled_at}
                                    onChange={(event) =>
                                        form.setData(
                                            'real_cancelled_at',
                                            event.target.value,
                                        )
                                    }
                                />
                                {form.errors.real_cancelled_at && (
                                    <small className="text-destructive">
                                        {form.errors.real_cancelled_at}
                                    </small>
                                )}
                            </div>
                        </div>

                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="field">
                                <label
                                    htmlFor="regularize-reference"
                                    className="flex items-center gap-2 text-[13px] font-bold"
                                >
                                    <Hash className="size-4" />
                                    Référence du remboursement
                                </label>
                                <input
                                    id="regularize-reference"
                                    className="control w-full font-mono"
                                    maxLength={128}
                                    value={form.data.reference}
                                    onChange={(event) =>
                                        form.setData(
                                            'reference',
                                            event.target.value,
                                        )
                                    }
                                    placeholder="Reçu, voucher ou référence interne"
                                />
                                {form.errors.reference && (
                                    <small className="text-destructive">
                                        {form.errors.reference}
                                    </small>
                                )}
                            </div>
                            <div className="field">
                                <label
                                    htmlFor="regularize-comment"
                                    className="flex items-center gap-2 text-[13px] font-bold"
                                >
                                    <NotebookText className="size-4" />
                                    Commentaire interne
                                    {commentRequired && (
                                        <span className="text-destructive">
                                            *
                                        </span>
                                    )}
                                </label>
                                <input
                                    id="regularize-comment"
                                    className="control w-full"
                                    maxLength={500}
                                    required={commentRequired}
                                    value={form.data.comment}
                                    onChange={(event) =>
                                        form.setData(
                                            'comment',
                                            event.target.value,
                                        )
                                    }
                                    placeholder={
                                        commentRequired
                                            ? 'Obligatoire au-delà de 30 jours'
                                            : 'Note visible dans l’audit'
                                    }
                                />
                                {form.errors.comment && (
                                    <small className="text-destructive">
                                        {form.errors.comment}
                                    </small>
                                )}
                            </div>
                        </div>

                        <label className="flex items-start gap-2.5 rounded-xl border border-gold/40 bg-gold/5 p-3.5">
                            <input
                                type="checkbox"
                                className="mt-0.5 size-4 accent-[var(--kora)]"
                                checked={form.data.attested}
                                onChange={(event) =>
                                    form.setData(
                                        'attested',
                                        event.target.checked,
                                    )
                                }
                            />
                            <span className="text-xs leading-5 text-foreground">
                                Je confirme que le remboursement a déjà été
                                effectué hors plateforme (espèces au guichet,
                                arrangement local).
                            </span>
                        </label>

                        {submitError && (
                            <div className="flex items-start gap-2 rounded-xl border border-destructive/30 bg-destructive/10 p-3.5">
                                <AlertTriangle className="mt-0.5 size-4 shrink-0 text-destructive" />
                                <p className="text-xs font-bold text-destructive">
                                    {submitError}
                                </p>
                            </div>
                        )}

                        {batchResult && (
                            <section className="space-y-3 rounded-xl border p-3.5">
                                <p
                                    className={cn(
                                        'text-sm font-black',
                                        batchResult.summary.failed === 0
                                            ? 'text-emerald-700 dark:text-emerald-300'
                                            : 'text-amber-700 dark:text-amber-300',
                                    )}
                                >
                                    {batchResult.summary.ok} billet(s)
                                    régularisé(s)
                                    {batchResult.summary.failed > 0
                                        ? `, ${batchResult.summary.failed} refusé(s)`
                                        : ''}
                                </p>
                                <ul className="space-y-1.5">
                                    {batchResult.results.map((result) => (
                                        <li
                                            key={result.uuid}
                                            className="flex flex-wrap items-center justify-between gap-2 rounded-lg border bg-card px-3 py-2"
                                        >
                                            <span className="font-mono text-xs font-black">
                                                {result.shortCode ??
                                                    result.uuid}
                                            </span>
                                            <span
                                                className={cn(
                                                    'text-xs font-bold',
                                                    result.ok
                                                        ? 'text-emerald-700 dark:text-emerald-300'
                                                        : 'text-destructive',
                                                )}
                                            >
                                                {result.ok
                                                    ? 'Régularisé'
                                                    : result.message}
                                            </span>
                                        </li>
                                    ))}
                                </ul>
                                <div className="flex flex-wrap justify-end gap-2">
                                    {failedTickets.length > 0 && (
                                        <button
                                            type="button"
                                            className="btn btn-ghost"
                                            disabled={form.processing}
                                            onClick={retryFailed}
                                        >
                                            Réessayer les échecs
                                        </button>
                                    )}
                                    <button
                                        type="button"
                                        className="btn btn-primary"
                                        onClick={() =>
                                            onCompleted(batchResult.summary)
                                        }
                                    >
                                        <Check className="size-4" />
                                        Fermer
                                    </button>
                                </div>
                            </section>
                        )}
                    </div>

                    <footer className="flex items-center justify-end gap-2 border-t bg-muted/20 px-4 py-3 sm:px-6">
                        <button
                            type="button"
                            className="btn btn-ghost"
                            disabled={busy}
                            onClick={() =>
                                batchResult
                                    ? onCompleted(batchResult.summary)
                                    : onClose()
                            }
                        >
                            Fermer
                        </button>
                        <button
                            type="submit"
                            className="btn btn-primary"
                            disabled={!canSubmit}
                        >
                            {busy ? (
                                <LoaderCircle className="size-4 animate-spin" />
                            ) : (
                                <History className="size-4" />
                            )}
                            <span>
                                {mode === 'batch'
                                    ? 'Régulariser la sélection'
                                    : 'Régulariser le billet'}
                            </span>
                        </button>
                    </footer>
                </form>
            </DialogContent>
        </Dialog>
    );
}
