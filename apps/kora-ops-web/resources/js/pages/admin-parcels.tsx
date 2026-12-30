import { Head, Link, usePage } from '@inertiajs/react';
import {
    Archive,
    ArrowRight,
    Building2,
    CalendarDays,
    CheckCircle2,
    CircleAlert,
    Gauge,
    Loader2,
    MapPin,
    MoreHorizontal,
    Pencil,
    Percent,
    Plus,
    RefreshCw,
    Store,
    Trash2,
    Truck,
} from 'lucide-react';
import { useCallback, useEffect, useMemo, useState } from 'react';
import { toast } from 'sonner';
import { KoraFilterBar } from '@/components/kora-filter-bar';
import type { FilterConfig } from '@/components/kora-filter-bar';
import { KoraStatusBadge } from '@/components/kora-status-badge';
import { KoraTable } from '@/components/kora-table';
import type { TableColumn } from '@/components/kora-table';
import { CapacityDialog } from '@/components/parcels/capacity-dialog';
import type { CapacityPayload } from '@/components/parcels/capacity-dialog';
import { DepositHubDialog } from '@/components/parcels/deposit-hub-dialog';
import { ParcelFieldLabel } from '@/components/parcels/field-label';
import { ParcelButton } from '@/components/parcels/parcel-button';
import { ParcelKpi } from '@/components/parcels/parcel-kpi';
import { ParcelTariffPolicyPanel } from '@/components/parcels/parcel-tariff-policy-panel';
import type {
    CapacityConfigurationResponse,
    CapacityDeparture,
    DepositHub,
    DepositHubPayload,
    LaravelValidationErrors,
    ParcelConfiguration,
    ParcelConfigurationResponse,
} from '@/components/parcels/types';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { parcels as adminParcelsRoute } from '@/routes/administration';
import { configuration as configurationRoute } from '@/routes/parcels/data';
import parcelHubs from '@/routes/parcels/data/hubs';
import type { BreadcrumbItem } from '@/types';

type TabKey = 'hubs' | 'tariff' | 'capacity';

const TABS: Array<{
    key: TabKey;
    label: string;
    description: string;
    icon: React.ComponentType<{ className?: string; strokeWidth?: number }>;
}> = [
    {
        key: 'hubs',
        label: 'Lieux de dépôt',
        description: 'Agences et points partenaires',
        icon: MapPin,
    },
    {
        key: 'tariff',
        label: 'Tarification',
        description: 'Règles et arbitrages',
        icon: Percent,
    },
    {
        key: 'capacity',
        label: 'Capacité des départs',
        description: 'Soute disponible',
        icon: Truck,
    },
];

function xsrfToken(): string {
    const value = document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '';

    return decodeURIComponent(value);
}

function responseMessage(payload: unknown, fallback: string): string {
    if (
        payload !== null &&
        typeof payload === 'object' &&
        'message' in payload &&
        typeof payload.message === 'string'
    ) {
        return payload.message;
    }

    return fallback;
}

function validationErrors(payload: unknown): LaravelValidationErrors {
    if (
        payload !== null &&
        typeof payload === 'object' &&
        'errors' in payload &&
        payload.errors !== null &&
        typeof payload.errors === 'object'
    ) {
        return payload.errors as LaravelValidationErrors;
    }

    return {};
}

function formatDate(value: string | null): string {
    if (value === null) {
        return '—';
    }

    return new Intl.DateTimeFormat('fr-FR', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
    }).format(new Date(value));
}

function formatWeightGrams(value: number | null): string {
    if (value === null) {
        return 'Non renseigné';
    }

    if (value >= 1_000_000) {
        return `${new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 1 }).format(value / 1_000_000)} t`;
    }

    return `${new Intl.NumberFormat('fr-FR').format(value / 1000)} kg`;
}

function formatDepartureTime(value: string): string {
    return new Intl.DateTimeFormat('fr-FR', {
        hour: '2-digit',
        minute: '2-digit',
    })
        .format(new Date(value))
        .replace(':', ' h ');
}

export default function AdminParcelsPage() {
    const { url } = usePage();
    const query = new URL(url, 'https://kora.local').searchParams;
    const selectedTab =
        TABS.find((tab) => tab.key === query.get('tab')) ?? TABS[0];
    const activeTab = selectedTab.key;
    const pageTitle = `Administration des colis : ${selectedTab.label}`;
    const [configuration, setConfiguration] =
        useState<ParcelConfiguration | null>(null);
    const [loading, setLoading] = useState(true);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [forbidden, setForbidden] = useState(false);

    const [dialogOpen, setDialogOpen] = useState(false);
    const [editTarget, setEditTarget] = useState<DepositHub | null>(null);
    const [saving, setSaving] = useState(false);
    const [formError, setFormError] = useState<string | null>(null);
    const [formErrors, setFormErrors] = useState<LaravelValidationErrors>({});

    const [archiveTarget, setArchiveTarget] = useState<DepositHub | null>(null);
    const [deleteTarget, setDeleteTarget] = useState<DepositHub | null>(null);
    const [deleting, setDeleting] = useState(false);
    const [deleteError, setDeleteError] = useState<string | null>(null);
    const [archiving, setArchiving] = useState(false);
    const [archiveError, setArchiveError] = useState<string | null>(null);

    const [capacityRows, setCapacityRows] = useState<CapacityDeparture[]>([]);
    const [capacityDate, setCapacityDate] = useState(() =>
        new Date().toLocaleDateString('en-CA'),
    );
    const [capacityLoading, setCapacityLoading] = useState(false);
    const [capacityError, setCapacityError] = useState<string | null>(null);
    const [capacityTarget, setCapacityTarget] =
        useState<CapacityDeparture | null>(null);
    const [savingCapacity, setSavingCapacity] = useState(false);
    const [capacityFormError, setCapacityFormError] = useState<string | null>(
        null,
    );
    const [capacityFormErrors, setCapacityFormErrors] =
        useState<LaravelValidationErrors>({});

    const loadConfiguration = async () => {
        setLoading(true);
        setLoadError(null);
        setForbidden(false);

        try {
            const response = await fetch(configurationRoute.url(), {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
            });
            const payload = (await response
                .json()
                .catch(() => null)) as ParcelConfigurationResponse | null;

            if (!response.ok || payload === null) {
                setForbidden(response.status === 403);
                setLoadError(
                    responseMessage(
                        payload,
                        'Impossible de charger la configuration Colis.',
                    ),
                );

                return;
            }

            setConfiguration(payload.data);
        } catch {
            setLoadError(
                'Le réseau est instable. La configuration Colis n’a pas pu être chargée.',
            );
        } finally {
            setLoading(false);
        }
    };

    useEffect(() => {
        // Initial server-state hydration; failures are stored for the UI.
        // eslint-disable-next-line react-hooks/set-state-in-effect
        void loadConfiguration();
    }, []);

    const loadCapacity = useCallback(
        async (silent = false) => {
            if (!silent) {
                setCapacityLoading(true);
            }

            setCapacityError(null);

            try {
                const response = await fetch(
                    `/parcels/data/capacity?date=${encodeURIComponent(capacityDate)}`,
                    {
                        credentials: 'same-origin',
                        headers: { Accept: 'application/json' },
                    },
                );
                const payload = (await response
                    .json()
                    .catch(() => null)) as CapacityConfigurationResponse | null;

                if (!response.ok || payload === null) {
                    setCapacityError(
                        responseMessage(
                            payload,
                            'Impossible de charger la capacité des départs.',
                        ),
                    );

                    return;
                }

                setCapacityRows(payload.data.departures);
            } catch {
                setCapacityError(
                    'Le réseau est instable. La capacité des départs n’a pas pu être chargée.',
                );
            } finally {
                if (!silent) {
                    setCapacityLoading(false);
                }
            }
        },
        [capacityDate],
    );

    useEffect(() => {
        if (activeTab === 'capacity' && configuration !== null) {
            // Hydration of a server-side projection when the tab opens.
            // eslint-disable-next-line react-hooks/set-state-in-effect
            void loadCapacity();
        }
    }, [activeTab, configuration, loadCapacity]);

    useEffect(() => {
        if (activeTab !== 'capacity' || configuration === null) {
            return;
        }

        // Silent re-hydration: refreshed rows never touch the dialog inputs,
        // which keep the departure snapshot captured at open time.
        const interval = window.setInterval(() => {
            void loadCapacity(true);
        }, 60_000);
        const onFocus = () => {
            void loadCapacity(true);
        };
        window.addEventListener('focus', onFocus);

        return () => {
            window.clearInterval(interval);
            window.removeEventListener('focus', onFocus);
        };
    }, [activeTab, configuration, loadCapacity]);

    const urlParams = useMemo(() => {
        const query = url.includes('?') ? url.slice(url.indexOf('?') + 1) : '';

        return new URLSearchParams(query);
    }, [url]);

    const search = (urlParams.get('q') ?? '').trim().toLowerCase();
    const typeFilter = urlParams.get('type') ?? '';
    const stateFilter = urlParams.get('state') ?? '';

    const hubs = useMemo(() => configuration?.hubs ?? [], [configuration]);
    const stops = useMemo(
        () => configuration?.options.stops ?? [],
        [configuration],
    );

    const stopsByUuid = useMemo(() => {
        return new Map(stops.map((stop) => [stop.uuid, stop]));
    }, [stops]);

    const partnerPointsByUuid = useMemo(() => {
        return new Map(
            (configuration?.options.partner_points ?? []).map((point) => [
                point.uuid,
                point,
            ]),
        );
    }, [configuration?.options.partner_points]);

    const internalAgenciesByUuid = useMemo(() => {
        return new Map(
            (configuration?.options.internal_agencies ?? []).map((agency) => [
                agency.uuid,
                agency,
            ]),
        );
    }, [configuration?.options.internal_agencies]);

    const linkedAgencyUuids = useMemo(
        () =>
            hubs
                .map((hub) => hub.agency_uuid)
                .filter((uuid): uuid is string => uuid !== null),
        [hubs],
    );

    const linkedPartnerPointUuids = useMemo(
        () =>
            hubs
                .map((hub) => hub.kora_point_uuid)
                .filter((uuid): uuid is string => uuid !== null),
        [hubs],
    );

    const filteredHubs = useMemo(() => {
        return hubs.filter((hub) => {
            if (search !== '') {
                const stop = hub.stop_uuid
                    ? stopsByUuid.get(hub.stop_uuid)
                    : undefined;
                const partnerPoint = hub.kora_point_uuid
                    ? partnerPointsByUuid.get(hub.kora_point_uuid)
                    : undefined;
                const haystack = [
                    hub.name,
                    hub.city,
                    stop?.name,
                    stop?.city,
                    stop?.line_code,
                    partnerPoint?.agency_name,
                    partnerPoint?.address,
                ]
                    .filter(Boolean)
                    .join(' ')
                    .toLowerCase();

                if (!haystack.includes(search)) {
                    return false;
                }
            }

            if (typeFilter !== '' && hub.kind !== typeFilter) {
                return false;
            }

            if (stateFilter === 'active' && (!hub.enabled || hub.archived_at)) {
                return false;
            }

            if (
                stateFilter === 'inactive' &&
                (hub.enabled || hub.archived_at)
            ) {
                return false;
            }

            if (stateFilter === 'archived' && !hub.archived_at) {
                return false;
            }

            return true;
        });
    }, [
        hubs,
        partnerPointsByUuid,
        search,
        stateFilter,
        stopsByUuid,
        typeFilter,
    ]);

    const activeHubs = hubs.filter(
        (hub) => hub.enabled && hub.archived_at === null,
    ).length;
    const partnerHubs = hubs.filter(
        (hub) => hub.kind === 'partner_point' && hub.archived_at === null,
    ).length;
    const archivedHubs = hubs.filter((hub) => hub.archived_at !== null).length;
    const canConfigure = configuration?.permissions.canConfigure === true;
    const canCreateHubs = configuration?.permissions.canCreateHubs === true;
    const canPublishTariffs =
        configuration?.permissions.canPublishTariffs === true;

    const filterConfigs: FilterConfig[] = [
        {
            name: 'type',
            label: 'Type de lieu',
            placeholder: 'Tous les lieux',
            options: [
                { value: 'agency', label: 'Agences internes' },
                { value: 'partner_point', label: 'Points partenaires' },
            ],
        },
        {
            name: 'state',
            label: 'Statut',
            placeholder: 'Tous les statuts',
            options: [
                { value: 'active', label: 'Actifs' },
                { value: 'inactive', label: 'Inactifs' },
                { value: 'archived', label: 'Archivés' },
            ],
        },
    ];

    const saveHub = async (payload: DepositHubPayload) => {
        setSaving(true);
        setFormError(null);
        setFormErrors({});

        try {
            const response = await fetch(parcelHubs.update.url(), {
                method: 'PUT',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-XSRF-TOKEN': xsrfToken(),
                },
                body: JSON.stringify(payload),
            });
            const body = await response.json().catch(() => null);

            if (!response.ok) {
                setFormErrors(validationErrors(body));
                setFormError(
                    responseMessage(
                        body,
                        'Le lieu de dépôt n’a pas été enregistré.',
                    ),
                );

                return;
            }

            setDialogOpen(false);
            toast.success('Lieu de dépôt enregistré.');
            await loadConfiguration();
        } catch {
            setFormError(
                'Le réseau est instable. Le lieu de dépôt n’a pas été enregistré.',
            );
        } finally {
            setSaving(false);
        }
    };

    const archiveHub = async () => {
        if (archiveTarget === null) {
            return;
        }

        setArchiving(true);
        setArchiveError(null);

        try {
            const response = await fetch(
                parcelHubs.archive.url({ hub: archiveTarget.uuid }),
                {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                        'X-XSRF-TOKEN': xsrfToken(),
                    },
                },
            );
            const body = await response.json().catch(() => null);

            if (!response.ok) {
                setArchiveError(
                    responseMessage(
                        body,
                        'Le lieu de dépôt n’a pas été archivé.',
                    ),
                );

                return;
            }

            setArchiveTarget(null);
            toast.success('Lieu de dépôt archivé. L’historique est conservé.');
            await loadConfiguration();
        } catch {
            setArchiveError(
                'Le réseau est instable. Le lieu de dépôt n’a pas été archivé.',
            );
        } finally {
            setArchiving(false);
        }
    };

    const deleteHub = async () => {
        if (deleteTarget === null) {
            return;
        }

        setDeleting(true);
        setDeleteError(null);

        try {
            const response = await fetch(
                parcelHubs.destroy.url({ hub: deleteTarget.uuid }),
                {
                    method: 'DELETE',
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                        'X-XSRF-TOKEN': xsrfToken(),
                    },
                },
            );
            const body = await response.json().catch(() => null);

            if (!response.ok) {
                setDeleteError(
                    responseMessage(
                        body,
                        'Le lieu de dépôt n’a pas été supprimé.',
                    ),
                );

                return;
            }

            setDeleteTarget(null);
            toast.success('Lieu de dépôt supprimé.');
            await loadConfiguration();
        } catch {
            setDeleteError(
                'Le réseau est instable. Le lieu de dépôt n’a pas été supprimé.',
            );
        } finally {
            setDeleting(false);
        }
    };

    const saveCapacity = async (payload: CapacityPayload) => {
        if (capacityTarget === null) {
            return;
        }

        setSavingCapacity(true);
        setCapacityFormError(null);
        setCapacityFormErrors({});

        try {
            const response = await fetch(
                `/parcels/data/departures/${capacityTarget.uuid}/capacity`,
                {
                    method: 'PUT',
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-XSRF-TOKEN': xsrfToken(),
                    },
                    body: JSON.stringify(payload),
                },
            );
            const body = await response.json().catch(() => null);

            if (!response.ok) {
                setCapacityFormErrors(validationErrors(body));
                setCapacityFormError(
                    responseMessage(
                        body,
                        'La capacité du départ n’a pas été enregistrée.',
                    ),
                );

                return;
            }

            setCapacityTarget(null);
            toast.success('Capacité du départ enregistrée.');
            await loadCapacity();
        } catch {
            setCapacityFormError(
                'Le réseau est instable. La capacité n’a pas été enregistrée.',
            );
        } finally {
            setSavingCapacity(false);
        }
    };

    const hubColumns: TableColumn<DepositHub>[] = [
        {
            key: 'hub',
            header: 'Lieu',
            render: (hub) => {
                const stop = hub.stop_uuid
                    ? stopsByUuid.get(hub.stop_uuid)
                    : undefined;
                const partnerPoint = hub.kora_point_uuid
                    ? partnerPointsByUuid.get(hub.kora_point_uuid)
                    : undefined;

                return (
                    <div className="flex items-start gap-3">
                        <span
                            className={
                                hub.kind === 'partner_point'
                                    ? 'grid size-9 shrink-0 place-items-center rounded-xl bg-gold/15 text-gold'
                                    : 'grid size-9 shrink-0 place-items-center rounded-xl bg-kora/10 text-kora'
                            }
                        >
                            {hub.kind === 'partner_point' ? (
                                <Store className="size-4" />
                            ) : (
                                <Building2 className="size-4" />
                            )}
                        </span>
                        <span className="min-w-0">
                            <strong className="block truncate text-sm text-foreground">
                                {hub.name ?? 'Lieu sans nom'}
                            </strong>
                            <small className="mt-0.5 block text-[0.6875rem] text-muted-foreground">
                                {hub.city ?? '—'}
                                {partnerPoint?.address
                                    ? ` · ${partnerPoint.address}`
                                    : ''}
                                {stop?.line_code ? ` · ${stop.line_code}` : ''}
                            </small>
                        </span>
                    </div>
                );
            },
        },
        {
            key: 'kind',
            header: 'Type',
            render: (hub) => (
                <KoraStatusBadge
                    tone={hub.kind === 'partner_point' ? 'gold' : 'navy'}
                    label={
                        hub.kind === 'partner_point'
                            ? 'Point partenaire'
                            : 'Agence interne'
                    }
                />
            ),
        },
        {
            key: 'entity',
            header: 'Entité commerciale',
            render: (hub) => {
                const partnerPoint = hub.kora_point_uuid
                    ? partnerPointsByUuid.get(hub.kora_point_uuid)
                    : undefined;
                const agency = hub.agency_uuid
                    ? internalAgenciesByUuid.get(hub.agency_uuid)
                    : undefined;

                return (
                    <span className="block">
                        <strong className="block text-xs font-semibold text-foreground">
                            {partnerPoint?.agency_name ?? agency?.name ?? '—'}
                        </strong>
                        <small className="mt-0.5 block text-[0.6875rem] text-muted-foreground">
                            {partnerPoint
                                ? (partnerPoint.responsible_name ??
                                  'Responsable non renseigné')
                                : (agency?.country ?? '—')}
                        </small>
                    </span>
                );
            },
        },
        {
            key: 'stop',
            header: 'Arrêt de chargement',
            render: (hub) => {
                const stop = hub.stop_uuid
                    ? stopsByUuid.get(hub.stop_uuid)
                    : undefined;

                if (!stop) {
                    return <span className="text-muted-foreground">—</span>;
                }

                return (
                    <span className="block">
                        <strong className="block text-xs font-semibold text-foreground">
                            {stop.name}
                        </strong>
                        <small className="mt-0.5 block text-[0.6875rem] text-muted-foreground">
                            {stop.line_code ?? '—'} · {stop.city ?? '—'}
                        </small>
                    </span>
                );
            },
        },
        {
            key: 'status',
            header: 'Statut',
            render: (hub) => {
                if (hub.archived_at) {
                    return (
                        <KoraStatusBadge
                            tone="muted"
                            label={`Archivé · ${formatDate(hub.archived_at)}`}
                        />
                    );
                }

                return hub.enabled ? (
                    <KoraStatusBadge tone="emerald" label="Actif" />
                ) : (
                    <KoraStatusBadge tone="muted" label="Inactif" />
                );
            },
        },
        {
            key: 'actions',
            header: '',
            align: 'right',
            render: (hub) => {
                const canEdit = hub.can_update && !hub.archived_at;
                const canArchive = hub.can_archive && !hub.archived_at;

                return (
                    <span className="inline-flex items-center justify-end gap-2">
                        {hub.archived_at && (
                            <span className="text-[0.6875rem] text-muted-foreground">
                                Historique conservé
                            </span>
                        )}
                        {(canEdit || canArchive || hub.can_delete) && (
                            <DropdownMenu>
                                <DropdownMenuTrigger asChild>
                                    <Button
                                        variant="ghost"
                                        size="icon"
                                        aria-label={`Actions pour ${hub.name ?? 'ce lieu de dépôt'}`}
                                    >
                                        <MoreHorizontal className="size-4" />
                                    </Button>
                                </DropdownMenuTrigger>
                                <DropdownMenuContent align="end">
                                    {canEdit && (
                                        <DropdownMenuItem
                                            onClick={() => {
                                                setFormError(null);
                                                setFormErrors({});
                                                setEditTarget(hub);
                                                setDialogOpen(true);
                                            }}
                                        >
                                            <Pencil className="size-4" />
                                            Modifier
                                        </DropdownMenuItem>
                                    )}
                                    {canArchive && (
                                        <DropdownMenuItem
                                            onClick={() => {
                                                setArchiveError(null);
                                                setArchiveTarget(hub);
                                            }}
                                        >
                                            <Archive className="size-4" />
                                            Archiver
                                        </DropdownMenuItem>
                                    )}
                                    {(canEdit || canArchive) &&
                                        hub.can_delete && (
                                            <DropdownMenuSeparator />
                                        )}
                                    {hub.can_delete && (
                                        <DropdownMenuItem
                                            disabled={!hub.deletable}
                                            onClick={() => {
                                                setDeleteError(null);
                                                setDeleteTarget(hub);
                                            }}
                                            className="text-destructive focus:bg-destructive/10 focus:text-destructive"
                                        >
                                            <Trash2 className="size-4 text-destructive" />
                                            <span>
                                                Supprimer
                                                {!hub.deletable && (
                                                    <small className="block text-[0.6875rem] text-muted-foreground">
                                                        Déjà lié à un colis
                                                    </small>
                                                )}
                                            </span>
                                        </DropdownMenuItem>
                                    )}
                                </DropdownMenuContent>
                            </DropdownMenu>
                        )}
                    </span>
                );
            },
        },
    ];

    const capacityColumns: TableColumn<CapacityDeparture>[] = [
        {
            key: 'departure',
            header: 'Départ',
            render: (departure) => (
                <div className="flex items-start gap-3">
                    <span className="grid size-9 shrink-0 place-items-center rounded-xl bg-gold/15 text-gold">
                        <Truck className="size-4" />
                    </span>
                    <span className="min-w-0">
                        <strong className="block text-sm text-foreground">
                            {formatDepartureTime(departure.departure_at)} ·{' '}
                            {departure.line_code ?? 'Ligne'} ·{' '}
                            {departure.line_name ?? 'Sans nom'}
                        </strong>
                        <small className="mt-0.5 block text-[0.6875rem] text-muted-foreground">
                            {departure.bus_registration ??
                                'Immatriculation non renseignée'}
                        </small>
                    </span>
                </div>
            ),
        },
        {
            key: 'passengers',
            header: 'Passagers',
            render: (departure) => (
                <span className="block">
                    <strong className="block font-mono text-xs font-bold text-foreground">
                        {departure.expected_passengers ?? 'Non renseigné'} ·{' '}
                        {departure.boarded_passengers ?? 'Non renseigné'}
                    </strong>
                    <small className="mt-0.5 block text-[0.6875rem] text-muted-foreground">
                        attendus · validés
                    </small>
                </span>
            ),
        },
        {
            key: 'empty',
            header: 'Poids du bus à vide',
            render: (departure) =>
                departure.empty_weight_grams === null ? (
                    <span className="text-xs font-semibold text-amber-700">
                        Non renseignée
                    </span>
                ) : (
                    <span className="font-mono text-xs font-bold text-foreground">
                        {formatWeightGrams(departure.empty_weight_grams)}
                    </span>
                ),
        },
        {
            key: 'loaded',
            header: 'Charge estimée',
            render: (departure) =>
                departure.estimated_loaded_weight_grams === null ? (
                    <span className="text-xs text-muted-foreground">
                        Non calculable
                    </span>
                ) : (
                    <span className="font-mono text-xs font-bold text-foreground">
                        {formatWeightGrams(
                            departure.estimated_loaded_weight_grams,
                        )}
                    </span>
                ),
        },
        {
            key: 'estimated',
            header: 'Max estimé Colis',
            render: (departure) =>
                departure.estimated_maximum_grams === null ? (
                    <span className="text-xs text-muted-foreground">
                        Non calculable
                    </span>
                ) : (
                    <span className="font-mono text-xs font-bold text-sky-700">
                        {formatWeightGrams(departure.estimated_maximum_grams)}
                    </span>
                ),
        },
        {
            key: 'capacity',
            header: 'Capacité définie',
            render: (departure) =>
                departure.capacity_grams === null ? (
                    <span className="text-xs font-semibold text-muted-foreground">
                        À définir
                    </span>
                ) : (
                    <span className="grid gap-0.5">
                        <span className="font-mono text-xs font-bold text-foreground">
                            {formatWeightGrams(departure.capacity_grams)}
                        </span>
                        {departure.capacity_source === 'bus' && (
                            <small className="text-[0.6875rem] leading-4 text-muted-foreground">
                                Par défaut du bus
                            </small>
                        )}
                    </span>
                ),
        },
        {
            key: 'reserved',
            header: 'Colis affectés',
            render: (departure) => (
                <span className="font-mono text-xs font-bold text-foreground">
                    {formatWeightGrams(departure.reserved_grams)}
                </span>
            ),
        },
        {
            key: 'available',
            header: 'Disponible',
            render: (departure) =>
                departure.available_grams === null ? (
                    <span className="text-xs text-muted-foreground">
                        Non calculable
                    </span>
                ) : (
                    <KoraStatusBadge
                        tone={
                            departure.available_grams === 0
                                ? 'destructive'
                                : 'emerald'
                        }
                        label={formatWeightGrams(departure.available_grams)}
                    />
                ),
        },
        {
            key: 'state',
            header: 'État',
            render: (departure) => {
                if (
                    departure.empty_weight_grams === null &&
                    departure.capacity_source !== 'bus'
                ) {
                    return (
                        <span className="grid justify-items-start gap-1">
                            <KoraStatusBadge
                                tone="amber"
                                label="Capacité manquante"
                            />
                            <small className="max-w-56 text-[0.6875rem] leading-4 font-semibold text-amber-700">
                                Poids du bus à vide non renseigné
                            </small>
                        </span>
                    );
                }

                if (departure.review_required) {
                    return (
                        <span className="grid justify-items-start gap-1">
                            <KoraStatusBadge tone="amber" label="À revoir" />
                            <small className="max-w-56 text-[0.6875rem] leading-4 font-semibold text-amber-700">
                                {departure.reserved_grams >
                                (departure.estimated_maximum_grams ??
                                    departure.capacity_grams ??
                                    0)
                                    ? 'Poids affecté au-dessus de l’estimation'
                                    : 'Charge ou plafond à revoir'}
                            </small>
                        </span>
                    );
                }

                if (departure.capacity_grams === null) {
                    return <KoraStatusBadge tone="blue" label="À définir" />;
                }

                if (departure.available_grams === 0) {
                    return (
                        <KoraStatusBadge tone="destructive" label="Complet" />
                    );
                }

                return <KoraStatusBadge tone="emerald" label="Disponible" />;
            },
        },
        {
            key: 'actions',
            header: '',
            align: 'right',
            render: (departure) => {
                if (
                    !canConfigure ||
                    !['scheduled', 'boarding'].includes(departure.status)
                ) {
                    return null;
                }

                return (
                    <ParcelButton
                        type="button"
                        variant="primary"
                        onClick={() => {
                            setCapacityFormError(null);
                            setCapacityFormErrors({});
                            setCapacityTarget(departure);
                        }}
                    >
                        <Gauge className="size-3.5" />
                        {departure.capacity_source !== 'departure'
                            ? 'Définir'
                            : 'Modifier'}
                    </ParcelButton>
                );
            },
        },
    ];

    return (
        <>
            <Head title={pageTitle} />

            <div className="cash-page">
                <div className="kora-page-head mb-6 flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
                    <div>
                        <div className="kora-breadcrumb mb-2 flex items-center gap-1.5 text-[0.6875rem] text-muted-foreground">
                            <span>KORA OPS</span>
                            <span>/</span>
                            <span>Administration</span>
                            <span>/</span>
                            <span>Colis</span>
                            <span>/</span>
                            <span className="font-bold text-foreground">
                                {selectedTab.label}
                            </span>
                        </div>
                        <h1 className="text-[clamp(1.8rem,3vw,2.65rem)] font-extrabold tracking-[-0.055em] text-foreground">
                            {pageTitle}
                        </h1>
                        {activeTab !== 'tariff' && (
                            <p className="mt-1.5 max-w-2xl text-[0.8125rem] leading-6 text-muted-foreground">
                                Supervisez le réseau et administrez les lieux de
                                dépôt, les tarifs et la capacité de soute.
                                L’enregistrement reste réservé au guichet.
                            </p>
                        )}
                    </div>

                    {canCreateHubs && activeTab !== 'tariff' && (
                        <ParcelButton
                            type="button"
                            variant="primary"
                            onClick={() => {
                                setFormError(null);
                                setFormErrors({});
                                setEditTarget(null);
                                setDialogOpen(true);
                            }}
                        >
                            <Plus className="size-4" />
                            Ajouter un lieu de dépôt
                        </ParcelButton>
                    )}
                </div>

                {loading ? (
                    <div className="grid min-h-[16rem] place-items-center rounded-[18px] border border-border bg-card">
                        <div className="flex items-center gap-2 text-sm text-muted-foreground">
                            <Loader2 className="size-4 animate-spin" />
                            Chargement de la configuration Colis…
                        </div>
                    </div>
                ) : forbidden ? (
                    <div className="rounded-[18px] border border-amber-300/70 bg-amber-50 px-5 py-4 text-sm text-amber-900">
                        <div className="flex items-center gap-2 font-bold">
                            <CircleAlert className="size-4" />
                            Périmètre Colis non autorisé
                        </div>
                        <p className="mt-1.5">
                            Votre compte ne dispose pas de `parcels.network`.
                            Contactez l’administration pour obtenir l’accès à la
                            configuration Colis.
                        </p>
                    </div>
                ) : loadError ? (
                    <div className="rounded-[18px] border border-destructive/30 bg-destructive/10 px-5 py-4 text-sm text-destructive">
                        {loadError}
                    </div>
                ) : (
                    <>
                        {activeTab !== 'tariff' && (
                            <section className="relative mb-5 overflow-hidden rounded-[26px] bg-kora px-6 py-6 text-white shadow-[0_24px_55px_rgba(0,29,78,0.18)]">
                                <div className="absolute -top-24 -right-20 size-72 rounded-full border border-white/10" />
                                <div className="absolute right-12 -bottom-28 size-80 rounded-full border border-white/10" />
                                <div className="relative z-10 flex flex-col gap-6 lg:flex-row lg:items-end lg:justify-between">
                                    <div className="max-w-2xl">
                                        <span className="text-[0.6875rem] font-black tracking-[0.18em] text-gold uppercase">
                                            Réseau de dépôt Colis
                                        </span>
                                        <h2 className="mt-3 text-[clamp(1.7rem,3vw,2.6rem)] leading-[1.02] font-extrabold tracking-[-0.055em]">
                                            Chaque colis part
                                            <br />
                                            <em className="text-gold not-italic">
                                                d’un lieu réel.
                                            </em>
                                        </h2>
                                        <p className="mt-3 max-w-xl text-sm leading-6 text-white/65">
                                            Un lieu de dépôt est un guichet, en
                                            agence ou chez un partenaire, où
                                            l’expéditeur remet son colis et où
                                            le destinataire peut le retirer. Il
                                            est rattaché à un arrêt de ligne,
                                            d’où le bus emporte ou dépose les
                                            colis.
                                        </p>
                                    </div>

                                    <div className="grid grid-cols-3 gap-2 sm:min-w-[26rem]">
                                        {[
                                            ['Actifs', activeHubs],
                                            ['Partenaires', partnerHubs],
                                            ['Archivés', archivedHubs],
                                        ].map(([label, value]) => (
                                            <div
                                                key={label}
                                                className="rounded-2xl border border-white/10 bg-white/10 px-4 py-3"
                                            >
                                                <strong className="block text-2xl font-black tracking-[-0.04em] text-white">
                                                    {value}
                                                </strong>
                                                <span className="mt-1 block text-[0.625rem] font-bold tracking-[0.12em] text-white/55 uppercase">
                                                    {label}
                                                </span>
                                            </div>
                                        ))}
                                    </div>
                                </div>
                            </section>
                        )}

                        <nav
                            className="mb-5 grid gap-2 rounded-[18px] border border-border bg-card p-2 sm:grid-cols-2 lg:grid-cols-3"
                            aria-label="Sections Colis"
                        >
                            {TABS.map((tab) => {
                                const Icon = tab.icon;
                                const active = activeTab === tab.key;

                                return (
                                    <Link
                                        key={tab.key}
                                        href={adminParcelsRoute.url({
                                            query: { tab: tab.key },
                                        })}
                                        aria-current={
                                            active ? 'page' : undefined
                                        }
                                        preserveState
                                        preserveScroll
                                        className={
                                            active
                                                ? 'flex items-center gap-3 rounded-[13px] bg-kora px-4 py-3 text-left text-white shadow-sm'
                                                : 'flex items-center gap-3 rounded-[13px] px-4 py-3 text-left text-foreground transition hover:bg-muted'
                                        }
                                    >
                                        <span
                                            className={
                                                active
                                                    ? 'grid size-8 shrink-0 place-items-center rounded-lg bg-white/10 text-gold'
                                                    : 'grid size-8 shrink-0 place-items-center rounded-lg bg-muted text-muted-foreground'
                                            }
                                        >
                                            <Icon className="size-4" />
                                        </span>
                                        <span className="min-w-0">
                                            <strong className="block text-xs font-bold">
                                                {tab.label}
                                            </strong>
                                            <small
                                                className={
                                                    active
                                                        ? 'mt-0.5 block text-[0.625rem] text-white/55'
                                                        : 'mt-0.5 block text-[0.625rem] text-muted-foreground'
                                                }
                                            >
                                                {tab.description}
                                            </small>
                                        </span>
                                    </Link>
                                );
                            })}
                        </nav>

                        {activeTab === 'tariff' ? (
                            <ParcelTariffPolicyPanel
                                canManage={canPublishTariffs}
                            />
                        ) : activeTab === 'capacity' ? (
                            <section className="grid gap-5">
                                <div className="flex flex-wrap items-end justify-between gap-4">
                                    <div className="field">
                                        <ParcelFieldLabel
                                            htmlFor="capacity-date"
                                            icon={CalendarDays}
                                            hint="Aujourd’hui par défaut ; la journée choisie pilote la liste."
                                        >
                                            Date des départs
                                        </ParcelFieldLabel>
                                        <input
                                            id="capacity-date"
                                            type="date"
                                            className="control"
                                            value={capacityDate}
                                            onChange={(event) =>
                                                setCapacityDate(
                                                    event.target.value,
                                                )
                                            }
                                        />
                                    </div>
                                    <p className="max-w-md text-xs leading-5 text-muted-foreground">
                                        Lecture des départs du jour : estimation
                                        de charge, capacité Colis définie et
                                        reste disponible par départ.
                                    </p>
                                </div>

                                {capacityError ? (
                                    <div className="rounded-[18px] border border-destructive/30 bg-destructive/10 px-5 py-4 text-sm text-destructive">
                                        {capacityError}
                                    </div>
                                ) : capacityLoading ? (
                                    <div className="grid min-h-[14rem] place-items-center rounded-[18px] border border-border bg-card">
                                        <div className="flex items-center gap-2 text-sm text-muted-foreground">
                                            <Loader2 className="size-4 animate-spin" />
                                            Chargement des départs…
                                        </div>
                                    </div>
                                ) : (
                                    <KoraTable<CapacityDeparture>
                                        title="Capacité des départs"
                                        variant="finance"
                                        subtitle={`Départs du ${formatDate(capacityDate)} desservant des lieux de dépôt actifs.`}
                                        icon={Truck}
                                        columns={capacityColumns}
                                        data={capacityRows}
                                        rowKey={(departure) => departure.uuid}
                                        emptyIcon={Truck}
                                        emptyTitle="Aucun départ ce jour"
                                        emptyMessage="Aucun départ programmé ne dessert des lieux de dépôt actifs à cette date."
                                        actions={
                                            <ParcelButton
                                                type="button"
                                                variant="ghost"
                                                onClick={() =>
                                                    void loadCapacity()
                                                }
                                                disabled={capacityLoading}
                                            >
                                                <RefreshCw className="size-3.5" />
                                                Actualiser
                                            </ParcelButton>
                                        }
                                    />
                                )}

                                <div className="flex items-start gap-3 rounded-2xl border border-gold/30 bg-gold/10 px-4 py-3 text-xs leading-5 text-foreground/75">
                                    <Gauge className="mt-0.5 size-4 shrink-0 text-gold" />
                                    <p>
                                        L’estimation repose sur le poids du bus
                                        à vide, les passagers attendus, leurs
                                        bagages, l’équipage et la marge de
                                        sécurité ; elle n’est pas un relevé
                                        certifié. Les billets validés sont déjà
                                        compris dans les attendus.
                                    </p>
                                </div>
                            </section>
                        ) : (
                            <section className="grid gap-5">
                                <KoraFilterBar
                                    route="/administration/parcels"
                                    searchPlaceholder="Rechercher un lieu, une ville, une ligne…"
                                    filters={filterConfigs}
                                    label={{
                                        caption: 'Lieux configurés',
                                        value: `${filteredHubs.length} / ${hubs.length}`,
                                    }}
                                />

                                <div className="grid gap-3.5 sm:grid-cols-2 xl:grid-cols-3">
                                    <ParcelKpi
                                        icon={Building2}
                                        label="Agences internes"
                                        hint="Hubs portés par KORA"
                                        value={
                                            hubs.filter(
                                                (hub) =>
                                                    hub.kind === 'agency' &&
                                                    hub.archived_at === null,
                                            ).length
                                        }
                                        tone="navy"
                                        tooltip="Hubs kind = agency non archivés. Les agences déjà rattachées restent comptées ici, mais sont retirées du formulaire d’ajout."
                                    />
                                    <ParcelKpi
                                        icon={Store}
                                        label="Points partenaires"
                                        hint="Hubs portés par un partenaire"
                                        value={partnerHubs}
                                        tone="green"
                                        tooltip="Hubs kind = partner_point non archivés, actifs ou non."
                                    />
                                    <ParcelKpi
                                        icon={CheckCircle2}
                                        label="Prêts à recevoir"
                                        hint="Lieux activés"
                                        value={activeHubs}
                                        tone="gold"
                                        tooltip="Hubs enabled = true et archived_at vide. Seuls ces lieux peuvent être choisis à l’intake."
                                    />
                                </div>

                                <KoraTable<DepositHub>
                                    title="Lieux de dépôt"
                                    variant="finance"
                                    subtitle="Agences internes et points partenaires reliés à un arrêt de ligne."
                                    icon={MapPin}
                                    columns={hubColumns}
                                    data={filteredHubs}
                                    rowKey={(hub) => hub.uuid}
                                    emptyIcon={MapPin}
                                    emptyTitle="Aucun lieu de dépôt"
                                    emptyMessage="Ajustez les filtres ou ajoutez un lieu relié à un arrêt actif."
                                    actions={
                                        <span className="hidden text-[0.6875rem] font-bold text-muted-foreground sm:block">
                                            {filteredHubs.length} lieu
                                            {filteredHubs.length > 1 ? 'x' : ''}
                                        </span>
                                    }
                                />

                                <div className="flex items-start gap-3 rounded-2xl border border-gold/30 bg-gold/10 px-4 py-3 text-xs leading-5 text-foreground/75">
                                    <ArrowRight className="mt-0.5 size-4 shrink-0 text-gold" />
                                    <p>
                                        Un point partenaire n’est proposé que si
                                        son arrêt est desservi dans le bon ordre
                                        par un départ éligible. Aucun transfert
                                        implicite vers une agence n’est créé.
                                    </p>
                                </div>
                            </section>
                        )}
                    </>
                )}
            </div>

            <DepositHubDialog
                open={dialogOpen}
                hub={editTarget}
                onOpenChange={(open) => {
                    if (!saving) {
                        setDialogOpen(open);
                    }
                }}
                internalAgencies={
                    configuration?.options.internal_agencies ?? []
                }
                partnerPoints={configuration?.options.partner_points ?? []}
                stops={configuration?.options.stops ?? []}
                linkedAgencyUuids={linkedAgencyUuids}
                linkedPartnerPointUuids={linkedPartnerPointUuids}
                busy={saving}
                generalError={formError}
                validationErrors={formErrors}
                onSubmit={saveHub}
            />

            <CapacityDialog
                open={capacityTarget !== null}
                onOpenChange={(open) => {
                    if (!open && !savingCapacity) {
                        setCapacityTarget(null);
                        setCapacityFormError(null);
                        setCapacityFormErrors({});
                    }
                }}
                departure={capacityTarget}
                liveDeparture={
                    capacityRows.find(
                        (row) => row.uuid === capacityTarget?.uuid,
                    ) ?? null
                }
                busy={savingCapacity}
                generalError={capacityFormError}
                validationErrors={capacityFormErrors}
                onSubmit={saveCapacity}
            />

            <Dialog
                open={archiveTarget !== null}
                onOpenChange={(open) => {
                    if (!open && !archiving) {
                        setArchiveTarget(null);
                        setArchiveError(null);
                    }
                }}
            >
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>Archiver ce lieu de dépôt ?</DialogTitle>
                        <DialogDescription>
                            Le lieu ne sera plus proposé au guichet. Les colis,
                            et l’historique existants restent conservés.
                        </DialogDescription>
                    </DialogHeader>

                    <div className="rounded-xl border border-border bg-muted/30 px-4 py-3 text-sm">
                        <strong className="block text-foreground">
                            {archiveTarget?.name ?? 'Lieu sans nom'}
                        </strong>
                        <small className="mt-0.5 block text-muted-foreground">
                            {archiveTarget?.kind === 'partner_point'
                                ? 'Point partenaire'
                                : 'Agence interne'}
                            {archiveTarget?.city
                                ? ` · ${archiveTarget.city}`
                                : ''}
                        </small>
                    </div>

                    {archiveError && (
                        <div
                            role="alert"
                            className="rounded-xl border border-destructive/30 bg-destructive/10 px-4 py-3 text-sm text-destructive"
                        >
                            {archiveError}
                        </div>
                    )}

                    <DialogFooter>
                        <ParcelButton
                            type="button"
                            variant="ghost"
                            onClick={() => {
                                setArchiveTarget(null);
                                setArchiveError(null);
                            }}
                            disabled={archiving}
                        >
                            Annuler
                        </ParcelButton>
                        <ParcelButton
                            type="button"
                            variant="destructive"
                            onClick={() => void archiveHub()}
                            disabled={archiving}
                        >
                            {archiving ? (
                                <>
                                    <Loader2 className="size-4 animate-spin" />
                                    Archivage…
                                </>
                            ) : (
                                'Archiver le lieu'
                            )}
                        </ParcelButton>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog
                open={deleteTarget !== null}
                onOpenChange={(open) => {
                    if (!open && !deleting) {
                        setDeleteTarget(null);
                        setDeleteError(null);
                    }
                }}
            >
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>Supprimer ce lieu de dépôt ?</DialogTitle>
                        <DialogDescription>
                            Cette suppression est définitive. Elle est possible
                            uniquement parce que ce lieu n’a jamais été lié à un
                            colis.
                        </DialogDescription>
                    </DialogHeader>

                    <div className="rounded-xl border border-border bg-muted/30 px-4 py-3 text-sm">
                        <strong className="block text-foreground">
                            {deleteTarget?.name ?? 'Lieu sans nom'}
                        </strong>
                        <small className="mt-0.5 block text-muted-foreground">
                            {deleteTarget?.kind === 'partner_point'
                                ? 'Point partenaire'
                                : 'Agence interne'}
                            {deleteTarget?.city
                                ? ` · ${deleteTarget.city}`
                                : ''}
                        </small>
                    </div>

                    {deleteError && (
                        <div
                            role="alert"
                            className="rounded-xl border border-destructive/30 bg-destructive/10 px-4 py-3 text-sm text-destructive"
                        >
                            {deleteError}
                        </div>
                    )}

                    <DialogFooter>
                        <ParcelButton
                            type="button"
                            variant="ghost"
                            onClick={() => {
                                setDeleteTarget(null);
                                setDeleteError(null);
                            }}
                            disabled={deleting}
                        >
                            Annuler
                        </ParcelButton>
                        <ParcelButton
                            type="button"
                            variant="destructive"
                            onClick={() => void deleteHub()}
                            disabled={deleting}
                        >
                            {deleting ? (
                                <>
                                    <Loader2 className="size-4 animate-spin" />
                                    Suppression…
                                </>
                            ) : (
                                'Supprimer définitivement'
                            )}
                        </ParcelButton>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}

AdminParcelsPage.layout = {
    breadcrumbs: [
        {
            title: 'Administration',
            href: '/administration',
        },
        {
            title: 'Colis',
            href: '/administration/parcels',
        } satisfies BreadcrumbItem,
    ],
};
