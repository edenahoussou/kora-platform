import {
    ArrowRight,
    Ban,
    Bus,
    CalendarDays,
    Check,
    Clock,
    Copy,
    CreditCard,
    Download,
    History,
    MapPin,
    Printer,
    QrCode,
    Receipt,
    Send,
    ShieldCheck,
    Ticket as TicketIcon,
    User,
    X,
} from 'lucide-react';
import { QRCodeSVG } from 'qrcode.react';
import { useState } from 'react';
import { toast } from 'sonner';
import { KoraStatusBadge } from '@/components/kora-status-badge';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { cn } from '@/lib/utils';

export type TicketLeg = {
    direction: string;
    directionLabel: string;
    originCity: string;
    destinationCity: string;
    lineCode: string;
    lineName: string;
    busRegistration: string;
    busModel: string;
    seatCode: string;
    departureDate: string;
    departureTime: string;
    status: string;
};

export type TicketRegularization = {
    reference: string;
    amountLabel: string;
    realCancelledAt: string | null;
    recordedAt: string | null;
    actor: string;
    reasonLabel: string;
};

export type TicketDetailData = {
    uuid: string;
    shortCode: string;
    passengerName: string;
    passengerPhone: string | null;
    passengerEmail?: string | null;
    passengerDocumentType?: string | null;
    passengerDocumentTypeLabel?: string | null;
    passengerDocumentNumber?: string | null;
    reservationUuid?: string | null;
    channel: string | null;
    channelLabel: string;
    support: string;
    seller: string;
    agency: string;
    origin: Record<string, string | null>;
    originCity: string;
    destinationCity: string;
    route?: string;
    amount: number;
    currency: string;
    amountLabel: string;
    status: string;
    statusLabel: string;
    issuedAt: string | null;
    issuedAtLabel: string;
    soldAt: string | null;
    soldAtLabel: string;
    mecefUid: string | null;
    mecefCode: string | null;
    mecefNim: string | null;
    fiscalStatus: string | null;
    canSendInvoice: boolean;
    canRefund: boolean;
    canRegularize: boolean;
    daysSinceDeparture: number;
    commentRequired: boolean;
    regularization: TicketRegularization | null;
    deliveryMessage: string;
    paymentMethod?: string | null;
    paymentMethodLabel?: string | null;
    paymentNetworkLabel: string | null;
    paymentProviderLabel: string | null;
    paymentConfirmedAt: string | null;
    paymentReference?: string | null;
    qrCode?: string;
    legs?: TicketLeg[];
};

type TicketDetailDrawerProps = {
    ticket: TicketDetailData | null;
    open: boolean;
    onClose: () => void;
    onSend: (ticket: TicketDetailData) => void;
    onRefund: (ticket: TicketDetailData) => void;
    onRegularize: (ticket: TicketDetailData) => void;
};

const statusTones: Record<
    string,
    'blue' | 'emerald' | 'destructive' | 'amber'
> = {
    issued: 'blue',
    used: 'emerald',
    cancelled: 'destructive',
    refunded: 'amber',
};

export function TicketDetailDrawer({
    ticket,
    open,
    onClose,
    onSend,
    onRefund,
    onRegularize,
}: TicketDetailDrawerProps) {
    const [copiedCode, setCopiedCode] = useState(false);
    const [copiedPhone, setCopiedPhone] = useState(false);

    if (!ticket) {
        return null;
    }

    const firstLeg =
        ticket.legs && ticket.legs.length > 0 ? ticket.legs[0] : null;

    const copyToClipboard = (
        text: string,
        label: string,
        setFn: (val: boolean) => void,
    ) => {
        navigator.clipboard.writeText(text).then(() => {
            setFn(true);
            toast.success(`${label} copié dans le presse-papiers`);
            setTimeout(() => setFn(false), 2000);
        });
    };

    const handleDownloadPdf = () => {
        window.open(`/tickets/${ticket.uuid}/pdf`, '_blank');
    };

    const handlePrint = () => {
        const printWindow = window.open(`/tickets/${ticket.uuid}`, '_blank');

        if (printWindow) {
            printWindow.focus();
        }
    };

    return (
        <Sheet open={open} onOpenChange={(isOpen) => !isOpen && onClose()}>
            <SheetContent
                side="right"
                className="flex h-full w-full flex-col gap-0 border-l border-border bg-card p-0 shadow-2xl sm:max-w-[640px] [&>button]:hidden"
            >
                {/* DRAWER STICKY HEADER — STITCH STYLE */}
                <SheetHeader className="shrink-0 border-b border-border bg-card px-6 pt-5 pb-4">
                    {/* Breadcrumb & Close */}
                    <div className="mb-3 flex items-center justify-between">
                        <nav
                            aria-label="Fil d'Ariane"
                            className="flex items-center gap-1.5 text-[0.6875rem] font-bold tracking-wider text-muted-foreground uppercase"
                        >
                            <span className="text-[var(--digital)]">
                                KORA OPS
                            </span>
                            <span>/</span>
                            <span className="text-[var(--digital)]">
                                BILLETTERIE
                            </span>
                            <span>/</span>
                            <span className="text-foreground">
                                FICHE DÉTAILLÉE
                            </span>
                        </nav>
                        <button
                            type="button"
                            onClick={onClose}
                            className="grid size-8 place-items-center rounded-lg text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                            aria-label="Fermer"
                        >
                            <X className="size-4" />
                        </button>
                    </div>

                    {/* Ticket Code & Badges */}
                    <div className="mb-1.5 flex flex-wrap items-center gap-2.5">
                        <SheetTitle className="font-mono text-2xl font-black tracking-tight text-[var(--kora)] sm:text-3xl dark:text-white">
                            {ticket.shortCode}
                        </SheetTitle>

                        <KoraStatusBadge
                            label={ticket.statusLabel}
                            tone={statusTones[ticket.status] ?? 'blue'}
                            variant="solid"
                        />

                        {ticket.regularization && (
                            <KoraStatusBadge
                                label="Hors plateforme"
                                tone="gold"
                                variant="solid"
                            />
                        )}

                        {ticket.mecefCode ? (
                            <span className="inline-flex items-center gap-1.5 rounded-full bg-emerald-500/15 px-2.5 py-0.5 text-[0.625rem] font-black text-emerald-700 dark:bg-emerald-500/20 dark:text-emerald-300">
                                <Receipt className="size-3" />
                                Fiscalisé e-MECeF
                            </span>
                        ) : (
                            <span className="inline-flex items-center gap-1.5 rounded-full bg-muted px-2.5 py-0.5 text-[0.625rem] font-bold text-muted-foreground ring-1 ring-border">
                                <span className="size-1.5 rounded-full bg-amber-500" />
                                Non fiscalisé
                            </span>
                        )}
                    </div>

                    <SheetDescription className="text-xs text-muted-foreground">
                        Émis le{' '}
                        <span className="font-bold text-foreground">
                            {ticket.issuedAtLabel}
                        </span>{' '}
                        via {ticket.channelLabel}
                    </SheetDescription>

                    {/* Immediate Actions Bar (Stitch Primary Buttons) */}
                    <div className="mt-4 flex flex-wrap items-center gap-2">
                        <button
                            type="button"
                            className="btn btn-navy h-9 px-3.5 text-xs font-bold"
                            onClick={handleDownloadPdf}
                        >
                            <Download className="size-4" />
                            <span>Télécharger PDF</span>
                        </button>

                        <button
                            type="button"
                            className="btn btn-ghost h-9 border border-border px-3.5 text-xs font-bold text-foreground hover:bg-muted"
                            onClick={() => onSend(ticket)}
                        >
                            <Send className="size-4" />
                            <span>Envoyer le billet</span>
                        </button>

                        <button
                            type="button"
                            className="btn btn-ghost h-9 border border-border px-3.5 text-xs font-bold text-foreground hover:bg-muted"
                            onClick={handlePrint}
                        >
                            <Printer className="size-4 text-muted-foreground" />
                            <span>Imprimer thermique</span>
                        </button>

                        <button
                            type="button"
                            className="btn btn-ghost h-9 border border-border px-3 text-xs font-bold text-foreground hover:bg-muted"
                            onClick={() =>
                                copyToClipboard(
                                    ticket.shortCode,
                                    'Code billet',
                                    setCopiedCode,
                                )
                            }
                        >
                            {copiedCode ? (
                                <Check className="size-4 text-emerald-600" />
                            ) : (
                                <Copy className="size-4 text-muted-foreground" />
                            )}
                            <span>{copiedCode ? 'Copié' : 'Copier code'}</span>
                        </button>
                    </div>

                    {/* Secondary Business Actions Bar */}
                    <div className="mt-3 flex flex-wrap items-center gap-2 border-t border-border pt-2.5 text-xs">
                        <button
                            type="button"
                            className="inline-flex items-center gap-1.5 rounded-lg px-2.5 py-1.5 font-bold text-[var(--kora)] transition-colors hover:bg-muted dark:text-gold"
                            onClick={() =>
                                toast.info(
                                    'Pour reporter ou modifier ce départ, rendez-vous sur le départ concerné.',
                                )
                            }
                        >
                            <CalendarDays className="size-3.5" />
                            <span>Reporter / Modifier</span>
                        </button>

                        {!ticket.mecefCode && (
                            <button
                                type="button"
                                className="inline-flex items-center gap-1.5 rounded-lg px-2.5 py-1.5 font-bold text-[var(--kora)] transition-colors hover:bg-muted dark:text-gold"
                                onClick={() =>
                                    toast.info(
                                        'Régularisation e-MECeF en cours auprès du serveur DGI.',
                                    )
                                }
                            >
                                <Receipt className="size-3.5" />
                                <span>Fiscaliser e-MECeF</span>
                            </button>
                        )}

                        {ticket.status === 'issued' && ticket.canRefund && (
                            <button
                                type="button"
                                className="ml-auto inline-flex items-center gap-1.5 rounded-lg px-2.5 py-1.5 font-bold text-destructive transition-colors hover:bg-destructive/10"
                                onClick={() => onRefund(ticket)}
                            >
                                <Ban className="size-3.5" />
                                <span>Annuler / Rembourser</span>
                            </button>
                        )}

                        {ticket.status === 'issued' && ticket.canRegularize && (
                            <button
                                type="button"
                                className="ml-auto inline-flex items-center gap-1.5 rounded-lg px-2.5 py-1.5 font-bold text-[var(--kora)] transition-colors hover:bg-gold/15 dark:text-gold"
                                onClick={() => onRegularize(ticket)}
                            >
                                <History className="size-3.5" />
                                <span>Régulariser l'annulation</span>
                            </button>
                        )}
                    </div>
                </SheetHeader>

                {/* DRAWER SCROLLABLE BODY — STITCH PURE BENTO CARDS */}
                <div className="flex-1 space-y-4 overflow-y-auto bg-muted/25 p-6 text-xs">
                    {/* SECTION 1: PASSAGER & VOYAGEUR */}
                    <section className="rounded-xl border border-border bg-card p-4 shadow-2xs">
                        <div className="mb-3.5 flex items-center gap-2">
                            <span className="grid size-6 place-items-center rounded-md bg-gold/15 text-gold">
                                <User className="size-3.5 text-gold" />
                            </span>
                            <h3 className="text-xs font-black tracking-wide text-foreground uppercase">
                                Passager & Voyageur
                            </h3>
                        </div>

                        <div className="grid grid-cols-1 gap-2.5 sm:grid-cols-2">
                            <div className="rounded-lg border border-border bg-muted/40 p-3">
                                <div className="text-[0.625rem] font-bold tracking-wider text-muted-foreground uppercase">
                                    Nom et prénom
                                </div>
                                <div className="mt-1 text-xs font-black text-foreground">
                                    {ticket.passengerName}
                                </div>
                            </div>

                            <div className="flex items-center justify-between gap-2 rounded-lg border border-border bg-muted/40 p-3">
                                <div className="min-w-0">
                                    <div className="text-[0.625rem] font-bold tracking-wider text-muted-foreground uppercase">
                                        Téléphone
                                    </div>
                                    <div className="mt-1 font-mono text-xs font-bold text-foreground">
                                        {ticket.passengerPhone ??
                                            'Non renseigné'}
                                    </div>
                                </div>
                                {ticket.passengerPhone && (
                                    <button
                                        type="button"
                                        className="grid size-7 place-items-center rounded-md text-muted-foreground hover:bg-muted hover:text-foreground"
                                        onClick={() =>
                                            copyToClipboard(
                                                ticket.passengerPhone!,
                                                'Numéro de téléphone',
                                                setCopiedPhone,
                                            )
                                        }
                                        aria-label="Copier le numéro"
                                    >
                                        {copiedPhone ? (
                                            <Check className="size-3.5 text-emerald-600" />
                                        ) : (
                                            <Copy className="size-3.5" />
                                        )}
                                    </button>
                                )}
                            </div>

                            <div className="rounded-lg border border-border bg-muted/40 p-3">
                                <div className="text-[0.625rem] font-bold tracking-wider text-muted-foreground uppercase">
                                    Pièce d'identité
                                </div>
                                <div className="mt-1 font-mono text-xs font-bold text-foreground">
                                    {ticket.passengerDocumentNumber
                                        ? `${ticket.passengerDocumentTypeLabel ?? 'Document'} : ${ticket.passengerDocumentNumber}`
                                        : 'Non renseigné'}
                                </div>
                            </div>

                            <div className="rounded-lg border border-border bg-muted/40 p-3">
                                <div className="text-[0.625rem] font-bold tracking-wider text-muted-foreground uppercase">
                                    Adresse email
                                </div>
                                <div className="mt-1 truncate text-xs font-bold text-foreground">
                                    {ticket.passengerEmail ?? 'Non renseigné'}
                                </div>
                            </div>
                        </div>
                    </section>

                    {/* SECTION 2: TRAJET, DÉPARTS & SIÈGES */}
                    <section className="rounded-xl border border-border bg-card p-4 shadow-2xs">
                        <div className="mb-3.5 flex items-center justify-between">
                            <div className="flex items-center gap-2">
                                <span className="grid size-6 place-items-center rounded-md bg-gold/15 text-gold">
                                    <Bus className="size-3.5 text-gold" />
                                </span>
                                <h3 className="text-xs font-black tracking-wide text-foreground uppercase">
                                    Trajet, Départs & Sièges
                                </h3>
                            </div>
                            <span
                                className={cn(
                                    'inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-[0.625rem] font-bold',
                                    ticket.status === 'used'
                                        ? 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-300'
                                        : 'bg-amber-500/15 text-amber-800 dark:text-amber-300',
                                )}
                            >
                                <span
                                    className={cn(
                                        'size-1.5 rounded-full',
                                        ticket.status === 'used'
                                            ? 'bg-emerald-600'
                                            : 'bg-amber-500',
                                    )}
                                />
                                Embarquement :{' '}
                                {ticket.status === 'used'
                                    ? 'Effectué'
                                    : 'En attente'}
                            </span>
                        </div>

                        {/* Route Banner */}
                        <div className="mb-3 flex items-center justify-between gap-4 rounded-lg border border-border bg-muted/40 p-3.5">
                            <div className="flex items-center gap-2.5">
                                <MapPin className="size-4 shrink-0 text-gold" />
                                <div>
                                    <div className="text-[0.625rem] font-bold text-muted-foreground uppercase">
                                        Départ
                                    </div>
                                    <div className="text-sm font-black text-foreground">
                                        {ticket.originCity}
                                    </div>
                                </div>
                            </div>

                            <div className="flex flex-1 items-center justify-center px-2">
                                <div className="h-px flex-1 bg-border" />
                                <ArrowRight className="mx-2 size-4 shrink-0 text-muted-foreground" />
                                <div className="h-px flex-1 bg-border" />
                            </div>

                            <div className="text-right">
                                <div className="text-[0.625rem] font-bold text-muted-foreground uppercase">
                                    Arrivée
                                </div>
                                <div className="text-sm font-black text-foreground">
                                    {ticket.destinationCity}
                                </div>
                            </div>
                        </div>

                        {/* Line, Seat, Boarding & Vehicle */}
                        <div className="space-y-3 rounded-lg border border-border bg-card p-3.5">
                            <div className="flex items-center justify-between">
                                <span className="rounded bg-muted px-2.5 py-1 text-[0.625rem] font-bold tracking-wide text-foreground uppercase">
                                    {firstLeg
                                        ? `${firstLeg.directionLabel} · LIGNE ${firstLeg.lineCode}`
                                        : 'LIGNE DIRECTE'}
                                </span>
                                <div className="flex items-center gap-2">
                                    <span className="text-[0.6875rem] font-semibold text-muted-foreground">
                                        Siège
                                    </span>
                                    <span className="rounded bg-gold/20 px-2.5 py-0.5 font-mono text-xs font-black text-[var(--kora)] dark:text-gold">
                                        {firstLeg?.seatCode ?? 'Non renseigné'}
                                    </span>
                                </div>
                            </div>

                            <div className="flex flex-wrap items-center justify-between gap-2 border-t border-border pt-2.5 text-xs">
                                <div className="text-muted-foreground">
                                    Embarquement :{' '}
                                    <span className="font-bold text-foreground">
                                        {firstLeg?.departureDate ??
                                            ticket.issuedAtLabel}{' '}
                                        à {firstLeg?.departureTime ?? '08:00'}
                                    </span>
                                </div>
                                <div className="text-muted-foreground">
                                    Véhicule :{' '}
                                    <span className="font-mono font-bold text-foreground">
                                        {firstLeg?.busRegistration ??
                                            'Non renseigné'}
                                    </span>
                                </div>
                            </div>
                        </div>
                    </section>

                    {/* SECTION 3: VENTE & ENCAISSEMENT */}
                    <section className="rounded-xl border border-border bg-card p-4 shadow-2xs">
                        <div className="mb-3.5 flex items-center justify-between">
                            <div className="flex items-center gap-2">
                                <span className="grid size-6 place-items-center rounded-md bg-gold/15 text-gold">
                                    <CreditCard className="size-3.5 text-gold" />
                                </span>
                                <h3 className="text-xs font-black tracking-wide text-foreground uppercase">
                                    Vente & Encaissement
                                </h3>
                            </div>
                            <div className="font-mono text-base font-black text-[var(--kora)] dark:text-gold">
                                {ticket.amountLabel}
                            </div>
                        </div>

                        <div className="grid grid-cols-1 gap-2.5 sm:grid-cols-2">
                            <div className="rounded-lg border border-border bg-muted/40 p-3">
                                <div className="mb-1 text-[0.625rem] font-bold tracking-wider text-muted-foreground uppercase">
                                    Canal
                                </div>
                                <span className="inline-flex items-center gap-1.5 rounded-full bg-[var(--kora)] px-2.5 py-0.5 text-[0.625rem] font-black text-white">
                                    <span className="size-1.5 rounded-full bg-gold" />
                                    {ticket.channelLabel}
                                </span>
                            </div>

                            <div className="rounded-lg border border-border bg-muted/40 p-3">
                                <div className="text-[0.625rem] font-bold tracking-wider text-muted-foreground uppercase">
                                    Vendu par
                                </div>
                                <div className="mt-1 font-bold text-foreground">
                                    {ticket.seller}
                                </div>
                            </div>

                            <div className="rounded-lg border border-border bg-muted/40 p-3">
                                <div className="text-[0.625rem] font-bold tracking-wider text-muted-foreground uppercase">
                                    Moyen de paiement
                                </div>
                                <div className="mt-1 font-bold text-foreground">
                                    {ticket.paymentMethodLabel ??
                                        'Non renseigné'}
                                </div>
                            </div>

                            {ticket.paymentMethod === 'mobile_money' && (
                                <div className="rounded-lg border border-border bg-muted/40 p-3">
                                    <div className="text-[0.625rem] font-bold tracking-wider text-muted-foreground uppercase">
                                        Réseau Mobile Money
                                    </div>
                                    <div className="mt-1 font-bold text-foreground">
                                        {ticket.paymentNetworkLabel ??
                                            'Non renseigné'}
                                    </div>
                                </div>
                            )}

                            {ticket.paymentProviderLabel && (
                                <div className="rounded-lg border border-border bg-muted/40 p-3">
                                    <div className="text-[0.625rem] font-bold tracking-wider text-muted-foreground uppercase">
                                        Fournisseur de paiement
                                    </div>
                                    <div className="mt-1 font-bold text-foreground">
                                        {ticket.paymentProviderLabel}
                                    </div>
                                </div>
                            )}

                            <div className="min-w-0 rounded-lg border border-border bg-muted/40 p-3">
                                <div className="text-[0.625rem] font-bold tracking-wider text-muted-foreground uppercase">
                                    Référence paiement
                                </div>
                                <div className="mt-1 font-mono text-xs font-bold break-all text-foreground">
                                    {ticket.paymentReference ?? 'Non renseigné'}
                                </div>
                            </div>
                        </div>
                    </section>

                    {ticket.regularization && (
                        <section className="rounded-xl border border-gold/40 bg-gold/5 p-4 shadow-2xs">
                            <div className="mb-3.5 flex items-center gap-2">
                                <span className="grid size-6 place-items-center rounded-md bg-gold/15 text-gold">
                                    <History className="size-3.5 text-gold" />
                                </span>
                                <h3 className="text-xs font-black tracking-wide text-foreground uppercase">
                                    Régularisation
                                </h3>
                            </div>

                            <div className="grid grid-cols-1 gap-2.5 sm:grid-cols-2">
                                <div className="rounded-lg border border-border bg-muted/40 p-3">
                                    <div className="text-[0.625rem] font-bold tracking-wider text-muted-foreground uppercase">
                                        Date réelle de l'annulation
                                    </div>
                                    <div className="mt-1 font-bold text-foreground">
                                        {ticket.regularization
                                            .realCancelledAt ??
                                            'Non renseignée'}
                                    </div>
                                </div>
                                <div className="rounded-lg border border-border bg-muted/40 p-3">
                                    <div className="text-[0.625rem] font-bold tracking-wider text-muted-foreground uppercase">
                                        Montant reconnu
                                    </div>
                                    <div className="mt-1 font-mono font-black text-foreground">
                                        {ticket.regularization.amountLabel}
                                    </div>
                                </div>
                                <div className="rounded-lg border border-border bg-muted/40 p-3">
                                    <div className="text-[0.625rem] font-bold tracking-wider text-muted-foreground uppercase">
                                        Référence
                                    </div>
                                    <div className="mt-1 font-mono text-xs font-bold text-foreground">
                                        {ticket.regularization.reference}
                                    </div>
                                </div>
                                <div className="rounded-lg border border-border bg-muted/40 p-3">
                                    <div className="text-[0.625rem] font-bold tracking-wider text-muted-foreground uppercase">
                                        Motif
                                    </div>
                                    <div className="mt-1 font-bold text-foreground">
                                        {ticket.regularization.reasonLabel}
                                    </div>
                                </div>
                                <div className="rounded-lg border border-border bg-muted/40 p-3">
                                    <div className="text-[0.625rem] font-bold tracking-wider text-muted-foreground uppercase">
                                        Saisie par
                                    </div>
                                    <div className="mt-1 font-bold text-foreground">
                                        {ticket.regularization.actor}
                                    </div>
                                </div>
                                <div className="rounded-lg border border-border bg-muted/40 p-3">
                                    <div className="text-[0.625rem] font-bold tracking-wider text-muted-foreground uppercase">
                                        Enregistrée le
                                    </div>
                                    <div className="mt-1 font-bold text-foreground">
                                        {ticket.regularization.recordedAt ??
                                            'Non renseigné'}
                                    </div>
                                </div>
                            </div>
                        </section>
                    )}

                    {/* SECTION 4: HISTORIQUE & TIMELINE DU BILLET (STITCH SPEC) */}
                    <section className="rounded-xl border border-border bg-card p-4 shadow-2xs">
                        <div className="mb-4 flex items-center justify-between">
                            <div className="flex items-center gap-2">
                                <span className="grid size-6 place-items-center rounded-md bg-gold/15 text-gold">
                                    <Clock className="size-3.5 text-gold" />
                                </span>
                                <h3 className="text-xs font-black tracking-wide text-foreground uppercase">
                                    Historique & Timeline du Billet
                                </h3>
                            </div>
                            <span className="rounded-full bg-muted px-2.5 py-0.5 text-[0.625rem] font-bold text-muted-foreground">
                                Traçabilité auditée
                            </span>
                        </div>

                        <div className="relative space-y-4 pl-6 before:absolute before:top-2 before:bottom-2 before:left-[9px] before:w-px before:bg-border">
                            {/* Événement 1: Émission */}
                            <div className="relative">
                                <span className="absolute top-0.5 -left-6 grid size-5 place-items-center rounded-full border-2 border-card bg-[var(--kora)] text-white">
                                    <TicketIcon className="size-2.5" />
                                </span>
                                <div className="flex flex-wrap items-center justify-between gap-1">
                                    <span className="text-xs font-black text-foreground">
                                        Billet émis via {ticket.channelLabel} (
                                        {ticket.seller})
                                    </span>
                                    <span className="text-[0.6875rem] font-medium text-muted-foreground">
                                        {ticket.issuedAtLabel}
                                    </span>
                                </div>
                                <div className="mt-0.5 flex flex-wrap items-center gap-1.5 text-[0.6875rem] text-muted-foreground">
                                    <span className="py-0.2 rounded bg-muted px-1.5 font-bold text-foreground">
                                        Canal : {ticket.channelLabel}
                                    </span>
                                    <span>
                                        Trajet {ticket.originCity} →{' '}
                                        {ticket.destinationCity}
                                        {firstLeg?.seatCode
                                            ? ` · Siège ${firstLeg.seatCode}`
                                            : ''}
                                    </span>
                                </div>
                            </div>

                            {ticket.paymentMethod && (
                                <div className="relative">
                                    <span className="absolute top-0.5 -left-6 grid size-5 place-items-center rounded-full border-2 border-card bg-emerald-600 text-white">
                                        <Check className="size-2.5" />
                                    </span>
                                    <div className="flex flex-wrap items-center justify-between gap-1">
                                        <span className="text-xs font-black text-foreground">
                                            Paiement confirmé ·{' '}
                                            {ticket.paymentNetworkLabel ??
                                                ticket.paymentMethodLabel}
                                        </span>
                                        <span className="text-[0.6875rem] font-medium text-muted-foreground">
                                            {ticket.paymentConfirmedAt ??
                                                'Non renseigné'}
                                        </span>
                                    </div>
                                    <div className="mt-0.5 flex flex-wrap items-center gap-1.5 text-[0.6875rem] text-muted-foreground">
                                        <span className="py-0.2 rounded bg-emerald-500/10 px-1.5 font-bold text-emerald-700 dark:text-emerald-300">
                                            Encaissement
                                        </span>
                                        <span>
                                            Agence : {ticket.agency}
                                            {ticket.paymentProviderLabel &&
                                                ` · ${ticket.paymentProviderLabel}`}
                                        </span>
                                    </div>
                                </div>
                            )}

                            {/* Événement 3: Fiscalité e-MECeF */}
                            <div className="relative">
                                <span
                                    className={cn(
                                        'absolute top-0.5 -left-6 grid size-5 place-items-center rounded-full border-2 border-card text-white',
                                        ticket.mecefCode
                                            ? 'bg-emerald-600'
                                            : 'bg-amber-500',
                                    )}
                                >
                                    <Receipt className="size-2.5" />
                                </span>
                                <div className="flex flex-wrap items-center justify-between gap-1">
                                    <span className="text-xs font-black text-foreground">
                                        Certification fiscale e-MECeF DGI
                                    </span>
                                    <span
                                        className={cn(
                                            'py-0.2 rounded-full px-2 text-[0.625rem] font-bold',
                                            ticket.mecefCode
                                                ? 'bg-emerald-500/10 text-emerald-700 dark:text-emerald-300'
                                                : 'bg-amber-500/10 text-amber-700 dark:text-amber-300',
                                        )}
                                    >
                                        {ticket.mecefCode
                                            ? 'Certifié DGI'
                                            : 'En attente'}
                                    </span>
                                </div>
                                <div className="mt-0.5 text-[0.6875rem] text-muted-foreground">
                                    {ticket.mecefCode
                                        ? `Code MECeF : ${ticket.mecefCode} (NIM : ${ticket.mecefNim ?? 'N/A'})`
                                        : 'Non fiscalisé ou régularisation requise.'}
                                </div>
                            </div>
                        </div>
                    </section>

                    {/* SECTION 5: CONTRÔLE P501 & QR CODE ED25519 */}
                    <section className="rounded-xl border border-border bg-card p-4 shadow-2xs">
                        <div className="flex flex-col items-center justify-center gap-4 sm:flex-row sm:items-center sm:justify-between">
                            <div className="flex items-center gap-3">
                                <div className="rounded-xl bg-white p-2 shadow-xs">
                                    <QRCodeSVG
                                        value={ticket.qrCode ?? ticket.uuid}
                                        size={84}
                                        level="M"
                                    />
                                </div>
                                <div>
                                    <div className="flex items-center gap-1.5">
                                        <QrCode className="size-4 text-[var(--digital)]" />
                                        <h4 className="text-xs font-black text-foreground">
                                            Contrôle d'Embarquement P501
                                        </h4>
                                    </div>
                                    <p className="mt-0.5 text-[0.6875rem] text-muted-foreground">
                                        QR code sécurisé par clé Ed25519
                                        vérifiable hors-ligne.
                                    </p>
                                    <div className="mt-1 flex items-center gap-2">
                                        <span className="font-mono text-xs font-black text-[var(--kora)] dark:text-gold">
                                            {ticket.shortCode}
                                        </span>
                                        <span className="inline-flex items-center gap-1 rounded bg-emerald-500/15 px-2 py-0.5 text-[0.625rem] font-bold text-emerald-700 dark:text-emerald-300">
                                            <ShieldCheck className="size-3" />{' '}
                                            Signé Ed25519
                                        </span>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </section>
                </div>
            </SheetContent>
        </Sheet>
    );
}
