import { Head, Link, usePage } from '@inertiajs/react';
import {
    CircleAlert,
    Loader2,
    MonitorPlay,
    PackagePlus,
    RotateCcw,
} from 'lucide-react';
import { useCallback, useEffect, useState } from 'react';
import { toast } from 'sonner';
import { ParcelButton } from '@/components/parcels/parcel-button';
import { ParcelIntakeDialog } from '@/components/parcels/parcel-intake-dialog';
import { ParcelListPanel } from '@/components/parcels/parcel-list-panel';
import type {
    LaravelValidationErrors,
    ParcelConfiguration,
    ParcelConfigurationResponse,
    ParcelIntakePayload,
    ParcelIntakeResponse,
    ParcelIntakeResult,
    ParcelQuote,
} from '@/components/parcels/types';
import { configuration as configurationRoute } from '@/routes/parcels/data';
import type { BreadcrumbItem } from '@/types';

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

export default function ParcelsPage() {
    const { url } = usePage();
    const isKoraPoint = url.startsWith('/kora-point');
    const [configuration, setConfiguration] =
        useState<ParcelConfiguration | null>(null);
    const [loading, setLoading] = useState(true);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [forbidden, setForbidden] = useState(false);
    const [intakeOpen, setIntakeOpen] = useState(false);
    const [creatingParcel, setCreatingParcel] = useState(false);
    const [intakeError, setIntakeError] = useState<string | null>(null);
    const [intakeErrors, setIntakeErrors] = useState<LaravelValidationErrors>(
        {},
    );
    const [parcelListRefresh, setParcelListRefresh] = useState(0);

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
                        'Impossible de charger les lieux et départs utiles au guichet.',
                    ),
                );

                return;
            }

            setConfiguration(payload.data);
        } catch {
            setLoadError(
                'Le réseau est instable. Les données du guichet Colis n’ont pas pu être chargées.',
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

    const createParcel = async (
        payload: ParcelIntakePayload,
    ): Promise<ParcelIntakeResult | null> => {
        setCreatingParcel(true);
        setIntakeError(null);
        setIntakeErrors({});

        try {
            const response = await fetch('/parcels/data/intake', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-XSRF-TOKEN': xsrfToken(),
                },
                body: JSON.stringify(payload),
            });
            const body = (await response
                .json()
                .catch(() => null)) as ParcelIntakeResponse | null;

            if (!response.ok || body === null) {
                setIntakeErrors(validationErrors(body));
                setIntakeError(
                    responseMessage(
                        body,
                        'Le colis n’a pas été enregistré. Vérifiez les données et la capacité du départ.',
                    ),
                );

                return null;
            }

            toast.success(`Colis ${body.data.reference} enregistré.`);
            setParcelListRefresh((current) => current + 1);

            return body.data;
        } catch {
            setIntakeError(
                'Le réseau est instable. Le colis n’a pas été enregistré.',
            );

            return null;
        } finally {
            setCreatingParcel(false);
        }
    };

    const quoteParcel = useCallback(
        async (payload: {
            deposit_hub_uuid: string;
            destination_hub_uuid: string;
            weight_grams: number;
        }): Promise<{ quote: ParcelQuote | null; error: string | null }> => {
            try {
                const response = await fetch('/parcels/data/quote', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-XSRF-TOKEN': xsrfToken(),
                    },
                    body: JSON.stringify(payload),
                });
                const body = (await response.json().catch(() => null)) as {
                    data?: ParcelQuote;
                } | null;

                if (!response.ok || body?.data === undefined) {
                    return {
                        quote: null,
                        error: responseMessage(
                            body,
                            'Le devis n’a pas pu être calculé.',
                        ),
                    };
                }

                return { quote: body.data, error: null };
            } catch {
                return {
                    quote: null,
                    error: 'Le réseau est instable. Le devis n’a pas pu être calculé.',
                };
            }
        },
        [],
    );

    const openIntake = () => {
        setIntakeError(null);
        setIntakeErrors({});
        setIntakeOpen(true);
    };

    const hubs = configuration?.hubs ?? [];
    const routes = configuration?.routes ?? [];
    const depositHub = hubs.find(
        (hub) => hub.uuid === configuration?.counter.hub_uuid,
    );
    const stops = configuration?.options.stops ?? [];
    const canIntake = configuration?.permissions.canIntake === true;

    return (
        <>
            <Head title="Enregistrer un colis" />

            <div className="cash-page">
                <div className="kora-page-head mb-6 flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
                    <div>
                        <div className="kora-breadcrumb mb-2 flex items-center gap-1.5 text-[0.6875rem] text-muted-foreground">
                            <span>KORA OPS</span>
                            <span>/</span>
                            <span>{isKoraPoint ? 'KORA POINT' : 'Vente'}</span>
                            <span>/</span>
                            <span className="font-bold text-foreground">
                                Colis
                            </span>
                        </div>
                        <h1 className="text-[clamp(1.8rem,3vw,2.65rem)] font-extrabold tracking-[-0.055em] text-foreground">
                            Enregistrement des colis
                        </h1>
                        <p className="mt-1.5 max-w-2xl text-[0.8125rem] leading-6 text-muted-foreground">
                            Enregistrez, encaissez et suivez les colis de votre
                            périmètre. Les actions de réception et de remise
                            restent contrôlées par le serveur.
                        </p>
                    </div>

                    <div className="flex flex-wrap items-center gap-2">
                        <Link
                            className="btn btn-ghost"
                            href="/record/parcel/mock"
                        >
                            <MonitorPlay className="size-4" />
                            Prototype guichet (démo)
                        </Link>
                        {canIntake && (
                            <ParcelButton
                                type="button"
                                variant="primary"
                                onClick={openIntake}
                            >
                                <PackagePlus className="size-4" />
                                Enregistrer un nouveau colis
                            </ParcelButton>
                        )}
                    </div>
                </div>

                {loading ? (
                    <div className="grid min-h-[16rem] place-items-center rounded-[18px] border border-border bg-card">
                        <div className="flex items-center gap-2 text-sm text-muted-foreground">
                            <Loader2 className="size-4 animate-spin" />
                            Chargement du guichet Colis…
                        </div>
                    </div>
                ) : forbidden ? (
                    <div className="rounded-[18px] border border-amber-300/70 bg-amber-50 px-5 py-4 text-sm text-amber-900">
                        <div className="flex items-center gap-2 font-bold">
                            <CircleAlert className="size-4" />
                            Périmètre Colis non autorisé
                        </div>
                        <p className="mt-1.5">
                            Votre compte ne dispose pas de l’accès opérationnel
                            Colis. Contactez l’administration.
                        </p>
                    </div>
                ) : loadError ? (
                    <div className="flex flex-col gap-3 rounded-[18px] border border-destructive/30 bg-destructive/10 px-5 py-4 text-sm text-destructive sm:flex-row sm:items-center sm:justify-between">
                        <div className="flex items-start gap-2">
                            <CircleAlert className="mt-0.5 size-4 shrink-0" />
                            <p>{loadError}</p>
                        </div>
                        <button
                            className="inline-flex shrink-0 items-center justify-center gap-2 rounded-lg border border-destructive/25 bg-card px-3.5 py-2 font-semibold text-foreground transition-colors hover:bg-muted disabled:cursor-not-allowed disabled:opacity-60"
                            disabled={loading}
                            onClick={() => void loadConfiguration()}
                            type="button"
                        >
                            {loading ? (
                                <Loader2 className="size-4 animate-spin" />
                            ) : (
                                <RotateCcw className="size-4" />
                            )}
                            Réessayer
                        </button>
                    </div>
                ) : (
                    <ParcelListPanel
                        canIntake={canIntake}
                        refreshKey={parcelListRefresh}
                        onCreate={openIntake}
                    />
                )}
            </div>

            <ParcelIntakeDialog
                open={intakeOpen}
                onOpenChange={(open) => {
                    if (!creatingParcel) {
                        setIntakeOpen(open);

                        if (!open) {
                            setIntakeError(null);
                            setIntakeErrors({});
                        }
                    }
                }}
                depositHub={depositHub}
                ambiguousDeposit={configuration?.counter.ambiguous === true}
                hubs={hubs}
                routes={routes}
                stops={stops}
                busy={creatingParcel}
                generalError={intakeError}
                validationErrors={intakeErrors}
                onCreate={createParcel}
                onQuote={quoteParcel}
            />
        </>
    );
}

ParcelsPage.layout = {
    breadcrumbs: [
        {
            title: 'Vente',
            href: '/sale',
        },
        {
            title: 'Enregistrer un colis',
            href: '/record/parcel',
        } satisfies BreadcrumbItem,
    ],
};
