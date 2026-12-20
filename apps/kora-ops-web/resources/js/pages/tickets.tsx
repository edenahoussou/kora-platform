import { Head, router } from '@inertiajs/react';
import {
    Banknote,
    ChevronRight,
    Copy,
    Download,
    Eye,
    MoreHorizontal,
    Printer,
    Receipt,
    Search,
    Send,
    Ticket as TicketIcon,
    UserCheck,
} from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { toast } from 'sonner';
import { KoraStatusBadge } from '@/components/kora-status-badge';
import { TicketDetailDrawer } from '@/components/tickets/ticket-detail-drawer';
import type { TicketDetailData } from '@/components/tickets/ticket-detail-drawer';
import { TicketRefundDialog } from '@/components/tickets/ticket-refund-dialog';
import type { TicketRefundResult } from '@/components/tickets/ticket-refund-dialog';
import { TicketSendDialog } from '@/components/tickets/ticket-send-dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { cn } from '@/lib/utils';
import { tickets as ticketIndex } from '@/routes';
import type { BreadcrumbItem } from '@/types';

type Kpis = {
    total: number;
    issued: number;
    used: number;
    cancelled: number;
    refunded: number;
    unfiscalized?: number;
    boardingRate?: number;
    totalRevenue: number;
    totalRevenueLabel: string;
};

type PageProps = {
    tickets: {
        data: TicketDetailData[];
        current_page: number;
        last_page: number;
        per_page: number;
        total: number;
        from: number | null;
        to: number | null;
    };
    statuses: Record<string, string>;
    canExport: boolean;
    channels: Record<string, string>;
    routes: string[];
    agencies?: string[];
    kpis: Kpis;
};

const statusLabels: Record<string, string> = {
    issued: 'Émis',
    used: 'Embarqué',
    cancelled: 'Annulé',
    refunded: 'Remboursé',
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

const channelTones: Record<string, 'gold' | 'blue' | 'navy' | 'muted'> = {
    counter: 'gold',
    online: 'blue',
    mobile: 'navy',
    ops: 'muted',
    onboard: 'navy',
};

function Pagination({
    currentPage,
    totalPages,
    total,
    from,
    to,
    onPageChange,
}: {
    currentPage: number;
    totalPages: number;
    total: number;
    from: number | null;
    to: number | null;
    onPageChange: (page: number) => void;
}) {
    if (total === 0) {
        return null;
    }

    return (
        <div className="flex items-center justify-between border-t border-black/[0.045] px-4 py-3 text-xs text-muted-foreground">
            <span>
                {from}–{to} sur {total}
            </span>
            <div className="flex items-center gap-1.5">
                <button
                    type="button"
                    className="grid size-[31px] place-items-center rounded-[8px] bg-muted text-foreground transition-[transform,opacity,background-color] duration-500 ease-[cubic-bezier(0.32,0.72,0,1)] hover:-translate-x-0.5 hover:bg-gold/15 disabled:pointer-events-none disabled:opacity-35"
                    onClick={() => onPageChange(currentPage - 1)}
                    disabled={currentPage <= 1}
                    aria-label="Page précédente"
                >
                    <ChevronRight
                        className="size-3.5 rotate-180"
                        strokeWidth={1.7}
                    />
                </button>
                <span className="px-2 font-bold text-foreground">
                    {currentPage} / {totalPages}
                </span>
                <button
                    type="button"
                    className="grid size-[31px] place-items-center rounded-[8px] bg-muted text-foreground transition-[transform,opacity,background-color] duration-500 ease-[cubic-bezier(0.32,0.72,0,1)] hover:translate-x-0.5 hover:bg-gold/15 disabled:pointer-events-none disabled:opacity-35"
                    onClick={() => onPageChange(currentPage + 1)}
                    disabled={currentPage >= totalPages}
                    aria-label="Page suivante"
                >
                    <ChevronRight className="size-3.5" strokeWidth={1.7} />
                </button>
            </div>
        </div>
    );
}

function KpiCard({
    icon: Icon,
    label,
    hint,
    value,
    balanceLabel = 'Total',
    tone,
}: {
    icon: React.ComponentType<{ className?: string; strokeWidth?: number }>;
    label: string;
    hint: string;
    value: string | number;
    balanceLabel?: string;
    tone: 'navy' | 'gold' | 'blue' | 'emerald';
}) {
    const toneStyles: Record<'navy' | 'gold' | 'blue' | 'emerald', string> = {
        navy: 'cash-ledger-card-kpi-navy',
        gold: 'cash-ledger-card-kpi-gold',
        blue: 'cash-ledger-card-kpi-digital',
        emerald: 'cash-ledger-card-kpi-emerald',
    };

    return (
        <article className={cn('cash-ledger-card', toneStyles[tone])}>
            <div className="cash-ledger-head">
                <div className="cash-ledger-identity">
                    <span className="cash-ledger-brand">
                        <Icon className="size-4" strokeWidth={1.8} />
                    </span>
                    <div>
                        <span className="cash-ledger-title">{label}</span>
                        <small>{hint}</small>
                    </div>
                </div>
            </div>
            <div className="cash-ledger-balance">
                <span>{balanceLabel}</span>
                <strong>{value}</strong>
            </div>
        </article>
    );
}

export default function TicketsPage({
    tickets,
    statuses,
    channels,
    canExport,
    routes,
    agencies = [],
    kpis,
}: PageProps) {
    const getInitialParam = (key: string, fallback = '') => {
        if (typeof window === 'undefined') {
            return fallback;
        }

        return new URLSearchParams(window.location.search).get(key) ?? fallback;
    };

    const [query, setQuery] = useState(() => getInitialParam('q', ''));
    const [status, setStatus] = useState(() =>
        getInitialParam('status', 'all'),
    );
    const [channel, setChannel] = useState(() =>
        getInitialParam('channel', 'all'),
    );
    const [route, setRoute] = useState(() => getInitialParam('route', 'all'));
    const [fiscal, setFiscal] = useState(() =>
        getInitialParam('fiscal', 'all'),
    );
    const [agency, setAgency] = useState(() =>
        getInitialParam('agency', 'all'),
    );
    const [from, setFrom] = useState(() => getInitialParam('from', ''));
    const [to, setTo] = useState(() => getInitialParam('to', ''));

    const [selectedTicket, setSelectedTicket] =
        useState<TicketDetailData | null>(null);
    const [panel, setPanel] = useState<'details' | 'send' | 'refund' | null>(
        null,
    );

    const searchTimer = useRef<number | null>(null);

    useEffect(() => {
        return () => {
            if (searchTimer.current !== null) {
                window.clearTimeout(searchTimer.current);
            }
        };
    }, []);

    const statusOptions: [string, string][] = useMemo(
        () => [
            ['all', 'Tous les statuts'],
            ...(Object.entries(statuses).map(([value, label]) => [
                value,
                statusLabels[value] ?? label,
            ]) as [string, string][]),
        ],
        [statuses],
    );

    const channelOptions: [string, string][] = useMemo(
        () => [
            ['all', 'Tous les canaux'],
            ...(Object.entries(channels).map(([value, label]) => [
                value,
                label,
            ]) as [string, string][]),
        ],
        [channels],
    );

    const routeOptions: [string, string][] = useMemo(
        () => [
            ['all', 'Tous les trajets'],
            ...routes.map((r) => [r, r] as [string, string]),
        ],
        [routes],
    );

    const agencyOptions: [string, string][] = useMemo(
        () => [
            ['all', 'Toutes les agences'],
            ...agencies.map((a) => [a, a] as [string, string]),
        ],
        [agencies],
    );

    const updateFilters = (overrides: Record<string, string>) => {
        const next = {
            q: query,
            status,
            channel,
            route,
            fiscal,
            agency,
            from,
            to,
            ...overrides,
        };

        const params: Record<string, string> = {};

        if (next.q && next.q.trim() !== '') {
            params.q = next.q.trim();
        }

        if (next.status && next.status !== 'all') {
            params.status = next.status;
        }

        if (next.channel && next.channel !== 'all') {
            params.channel = next.channel;
        }

        if (next.route && next.route !== 'all') {
            params.route = next.route;
        }

        if (next.fiscal && next.fiscal !== 'all') {
            params.fiscal = next.fiscal;
        }

        if (next.agency && next.agency !== 'all') {
            params.agency = next.agency;
        }

        if (next.from) {
            params.from = next.from;
        }

        if (next.to) {
            params.to = next.to;
        }

        router.get('/tickets', params, {
            preserveScroll: true,
            preserveState: true,
            replace: true,
        });
    };

    const handleQueryChange = (val: string) => {
        setQuery(val);

        if (searchTimer.current !== null) {
            window.clearTimeout(searchTimer.current);
        }

        searchTimer.current = window.setTimeout(() => {
            updateFilters({ q: val });
        }, 300);
    };

    const handleStatusChange = (val: string) => {
        setStatus(val);
        updateFilters({ status: val });
    };

    const handleChannelChange = (val: string) => {
        setChannel(val);
        updateFilters({ channel: val });
    };

    const handleRouteChange = (val: string) => {
        setRoute(val);
        updateFilters({ route: val });
    };

    const handleFiscalChange = (val: string) => {
        setFiscal(val);
        updateFilters({ fiscal: val });
    };

    const handleAgencyChange = (val: string) => {
        setAgency(val);
        updateFilters({ agency: val });
    };

    const handleFromChange = (val: string) => {
        setFrom(val);
        updateFilters({ from: val });
    };

    const handleToChange = (val: string) => {
        setTo(val);
        updateFilters({ to: val });
    };

    const goToPage = (page: number) => {
        const params: Record<string, string> = { page: String(page) };

        if (query.trim() !== '') {
            params.q = query.trim();
        }

        if (status !== 'all') {
            params.status = status;
        }

        if (channel !== 'all') {
            params.channel = channel;
        }

        if (route !== 'all') {
            params.route = route;
        }

        if (fiscal !== 'all') {
            params.fiscal = fiscal;
        }

        if (agency !== 'all') {
            params.agency = agency;
        }

        if (from) {
            params.from = from;
        }

        if (to) {
            params.to = to;
        }

        router.get('/tickets', params, {
            preserveScroll: true,
            preserveState: true,
            replace: true,
        });
    };

    const openDetailDrawer = (ticket: TicketDetailData) => {
        setSelectedTicket(ticket);
        setPanel('details');
    };

    const openSendDialog = (ticket: TicketDetailData) => {
        setSelectedTicket(ticket);
        setPanel('send');
    };

    const openRefundDialog = (ticket: TicketDetailData) => {
        setSelectedTicket(ticket);
        setPanel('refund');
    };

    const markTicketRefunded = (result: TicketRefundResult) => {
        toast.success(`Billet remboursé. Référence ${result.reference}.`);
        setSelectedTicket((current) =>
            current
                ? {
                      ...current,
                      status: 'refunded',
                      statusLabel: 'Remboursé',
                      canRefund: false,
                  }
                : current,
        );
        setPanel('details');
        router.reload({ only: ['tickets', 'kpis'] });
    };

    const boardingRate =
        kpis.boardingRate ??
        (kpis.total > 0 ? Math.round((kpis.used / kpis.total) * 100) : 0);
    const unfiscalizedCount = kpis.unfiscalized ?? 0;

    return (
        <>
            <Head title="Billets" />
            <div className="cash-page">
                <div className="kora-page-head cash-reveal mb-6 flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
                    <div>
                        <div className="kora-breadcrumb mb-2 text-[0.6875rem] text-muted-foreground">
                            KORA OPS / Billets
                        </div>
                        <h1 className="text-[clamp(1.8rem,3vw,2.65rem)] font-extrabold tracking-[-0.055em] text-foreground">
                            Billets
                        </h1>
                        <p className="mt-1.5 text-[0.8125rem] leading-6 text-muted-foreground">
                            Recherchez, contrôlez et traitez chaque billet selon
                            son canal de vente.
                        </p>
                    </div>

                    {canExport && (
                        <a
                            className="btn btn-primary"
                            href={ticketIndex.url({
                                mergeQuery: { export: 1, page: undefined },
                            })}
                        >
                            <Download className="size-3.5" />
                            Exporter CSV
                        </a>
                    )}
                </div>

                <section className="cash-ledger-grid cash-reveal cash-reveal-delay-1">
                    <KpiCard
                        icon={TicketIcon}
                        label="Billets émis"
                        hint="En attente d'embarquement"
                        value={kpis.issued}
                        balanceLabel="Volume"
                        tone="navy"
                    />
                    <KpiCard
                        icon={UserCheck}
                        label="Taux d'embarquement"
                        hint={`${kpis.used} sur ${kpis.total} billets utilisés`}
                        value={`${boardingRate}%`}
                        balanceLabel="Taux"
                        tone="emerald"
                    />
                    <KpiCard
                        icon={Receipt}
                        label="Non fiscalisés e-MECeF"
                        hint={
                            unfiscalizedCount > 0
                                ? 'Régularisation requise'
                                : 'Conforme DGI'
                        }
                        value={unfiscalizedCount}
                        balanceLabel="En attente"
                        tone="blue"
                    />
                    <KpiCard
                        icon={Banknote}
                        label="Chiffre d'affaires"
                        hint="Billets émis et utilisés"
                        value={kpis.totalRevenueLabel}
                        balanceLabel="Montant"
                        tone="gold"
                    />
                </section>

                <section className="mb-6 rounded-2xl border border-border bg-card p-4 shadow-2xs">
                    <div className="grid grid-cols-1 items-end gap-3 sm:grid-cols-2 lg:grid-cols-12">
                        {/* Quick Search (col-span-4) */}
                        <div className="lg:col-span-4">
                            <label className="mb-1 block text-[0.6875rem] font-bold tracking-wider text-muted-foreground uppercase">
                                Recherche rapide
                            </label>
                            <div className="relative">
                                <Search className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground" />
                                <input
                                    value={query}
                                    onChange={(e) =>
                                        handleQueryChange(e.target.value)
                                    }
                                    placeholder="Code court, passager ou téléphone..."
                                    className="h-10 w-full rounded-xl border border-border bg-muted/40 pr-3 pl-9 text-xs font-bold text-foreground placeholder:text-muted-foreground focus:border-[var(--digital)] focus:bg-card focus:ring-1 focus:ring-[var(--digital)] focus:outline-none"
                                />
                            </div>
                        </div>

                        {/* Statut (col-span-2) */}
                        <div className="lg:col-span-2">
                            <label className="mb-1 block text-[0.6875rem] font-bold tracking-wider text-muted-foreground uppercase">
                                Statut
                            </label>
                            <select
                                value={status}
                                onChange={(e) =>
                                    handleStatusChange(e.target.value)
                                }
                                className="h-10 w-full rounded-xl border border-border bg-muted/40 px-3 text-xs font-bold text-foreground focus:border-[var(--digital)] focus:bg-card focus:ring-1 focus:ring-[var(--digital)] focus:outline-none"
                            >
                                {statusOptions.map(([val, lbl]) => (
                                    <option key={val} value={val}>
                                        {lbl}
                                    </option>
                                ))}
                            </select>
                        </div>

                        {/* Canal (col-span-2) */}
                        <div className="lg:col-span-2">
                            <label className="mb-1 block text-[0.6875rem] font-bold tracking-wider text-muted-foreground uppercase">
                                Canal
                            </label>
                            <select
                                value={channel}
                                onChange={(e) =>
                                    handleChannelChange(e.target.value)
                                }
                                className="h-10 w-full rounded-xl border border-border bg-muted/40 px-3 text-xs font-bold text-foreground focus:border-[var(--digital)] focus:bg-card focus:ring-1 focus:ring-[var(--digital)] focus:outline-none"
                            >
                                {channelOptions.map(([val, lbl]) => (
                                    <option key={val} value={val}>
                                        {lbl}
                                    </option>
                                ))}
                            </select>
                        </div>

                        {/* Statut fiscal (col-span-2) */}
                        <div className="lg:col-span-2">
                            <label className="mb-1 block text-[0.6875rem] font-bold tracking-wider text-muted-foreground uppercase">
                                Statut fiscal
                            </label>
                            <select
                                value={fiscal}
                                onChange={(e) =>
                                    handleFiscalChange(e.target.value)
                                }
                                className="h-10 w-full rounded-xl border border-border bg-muted/40 px-3 text-xs font-bold text-foreground focus:border-[var(--digital)] focus:bg-card focus:ring-1 focus:ring-[var(--digital)] focus:outline-none"
                            >
                                <option value="all">Tous les statuts</option>
                                <option value="certified">
                                    Fiscalisé e-MECeF
                                </option>
                                <option value="unfiscalized">
                                    Non fiscalisé
                                </option>
                            </select>
                        </div>

                        {/* Agence (col-span-2) */}
                        <div className="lg:col-span-2">
                            <label className="mb-1 block text-[0.6875rem] font-bold tracking-wider text-muted-foreground uppercase">
                                Agence
                            </label>
                            <select
                                value={agency}
                                onChange={(e) =>
                                    handleAgencyChange(e.target.value)
                                }
                                className="h-10 w-full rounded-xl border border-border bg-muted/40 px-3 text-xs font-bold text-foreground focus:border-[var(--digital)] focus:bg-card focus:ring-1 focus:ring-[var(--digital)] focus:outline-none"
                            >
                                {agencyOptions.map(([val, lbl]) => (
                                    <option key={val} value={val}>
                                        {lbl}
                                    </option>
                                ))}
                            </select>
                        </div>

                        {/* Trajet & Dates (Ligne secondaire compacte automatique) */}
                        <div className="flex flex-wrap items-center gap-3 lg:col-span-6">
                            <div className="min-w-[180px] flex-1">
                                <label className="mb-1 block text-[0.6875rem] font-bold tracking-wider text-muted-foreground uppercase">
                                    Trajet
                                </label>
                                <select
                                    value={route}
                                    onChange={(e) =>
                                        handleRouteChange(e.target.value)
                                    }
                                    className="h-10 w-full rounded-xl border border-border bg-muted/40 px-3 text-xs font-bold text-foreground focus:border-[var(--digital)] focus:bg-card focus:ring-1 focus:ring-[var(--digital)] focus:outline-none"
                                >
                                    {routeOptions.map(([val, lbl]) => (
                                        <option key={val} value={val}>
                                            {lbl}
                                        </option>
                                    ))}
                                </select>
                            </div>

                            <div className="w-[140px]">
                                <label className="mb-1 block text-[0.6875rem] font-bold tracking-wider text-muted-foreground uppercase">
                                    Du
                                </label>
                                <input
                                    type="date"
                                    value={from}
                                    onChange={(e) =>
                                        handleFromChange(e.target.value)
                                    }
                                    className="h-10 w-full rounded-xl border border-border bg-muted/40 px-2.5 text-xs font-bold text-foreground focus:border-[var(--digital)] focus:bg-card focus:ring-1 focus:ring-[var(--digital)] focus:outline-none"
                                />
                            </div>

                            <div className="w-[140px]">
                                <label className="mb-1 block text-[0.6875rem] font-bold tracking-wider text-muted-foreground uppercase">
                                    Au
                                </label>
                                <input
                                    type="date"
                                    value={to}
                                    onChange={(e) =>
                                        handleToChange(e.target.value)
                                    }
                                    className="h-10 w-full rounded-xl border border-border bg-muted/40 px-2.5 text-xs font-bold text-foreground focus:border-[var(--digital)] focus:bg-card focus:ring-1 focus:ring-[var(--digital)] focus:outline-none"
                                />
                            </div>
                        </div>
                    </div>
                </section>

                {/* HIGH-DENSITY TICKETS TABLE — STITCH SPEC */}
                <section className="overflow-hidden rounded-2xl border border-border bg-card shadow-2xs">
                    {tickets.data.length === 0 ? (
                        <p className="px-6 py-16 text-center text-sm text-muted-foreground">
                            Aucun billet ne correspond à ces critères.
                        </p>
                    ) : (
                        <div className="overflow-x-auto">
                            <table className="w-full min-w-[960px] border-collapse text-left">
                                <thead>
                                    <tr className="border-b border-border bg-muted/40 text-[0.625rem] font-black tracking-wider text-muted-foreground uppercase">
                                        <th className="px-4 py-3">
                                            Code court
                                        </th>
                                        <th className="px-4 py-3">Passager</th>
                                        <th className="px-4 py-3">
                                            Trajet & Départ
                                        </th>
                                        <th className="px-4 py-3">
                                            Canal / Support
                                        </th>
                                        <th className="px-4 py-3 text-right">
                                            Montant
                                        </th>
                                        <th className="px-4 py-3">Statut</th>
                                        <th className="py-3 pr-4 pl-3 text-right">
                                            Actions rapides
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-border text-xs">
                                    {tickets.data.map((ticket) => {
                                        const leg =
                                            ticket.legs &&
                                            ticket.legs.length > 0
                                                ? ticket.legs[0]
                                                : null;

                                        return (
                                            <tr
                                                key={ticket.uuid}
                                                className="group cursor-pointer transition-colors hover:bg-muted/30"
                                                onClick={() =>
                                                    openDetailDrawer(ticket)
                                                }
                                            >
                                                {/* Code court + Badge fiscal */}
                                                <td className="px-4 py-3.5">
                                                    <div className="flex flex-col items-start gap-1">
                                                        <span className="font-mono text-xs font-black text-[var(--kora)] tabular-nums dark:text-white">
                                                            {ticket.shortCode}
                                                        </span>
                                                        {ticket.mecefCode ? (
                                                            <span className="py-0.2 inline-flex items-center gap-1 rounded-full bg-emerald-500/15 px-2 text-[0.5625rem] font-black text-emerald-700 dark:text-emerald-300">
                                                                <span className="size-1 rounded-full bg-emerald-600" />
                                                                Fiscalisé
                                                                e-MECeF
                                                            </span>
                                                        ) : (
                                                            <span className="py-0.2 inline-flex items-center gap-1 rounded-full bg-muted px-2 text-[0.5625rem] font-bold text-muted-foreground ring-1 ring-border">
                                                                <span className="size-1 rounded-full bg-amber-500" />
                                                                Non fiscalisé
                                                            </span>
                                                        )}
                                                    </div>
                                                </td>

                                                {/* Passager + Téléphone */}
                                                <td className="px-4 py-3.5">
                                                    <div className="flex flex-col">
                                                        <span className="font-bold text-foreground">
                                                            {
                                                                ticket.passengerName
                                                            }
                                                        </span>
                                                        <span className="font-mono text-[0.6875rem] text-muted-foreground tabular-nums">
                                                            {ticket.passengerPhone ??
                                                                'Non renseigné'}
                                                        </span>
                                                    </div>
                                                </td>

                                                {/* Trajet & Départ + Siège */}
                                                <td className="px-4 py-3.5">
                                                    <div className="flex flex-col">
                                                        <span className="font-extrabold text-foreground">
                                                            {ticket.originCity}{' '}
                                                            →{' '}
                                                            {
                                                                ticket.destinationCity
                                                            }
                                                        </span>
                                                        <div className="mt-0.5 flex items-center gap-1.5 text-[0.6875rem] text-muted-foreground">
                                                            <span>
                                                                {leg?.departureDate ??
                                                                    ticket.issuedAtLabel}{' '}
                                                                {leg?.departureTime
                                                                    ? `à ${leg.departureTime}`
                                                                    : ''}
                                                            </span>
                                                            <span>•</span>
                                                            <span className="py-0.2 rounded bg-gold/20 px-1.5 font-mono font-black text-[var(--kora)] dark:text-gold">
                                                                Siège{' '}
                                                                {leg?.seatCode ??
                                                                    'Direct'}
                                                            </span>
                                                        </div>
                                                    </div>
                                                </td>

                                                {/* Canal / Support */}
                                                <td className="px-4 py-3.5">
                                                    <div className="flex flex-col items-start gap-1">
                                                        <KoraStatusBadge
                                                            label={
                                                                ticket.channel
                                                                    ? ticket.channelLabel
                                                                    : 'Non renseigné'
                                                            }
                                                            tone={
                                                                ticket.channel
                                                                    ? (channelTones[
                                                                          ticket
                                                                              .channel
                                                                      ] ??
                                                                      'muted')
                                                                    : 'muted'
                                                            }
                                                            variant="solid"
                                                        />
                                                        <span className="text-[0.6875rem] text-muted-foreground">
                                                            {ticket.agency}
                                                        </span>
                                                    </div>
                                                </td>

                                                {/* Montant */}
                                                <td className="px-4 py-3.5 text-right font-mono text-xs font-black text-[var(--kora)] tabular-nums dark:text-gold">
                                                    {ticket.amountLabel}
                                                </td>

                                                {/* Statut */}
                                                <td className="px-4 py-3.5">
                                                    <KoraStatusBadge
                                                        label={
                                                            statusLabels[
                                                                ticket.status
                                                            ] ??
                                                            ticket.statusLabel
                                                        }
                                                        tone={
                                                            statusTones[
                                                                ticket.status
                                                            ] ?? 'blue'
                                                        }
                                                        variant="solid"
                                                    />
                                                </td>

                                                <td className="py-3.5 pr-4 pl-3 text-right">
                                                    <div
                                                        className="inline-flex items-center gap-1"
                                                        onClick={(e) =>
                                                            e.stopPropagation()
                                                        }
                                                    >
                                                        <button
                                                            type="button"
                                                            className="rounded-lg bg-muted/60 px-2.5 py-1.5 text-xs font-bold text-[var(--kora)] transition-colors hover:bg-gold/20 hover:text-[var(--kora)] dark:text-gold"
                                                            onClick={() =>
                                                                openDetailDrawer(
                                                                    ticket,
                                                                )
                                                            }
                                                        >
                                                            Voir fiche
                                                        </button>

                                                        <button
                                                            type="button"
                                                            className="grid size-8 place-items-center rounded-lg text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                                                            onClick={() =>
                                                                window.open(
                                                                    `/tickets/${ticket.uuid}`,
                                                                    '_blank',
                                                                )
                                                            }
                                                            title="Imprimer thermique"
                                                            aria-label="Imprimer le billet"
                                                        >
                                                            <Printer className="size-4" />
                                                        </button>

                                                        <DropdownMenu>
                                                            <DropdownMenuTrigger
                                                                asChild
                                                            >
                                                                <button
                                                                    type="button"
                                                                    className="grid size-8 place-items-center rounded-lg text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                                                                    aria-label={`Plus d'actions pour ${ticket.shortCode}`}
                                                                >
                                                                    <MoreHorizontal className="size-4" />
                                                                </button>
                                                            </DropdownMenuTrigger>
                                                            <DropdownMenuContent
                                                                align="end"
                                                                className="w-48"
                                                            >
                                                                <DropdownMenuItem
                                                                    onClick={() =>
                                                                        openDetailDrawer(
                                                                            ticket,
                                                                        )
                                                                    }
                                                                >
                                                                    <Eye className="size-4" />
                                                                    <span>
                                                                        Détails
                                                                        complets
                                                                    </span>
                                                                </DropdownMenuItem>
                                                                <DropdownMenuItem
                                                                    onClick={() =>
                                                                        window.open(
                                                                            `/tickets/${ticket.uuid}/pdf`,
                                                                            '_blank',
                                                                        )
                                                                    }
                                                                >
                                                                    <Download className="size-4" />
                                                                    <span>
                                                                        Télécharger
                                                                        PDF
                                                                    </span>
                                                                </DropdownMenuItem>
                                                                <DropdownMenuItem
                                                                    onClick={() =>
                                                                        openSendDialog(
                                                                            ticket,
                                                                        )
                                                                    }
                                                                >
                                                                    <Send className="size-4" />
                                                                    <span>
                                                                        Envoyer
                                                                        le
                                                                        billet
                                                                    </span>
                                                                </DropdownMenuItem>
                                                                <DropdownMenuItem
                                                                    onClick={() => {
                                                                        navigator.clipboard.writeText(
                                                                            ticket.shortCode,
                                                                        );
                                                                        toast.success(
                                                                            'Code court copié',
                                                                        );
                                                                    }}
                                                                >
                                                                    <Copy className="size-4" />
                                                                    <span>
                                                                        Copier
                                                                        le code
                                                                    </span>
                                                                </DropdownMenuItem>
                                                            </DropdownMenuContent>
                                                        </DropdownMenu>
                                                    </div>
                                                </td>
                                            </tr>
                                        );
                                    })}
                                </tbody>
                            </table>
                        </div>
                    )}
                    <Pagination
                        currentPage={tickets.current_page}
                        totalPages={tickets.last_page}
                        total={tickets.total}
                        from={tickets.from}
                        to={tickets.to}
                        onPageChange={goToPage}
                    />
                </section>
            </div>

            <TicketDetailDrawer
                ticket={panel === 'send' ? null : selectedTicket}
                open={panel === 'details'}
                onClose={() => setPanel(null)}
                onSend={openSendDialog}
                onRefund={openRefundDialog}
            />

            {panel === 'send' && selectedTicket && (
                <TicketSendDialog
                    ticket={selectedTicket}
                    onClose={() => setPanel(null)}
                />
            )}

            {panel === 'refund' && selectedTicket && (
                <TicketRefundDialog
                    ticket={selectedTicket}
                    onClose={() => setPanel('details')}
                    onRefunded={markTicketRefunded}
                />
            )}
        </>
    );
}

TicketsPage.layout = {
    breadcrumbs: [
        { title: 'Billets', href: '/tickets' } satisfies BreadcrumbItem,
    ],
};
