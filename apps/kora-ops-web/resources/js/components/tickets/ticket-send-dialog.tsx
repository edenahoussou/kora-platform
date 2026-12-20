import { router } from '@inertiajs/react';
import {
    BadgeCheck,
    Check,
    Hand,
    LoaderCircle,
    Mail,
    MessageSquareText,
    Phone,
    Send,
} from 'lucide-react';
import { useState } from 'react';
import PhoneInput, {
    isPossiblePhoneNumber,
    parsePhoneNumber,
} from 'react-phone-number-input';
import phoneLabels from 'react-phone-number-input/locale/fr.json';
import { toast } from 'sonner';
import type { TicketDetailData } from '@/components/tickets/ticket-detail-drawer';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogOverlay,
    DialogPortal,
    DialogTitle,
} from '@/components/ui/dialog';
import { cn } from '@/lib/utils';
import { resend } from '@/routes/tickets';

type Channel = 'whatsapp' | 'email';

function PdfIcon({ className }: { className: string }) {
    return (
        <svg className={className} viewBox="0 0 28 32" aria-hidden="true">
            <path
                d="M5 1h12l8 8v20a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V3a2 2 0 0 1 2-2Z M17 1v8h8"
                fill="white"
                stroke="currentColor"
                strokeWidth="1.5"
                strokeLinejoin="round"
            />
            <rect y="13" width="28" height="13" rx="3" fill="currentColor" />
            <text
                x="14"
                y="23"
                textAnchor="middle"
                fontSize="10"
                fontWeight="900"
                fill="white"
            >
                PDF
            </text>
        </svg>
    );
}

function WhatsAppIcon() {
    return (
        <svg
            viewBox="0 0 24 24"
            fill="currentColor"
            className="size-6"
            aria-hidden="true"
        >
            <path
                fillRule="evenodd"
                d="M12 1a11 11 0 0 0-9.6 16.4L1 23l5.8-1.4A11 11 0 1 0 12 1Zm0 2a9 9 0 1 1-4.8 16.6l-3.4.8.9-3.3A9 9 0 0 1 12 3Z"
            />
            <path d="M8 6.6c.5-.1.8 0 1 .5l1.1 2.5c.2.4-.3.9-1 1.7a8 8 0 0 0 3.9 3.5c.5.2 1.2-1.5 1.7-1.5.4 0 2.8 1.1 3 1.4.3 1.4-1.1 3-3.1 2.8-3.8-.5-8.6-5.1-8.4-8.5.1-1.2.9-2.4 1.8-2.4Z" />
        </svg>
    );
}

export function TicketSendDialog({
    ticket,
    onClose,
}: {
    ticket: TicketDetailData;
    onClose: () => void;
}) {
    const recordedPhone = ticket.passengerPhone?.trim();
    const initialNumber = recordedPhone
        ? parsePhoneNumber(recordedPhone, 'BJ')?.number
        : undefined;
    const [draftPhone, setPhone] = useState(initialNumber);
    const recordedEmail = ticket.passengerEmail?.trim() ?? '';
    const [draftEmail, setEmail] = useState(recordedEmail);
    const [includeTicket, setIncludeTicket] = useState(true);
    const [includeInvoice, setIncludeInvoice] = useState(false);
    const phone = includeInvoice ? initialNumber : draftPhone;
    const email = includeInvoice ? recordedEmail : draftEmail;
    const [channel, setChannel] = useState<Channel>(
        recordedPhone ? 'whatsapp' : 'email',
    );
    const [sending, setSending] = useState(false);
    const [error, setError] = useState<string>();
    const isPhone = channel === 'whatsapp';
    const recipient = isPhone ? recordedPhone : recordedEmail;
    const invoiceAvailable =
        ticket.fiscalStatus === 'certified' && ticket.canSendInvoice;
    const validPhone = phone && isPossiblePhoneNumber(phone);
    const canSend =
        recipient &&
        (isPhone ? validPhone : email.trim() !== '') &&
        (includeTicket || includeInvoice);
    const channels = [
        {
            key: 'whatsapp',
            name: 'WhatsApp',
            icon: WhatsAppIcon,
            contact: recordedPhone,
            missing: 'Numéro non renseigné',
        },
        {
            key: 'email',
            name: 'E-mail',
            icon: Mail,
            contact: recordedEmail,
            missing: 'E-mail non renseigné',
        },
    ] as const;

    function send() {
        if (sending || !canSend) {
            return;
        }

        setSending(true);
        setError(undefined);
        router.post(
            resend.url({ ticket: ticket.uuid, channel }),
            {
                include_ticket: includeTicket,
                include_invoice: includeInvoice,
                ...(isPhone && phone !== initialNumber
                    ? { whatsapp_number: phone }
                    : {}),
                ...(!isPhone && email.trim() !== recordedEmail
                    ? { email: email.trim() }
                    : {}),
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    toast.success(
                        `Envoi du billet ${ticket.shortCode} programmé ${isPhone ? 'via WhatsApp' : 'par e-mail'}.`,
                    );
                    onClose();
                },
                onError: (errors) =>
                    setError(
                        errors.recipient ||
                            errors.email ||
                            errors.documents ||
                            errors.whatsapp_number ||
                            'Impossible de programmer cet envoi.',
                    ),
                onFinish: () => setSending(false),
            },
        );
    }

    return (
        <Dialog open onOpenChange={(open) => !open && !sending && onClose()}>
            <DialogPortal>
                <DialogOverlay className="bg-kora/55 backdrop-blur-sm" />
            </DialogPortal>
            <DialogContent
                overlay={false}
                showClose={!sending}
                className="flex max-h-[94dvh] flex-col gap-0 overflow-hidden rounded-2xl bg-card p-0 shadow-2xl motion-safe:animate-in motion-safe:zoom-in-95 motion-safe:fade-in sm:max-w-[600px]"
            >
                <header className="flex items-center gap-3 border-b px-5 py-4 pr-12 sm:pl-6">
                    <span className="hidden size-11 shrink-0 place-items-center rounded-xl bg-gold text-kora sm:grid">
                        <PdfIcon className="size-7 text-red-700" />
                    </span>
                    <div>
                        <DialogTitle className="text-xl font-extrabold tracking-tight">
                            Envoyer le billet{' '}
                            <span className="font-mono">
                                {ticket.shortCode}
                            </span>
                        </DialogTitle>
                        <DialogDescription className="mt-1 break-words">
                            {ticket.passengerName} · {ticket.originCity} →{' '}
                            {ticket.destinationCity}
                        </DialogDescription>
                    </div>
                </header>
                <div className="space-y-4 overflow-y-auto p-4 text-[13px] sm:px-6 sm:py-5">
                    <fieldset disabled={sending}>
                        <legend className="mb-2 font-bold">
                            Canal d’envoi
                        </legend>
                        <div className="grid grid-cols-2 gap-3">
                            {channels.map(
                                ({
                                    key,
                                    name,
                                    icon: Icon,
                                    contact,
                                    missing,
                                }) => (
                                    <button
                                        key={key}
                                        type="button"
                                        disabled={!contact}
                                        aria-pressed={
                                            !!contact && channel === key
                                        }
                                        onClick={() => {
                                            setChannel(key);
                                            setError(undefined);
                                        }}
                                        className={cn(
                                            'group cursor-pointer rounded-xl p-3 text-left text-white transition hover:enabled:brightness-110 disabled:cursor-not-allowed disabled:opacity-55 aria-pressed:ring-2 aria-pressed:ring-gold aria-pressed:ring-offset-2 aria-pressed:ring-offset-card sm:p-4',
                                            key === 'whatsapp'
                                                ? 'bg-emerald-700'
                                                : 'bg-kora',
                                        )}
                                    >
                                        <span className="flex items-center justify-between">
                                            <Icon className="size-6" />
                                            {contact && channel === key ? (
                                                <span className="grid size-5 place-items-center rounded-full bg-gold text-kora">
                                                    <Check
                                                        className="size-3.5"
                                                        strokeWidth={3}
                                                    />
                                                </span>
                                            ) : (
                                                contact && (
                                                    <Hand className="size-4 opacity-70 transition-transform group-hover:-translate-y-0.5" />
                                                )
                                            )}
                                        </span>
                                        <strong className="mt-2 block text-[15px]">
                                            {name}
                                        </strong>
                                        <span className="block text-xs text-white/85">
                                            {contact
                                                ? key === 'whatsapp'
                                                    ? 'Message instantané'
                                                    : 'Courrier électronique'
                                                : missing}
                                        </span>
                                    </button>
                                ),
                            )}
                        </div>
                    </fieldset>
                    {recipient ? (
                        <div className="field">
                            <label
                                htmlFor="ticket-recipient"
                                className="flex items-center gap-2 text-[13px] font-bold text-foreground"
                            >
                                {isPhone ? (
                                    <Phone className="size-4" />
                                ) : (
                                    <Mail className="size-4" />
                                )}
                                {isPhone ? 'Numéro WhatsApp' : 'Adresse e-mail'}
                                {!includeInvoice && (
                                    <span className="text-destructive">*</span>
                                )}
                            </label>
                            {isPhone ? (
                                <PhoneInput
                                    id="ticket-recipient"
                                    className="control phone-field-control"
                                    international
                                    defaultCountry="BJ"
                                    labels={phoneLabels}
                                    disabled={sending || includeInvoice}
                                    value={phone}
                                    onChange={(value) => {
                                        setPhone(value);
                                        setError(undefined);
                                    }}
                                    numberInputProps={{
                                        required: true,
                                        'aria-invalid': !validPhone,
                                    }}
                                />
                            ) : (
                                <input
                                    id="ticket-recipient"
                                    className="control w-full"
                                    type="email"
                                    value={email}
                                    required
                                    maxLength={254}
                                    disabled={sending || includeInvoice}
                                    onChange={(event) => {
                                        setEmail(event.target.value);
                                        setError(undefined);
                                    }}
                                />
                            )}
                            {isPhone && !validPhone && (
                                <span className="text-xs text-destructive">
                                    Vérifiez l’indicatif et le numéro de
                                    téléphone.
                                </span>
                            )}
                        </div>
                    ) : (
                        <p role="status">
                            Aucune coordonnée enregistrée pour ce billet.
                        </p>
                    )}
                    <fieldset className="space-y-2" disabled={sending}>
                        <legend className="mb-2 font-bold">
                            Options d’envoi
                        </legend>
                        <label className="flex cursor-pointer items-center gap-3 rounded-xl border px-3 py-2.5 has-[[data-state=checked]]:bg-muted/50">
                            <Checkbox
                                checked={includeTicket}
                                onCheckedChange={(value) => {
                                    setIncludeTicket(value === true);
                                    setError(undefined);
                                }}
                            />
                            <PdfIcon className="size-6 shrink-0 text-red-700" />
                            <span>
                                Joindre le billet PDF avec le QR code
                                d’embarquement
                            </span>
                        </label>
                        <label
                            className={cn(
                                'flex items-center gap-3 rounded-xl border px-3 py-2.5',
                                invoiceAvailable
                                    ? 'cursor-pointer'
                                    : 'cursor-not-allowed text-muted-foreground',
                            )}
                        >
                            <Checkbox
                                checked={includeInvoice}
                                disabled={!invoiceAvailable || sending}
                                onCheckedChange={(value) => {
                                    setIncludeInvoice(value === true);

                                    setError(undefined);
                                }}
                            />
                            <BadgeCheck className="size-5 shrink-0" />
                            <span>
                                Inclure la facture certifiée
                                {!invoiceAvailable && (
                                    <small className="block text-xs">
                                        {ticket.fiscalStatus === 'certified'
                                            ? 'Accès à la facture non autorisé'
                                            : 'Facture non certifiée pour cette réservation'}
                                    </small>
                                )}
                                {includeInvoice && (
                                    <small className="block text-xs text-muted-foreground">
                                        {isPhone
                                            ? 'Envoi au numéro enregistré sur le billet uniquement.'
                                            : 'Envoi à l’adresse e-mail enregistrée sur le billet uniquement.'}
                                    </small>
                                )}
                            </span>
                        </label>
                        {!includeInvoice && !includeTicket && (
                            <p
                                role="alert"
                                className="text-xs text-destructive"
                            >
                                Sélectionnez au moins un document.
                            </p>
                        )}
                    </fieldset>
                    <section>
                        <h3 className="mb-2 flex items-center gap-2 font-bold">
                            <MessageSquareText className="size-4" />
                            Aperçu du message
                        </h3>
                        <div className="rounded-xl border bg-muted/60 p-3">
                            <p className="rounded-xl rounded-tl-none border bg-card px-3.5 py-3 text-xs leading-5 break-words whitespace-pre-line shadow-2xs">
                                {ticket.deliveryMessage}
                            </p>
                            <div className="mt-2 flex flex-wrap gap-2 text-xs font-semibold empty:hidden">
                                {includeTicket && (
                                    <span className="inline-flex items-center gap-2 rounded-lg border bg-card px-3 py-2">
                                        <PdfIcon className="size-5 text-red-700" />
                                        billet-{ticket.shortCode}.pdf
                                    </span>
                                )}
                                {includeInvoice && (
                                    <span className="inline-flex items-center gap-2 rounded-lg border bg-card px-3 py-2">
                                        <BadgeCheck className="size-4 text-emerald-600" />
                                        Facture certifiée PDF
                                    </span>
                                )}
                            </div>
                        </div>
                    </section>
                    {error && (
                        <p role="alert" className="text-destructive">
                            {error}
                        </p>
                    )}
                </div>
                <footer className="flex flex-wrap justify-end gap-2 border-t bg-muted/40 px-5 py-4 sm:px-6">
                    <button
                        type="button"
                        className="btn btn-ghost"
                        disabled={sending}
                        onClick={onClose}
                    >
                        Annuler
                    </button>
                    <button
                        type="button"
                        className="btn btn-primary"
                        disabled={!canSend || sending}
                        onClick={send}
                    >
                        {sending ? (
                            <LoaderCircle className="size-4 animate-spin" />
                        ) : (
                            <Send className="size-4" />
                        )}
                        {!recipient
                            ? 'Envoyer le billet'
                            : isPhone
                              ? 'Envoyer via WhatsApp'
                              : 'Envoyer par e-mail'}
                    </button>
                </footer>
            </DialogContent>
        </Dialog>
    );
}
