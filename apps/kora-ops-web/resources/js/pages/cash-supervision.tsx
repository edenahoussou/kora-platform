import { Head, Link, router, useHttp } from '@inertiajs/react';
import { useState } from 'react';
import { formatMoney } from '@/components/sale/sale-utils';
import {
    Dialog,
    DialogContent,
    DialogTitle,
    DialogDescription,
    DialogHeader,
} from '@/components/ui/dialog';
import { cash, tickets } from '@/routes';
import { supervision } from '@/routes/cash';
import { receive, reject, remit, verify } from '@/routes/cash/recovery';

type Row = {
    uuid: string;
    name: string;
    agency: string;
    agencyUuid: string;
    amount: number;
    type: string;
    date: string;
    due: number;
    pending: number;
    count: number;
    momo: number;
    seller: string;
    status: string;
    support: string;
    terminal: string;
    method: string;
    operator: string;
    reference: string;
    confirmed: string;
    note: string;
    author: string;
    age: number;
    tickets: string;
    payment: string;
    session: string;
    remittances: string;
    departure: string;
    opening: boolean;
    nature: string;
};
type Props = {
    tab: string;
    filters: Record<string, string>;
    agencies: { name: string; uuid: string }[];
    totals: Record<string, number>;
    breakdown: Record<
        string,
        Record<string, { amount: number; count: number }>
    >;
    rows: Row[];
    page: number;
    total: number;
    manage: boolean;
    receive: boolean;
    register: string | null;
    agencyUuid: string | null;
    canOpenCash: boolean;
};
const tabs: Record<string, string> = {
    overview: 'Vue générale',
    journal: 'Journal',
    sales: 'Ventes',
    people: 'Convoyeurs',
    debts: 'Créances',
    remittances: 'Reversements convoyeurs',
    momo: 'Mobile Money',
};
const states: Record<string, string> = {
    posted: 'Comptabilisé',
    due: 'À reverser',
    partial: 'Partiel',
    settled: 'Soldé',
    pending: 'En attente',
    declared: 'Déclarée',
    attested: 'Confirmée par le convoyeur',
    confirmed: 'Réceptionnée',
    verified: 'Vérifié',
    rejected: 'Rejeté',
    approved: 'Approuvé',
};
const actions = {
    declare: 'Déclarer un reversement convoyeur',
    collect: 'Réceptionner les espèces',
    contest: 'Contester le reversement',
    validate: 'Vérifier le dépôt',
    refuse: 'Rejeter le dépôt',
};
type Action = keyof typeof actions;
const input = 'rounded-xl bg-muted px-3 py-2 text-sm min-w-0';
function Confirmation({
    action,
    row,
    register,
    close,
}: {
    action: Action;
    row: Row;
    register: string | null;
    close: () => void;
}) {
    const available = row.due - row.pending;
    const initial: Record<string, string | number> = {
        declare: {
            conductor_uuid: row.seller,
            amount: available,
            reference: '',
        },
        collect: { amount: row.amount },
        contest: { reason: '' },
        validate: { decision: 'verified' },
        refuse: { decision: 'rejected', note: '' },
    }[action];
    const form = useHttp<Record<string, string | number>, unknown>(initial);
    const [error, setError] = useState('');
    const route = {
        declare: remit(),
        collect: receive(row.uuid),
        contest: reject(row.uuid),
        validate: verify(row.uuid),
        refuse: verify(row.uuid),
    }[action];
    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open && !form.processing) {
                    close();
                }
            }}
        >
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{actions[action]}</DialogTitle>
                    <DialogDescription>
                        {row.name} · {row.agency}
                    </DialogDescription>
                </DialogHeader>
                <form
                    className="grid gap-4 text-sm"
                    onSubmit={async (event) => {
                        event.preventDefault();
                        setError('');
                        try {
                            await form.submit(route);
                            close();
                            router.reload();
                        } catch {
                            setError(
                                'Opération refusée. Vérifiez le montant, les droits et la caisse ouverte.',
                            );
                        }
                    }}
                >
                    {action === 'declare' ? (
                        <>
                            <p>
                                Restant dû{' '}
                                <strong>{formatMoney(row.due)}</strong> · En
                                attente {formatMoney(row.pending)}
                            </p>
                            <label className="grid gap-1">
                                Montant disponible · {formatMoney(available)}
                                <input
                                    className={input}
                                    required
                                    type="number"
                                    min={1}
                                    max={available}
                                    value={form.data.amount}
                                    onChange={(e) =>
                                        form.setData('amount', e.target.value)
                                    }
                                />
                            </label>
                            <label className="grid gap-1">
                                Bordereau ou référence
                                <input
                                    className={input}
                                    maxLength={100}
                                    onChange={(e) =>
                                        form.setData(
                                            'reference',
                                            e.target.value,
                                        )
                                    }
                                />
                            </label>
                            <p>
                                Solde après réception ·{' '}
                                {formatMoney(
                                    row.due - Number(form.data.amount),
                                )}
                            </p>
                        </>
                    ) : (
                        <>
                            <p>
                                {row.operator} {row.reference} ·{' '}
                                <strong>{formatMoney(row.amount)}</strong>
                            </p>
                            {action === 'collect' && (
                                <div className="rounded-xl bg-muted p-4 leading-7">
                                    Déclaré et confirmé le {row.confirmed} ·{' '}
                                    {formatMoney(row.amount)}
                                    <br />
                                    Caisse {register} · Crédit de{' '}
                                    {formatMoney(row.amount)}
                                    <br />
                                    Reste à récupérer ·{' '}
                                    {formatMoney(row.due - row.amount)}
                                </div>
                            )}
                            {action === 'validate' && (
                                <p>
                                    Confirmez le crédit sur le compte de
                                    l’agence. Ce rapprochement ne génère aucun
                                    mouvement supplémentaire.
                                </p>
                            )}
                            {(action === 'contest' || action === 'refuse') && (
                                <label className="grid gap-1">
                                    Motif obligatoire
                                    <textarea
                                        className={input}
                                        required
                                        maxLength={255}
                                        onChange={(e) =>
                                            form.setData(
                                                action === 'contest'
                                                    ? 'reason'
                                                    : 'note',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </label>
                            )}
                        </>
                    )}
                    {error && (
                        <p role="alert" className="text-destructive">
                            {Object.values(form.errors).join(' ') || error}
                        </p>
                    )}
                    <div className="flex justify-end gap-2">
                        <button
                            type="button"
                            className="btn btn-ghost"
                            onClick={close}
                        >
                            Annuler
                        </button>
                        <button
                            className="btn btn-navy"
                            disabled={form.processing}
                        >
                            {actions[action]}
                        </button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}
export default function CashSupervision({
    tab,
    filters,
    agencies,
    totals,
    breakdown,
    rows,
    page,
    total,
    manage,
    receive: canReceive,
    register,
    agencyUuid,
    canOpenCash,
}: Props) {
    const [dialog, setDialog] = useState<{ row: Row; action: Action } | null>(
        null,
    );
    const url = (query: Record<string, string | number>) =>
        supervision.url({ query: { ...filters, ...query } });
    const button = (action: Action, row: Row) => (
        <button
            className="btn btn-ghost"
            onClick={() => setDialog({ row, action })}
        >
            {actions[action]}
        </button>
    );
    const labels: Record<string, string> = {
        agency: 'Par agence',
        name: 'Par vendeur',
        terminal: 'Par terminal',
        method: 'Par paiement',
    };
    return (
        <div className="cash-page space-y-5">
            <Head title="Supervision financière" />
            <header className="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <p className="kora-breadcrumb">
                        KORA OPS / FINANCE / CAISSE
                    </p>
                    <h1 className="text-3xl font-extrabold tracking-tight">
                        Supervision financière
                    </h1>
                </div>
                {canOpenCash && (
                    <Link href={cash.url()} className="btn btn-navy">
                        Ma caisse
                    </Link>
                )}
            </header>
            <nav className="flex flex-wrap gap-1">
                {Object.entries(tabs).map(([key, title]) => (
                    <Link
                        key={key}
                        className={
                            tab === key ? 'btn btn-navy' : 'btn btn-ghost'
                        }
                        href={url({ tab: key, status: '', nature: '', q: '' })}
                    >
                        {title}
                    </Link>
                ))}
            </nav>
            <form
                key={JSON.stringify(filters)}
                action={supervision.url()}
                className="flex flex-wrap items-end gap-2 rounded-2xl bg-card p-4 shadow-sm"
            >
                <input type="hidden" name="tab" value={tab} />
                {filters.seller && (
                    <>
                        <input
                            type="hidden"
                            name="seller"
                            value={filters.seller}
                        />
                        <Link
                            href={url({ seller: '' })}
                            className="btn btn-ghost"
                        >
                            Tous les vendeurs ×
                        </Link>
                    </>
                )}
                <select
                    aria-label="Agence"
                    className={input}
                    name="agency"
                    defaultValue={filters.agency}
                >
                    <option value="">Toutes les agences</option>
                    {agencies.map((a) => (
                        <option key={a.uuid} value={a.uuid}>
                            {a.name}
                        </option>
                    ))}
                </select>
                {['from', 'to'].map((name, i) => (
                    <label className="grid gap-1 text-xs" key={name}>
                        {i ? 'Au' : 'Du'}
                        <input
                            type="date"
                            className={input}
                            name={name}
                            defaultValue={filters[name]}
                        />
                    </label>
                ))}
                {Object.entries({
                    channel: {
                        '': 'Tous les canaux',
                        counter: 'Guichet',
                        onboard: 'Convoyeur',
                        ops: 'Interne',
                    },
                    support: {
                        '': 'Tous les supports',
                        web: 'Web',
                        p501: 'P501',
                        unknown: 'Inconnu',
                    },
                    nature: {
                        '': 'Toutes les natures',
                        suivi: 'Suivi',
                        mouvement: 'Mouvement',
                    },
                    status: { '': 'Tous les statuts', ...states },
                }).map(([name, options]) => (
                    <select
                        key={name}
                        aria-label={name}
                        name={name}
                        className={input}
                        defaultValue={filters[name]}
                    >
                        {Object.entries(options).map(([v, l]) => (
                            <option key={v} value={v}>
                                {l}
                            </option>
                        ))}
                    </select>
                ))}
                <input
                    name="q"
                    className={input}
                    placeholder="Vendeur, référence ou billet"
                    defaultValue={filters.q}
                />
                <button className="btn btn-navy">Filtrer</button>
                <Link
                    href={supervision.url({ query: { tab } })}
                    className="btn btn-ghost"
                >
                    Réinitialiser
                </Link>
                <a href={url({ export: 1 })} className="btn btn-ghost">
                    Exporter CSV
                </a>
            </form>
            {tab === 'overview' ? (
                <>
                    {Object.entries({
                        'Trésorerie actuelle': [
                            'Espèces disponibles',
                            'Espèces réservées',
                            'Solde Mobile Money',
                        ],
                        'Activité de la période': [
                            'Guichet Web',
                            'Guichet P501',
                            'Guichet historique',
                            'Convoyeurs',
                            'Billets',
                            'Entrées',
                            'Sorties',
                            'Écarts de clôture',
                            'Espèces collectées',
                            'Réceptionné',
                        ],
                        'Encours en fin de période': [
                            'Espèces dues',
                            'En attente',
                            'MoMo à vérifier',
                            'MoMo rejeté',
                        ],
                    }).map(([title, keys]) => (
                        <section key={title}>
                            <h2 className="mb-3 font-bold">{title}</h2>
                            <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                                {keys
                                    .filter((k) => k in totals)
                                    .map((k) => (
                                        <div
                                            key={k}
                                            className="rounded-2xl border bg-card p-4"
                                        >
                                            <p className="text-xs text-muted-foreground">
                                                {k}
                                            </p>
                                            <strong className="text-xl tabular-nums">
                                                {k === 'Billets'
                                                    ? totals[k]
                                                    : formatMoney(totals[k])}
                                            </strong>
                                        </div>
                                    ))}
                            </div>
                        </section>
                    ))}
                    <div className="grid gap-4 md:grid-cols-2">
                        {Object.entries(breakdown).map(([key, groups]) => (
                            <section
                                key={key}
                                className="rounded-2xl border bg-card p-4"
                            >
                                <h2 className="mb-3 font-bold">
                                    {labels[key]}
                                </h2>
                                {Object.entries(groups).map(
                                    ([label, group]) => (
                                        <div
                                            className="flex justify-between gap-2 border-t py-2 text-sm"
                                            key={label}
                                        >
                                            <span>
                                                {label || 'Non renseigné'} ·{' '}
                                                {group.count} billets
                                            </span>
                                            <strong>
                                                {formatMoney(group.amount)}
                                            </strong>
                                        </div>
                                    ),
                                )}
                            </section>
                        ))}
                    </div>
                </>
            ) : (
                <>
                    <div className="overflow-auto rounded-2xl border bg-card">
                        <table className="w-full text-left text-sm [&_td]:p-4 [&_th]:p-4">
                            <thead className="bg-muted text-xs">
                                <tr>
                                    <th>Vendeur · Agence</th>
                                    <th>Opération</th>
                                    <th>Montant</th>
                                    <th>Suivi</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                {rows.map((r) => (
                                    <tr
                                        className="border-t align-top"
                                        key={r.uuid + r.type + r.agencyUuid}
                                    >
                                        <td>
                                            <Link
                                                className="font-bold underline-offset-4 hover:underline"
                                                href={url({
                                                    seller: r.seller,
                                                    agency: r.agencyUuid,
                                                    tab:
                                                        r.type === 'Convoyeur'
                                                            ? 'sales'
                                                            : tab,
                                                    q: '',
                                                })}
                                            >
                                                {r.name}
                                            </Link>
                                            <p>{r.agency}</p>
                                            {r.author && (
                                                <p className="text-xs">
                                                    Par {r.author}
                                                </p>
                                            )}
                                        </td>
                                        <td>
                                            <strong>{r.type}</strong>
                                            <p className="text-xs text-muted-foreground">
                                                {r.date}{' '}
                                                {r.support === 'unknown'
                                                    ? ''
                                                    : r.support?.toUpperCase()}{' '}
                                                {r.terminal}
                                            </p>
                                            {r.nature === 'suivi' && (
                                                <small>
                                                    Suivi sans mouvement de
                                                    caisse
                                                </small>
                                            )}
                                            {r.opening && (
                                                <p>Encours antérieur</p>
                                            )}
                                            <p>
                                                {r.operator} {r.reference}
                                            </p>
                                            {r.tickets && (
                                                <details>
                                                    <summary className="cursor-pointer">
                                                        Billets et paiement
                                                    </summary>
                                                    <p>{r.tickets}</p>
                                                    <Link
                                                        className="underline"
                                                        href={tickets.url({
                                                            query: {
                                                                q: r.tickets.split(
                                                                    ' ',
                                                                )[0],
                                                            },
                                                        })}
                                                    >
                                                        Voir le billet
                                                    </Link>
                                                    <p>
                                                        Paiement · {r.payment}
                                                    </p>
                                                    <p>
                                                        {r.method} {r.session}{' '}
                                                        {r.departure}
                                                    </p>
                                                    {r.remittances && (
                                                        <p>
                                                            Reversements convoyeurs ·{' '}
                                                            {r.remittances}
                                                        </p>
                                                    )}
                                                </details>
                                            )}
                                        </td>
                                        <td className="font-bold tabular-nums">
                                            {formatMoney(r.amount)}
                                            {r.count !== undefined && (
                                                <p className="text-xs font-normal">
                                                    {r.count} billets
                                                </p>
                                            )}
                                        </td>
                                        <td>
                                            {states[r.status] ?? r.status}
                                            {r.note && (
                                                <p className="text-destructive">
                                                    {r.note}
                                                </p>
                                            )}
                                            {r.due > 0 && (
                                                <>
                                                    <p>
                                                        Dû ·{' '}
                                                        {formatMoney(r.due)}
                                                    </p>
                                                    {r.pending > 0 && (
                                                        <p>
                                                            En attente ·{' '}
                                                            {formatMoney(
                                                                r.pending,
                                                            )}
                                                        </p>
                                                    )}
                                                    {r.age > 0 && (
                                                        <p>{r.age} jours</p>
                                                    )}
                                                </>
                                            )}
                                            {r.momo > 0 && (
                                                <p>
                                                    MoMo · {formatMoney(r.momo)}
                                                </p>
                                            )}
                                        </td>
                                        <td>
                                            {tab === 'people' &&
                                                manage &&
                                                agencyUuid === r.agencyUuid &&
                                                r.due > r.pending &&
                                                button('declare', r)}
                                            {tab === 'remittances' &&
                                                canReceive &&
                                                agencyUuid === r.agencyUuid && (
                                                    <>
                                                        {r.status ===
                                                            'attested' &&
                                                            (register ? (
                                                                button(
                                                                    'collect',
                                                                    r,
                                                                )
                                                            ) : (
                                                                <Link
                                                                    className="underline"
                                                                    href={cash.url()}
                                                                >
                                                                    Ouvrir ma
                                                                    caisse
                                                                </Link>
                                                            ))}
                                                        {[
                                                            'attested',
                                                            'declared',
                                                        ].includes(r.status) &&
                                                            button(
                                                                'contest',
                                                                r,
                                                            )}
                                                    </>
                                                )}
                                            {tab === 'momo' &&
                                                manage &&
                                                r.status === 'pending' && (
                                                    <>
                                                        {button('validate', r)}
                                                        {button('refuse', r)}
                                                    </>
                                                )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                        {!total && (
                            <p className="p-8 text-center text-muted-foreground">
                                Aucune opération pour cette sélection.
                            </p>
                        )}
                    </div>
                    <footer className="flex items-center justify-between">
                        <span>{total} résultats</span>
                        <div>
                            {page > 1 && (
                                <Link
                                    className="btn btn-ghost"
                                    href={url({ page: page - 1 })}
                                >
                                    Précédent
                                </Link>
                            )}
                            {page * 25 < total && (
                                <Link
                                    className="btn btn-ghost"
                                    href={url({ page: page + 1 })}
                                >
                                    Suivant
                                </Link>
                            )}
                        </div>
                    </footer>
                </>
            )}
            {dialog && (
                <Confirmation
                    {...dialog}
                    register={register}
                    close={() => setDialog(null)}
                />
            )}
        </div>
    );
}
