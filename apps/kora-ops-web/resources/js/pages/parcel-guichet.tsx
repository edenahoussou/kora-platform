import { Head, router } from '@inertiajs/react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { toast } from 'sonner';
import {
    describeApiError,
    executeDirectCounterSale,
    fetchLiveQuote,
    fetchRoutingDepartures,
    searchPreregistrations,
} from '@/components/parcel-guichet/api';
import { canDispatch } from '@/components/parcel-guichet/route-choice';
import { ScreenConfirm } from '@/components/parcel-guichet/screen-confirm';
import {
    OUT_OF_GAUGE_DIMENSION,
    ScreenDetails,
    STANDARD_MAX_WEIGHT_KG,
} from '@/components/parcel-guichet/screen-details';
import type { DetailsState } from '@/components/parcel-guichet/screen-details';
import { ScreenPayment } from '@/components/parcel-guichet/screen-payment';
import { ScreenRoute } from '@/components/parcel-guichet/screen-route';
import type { RouteSelection } from '@/components/parcel-guichet/screen-route';
import type { ApprovalStatus } from '@/components/parcel-guichet/tariff-confirmation-panel';
import type {
    ApiItinerary,
    CashSessionInfo,
    CounterPreregistration,
    DirectSaleResponse,
    GoodsCategoryItem,
    HubItem,
    LiveQuote,
    PaymentMethod,
    PreregisteredItem,
    OutOfGaugeCatalogueItem,
} from '@/components/parcel-guichet/types';
import { WorkflowHeader } from '@/components/parcel-guichet/workflow-header';
import { useSaleMetric } from '@/lib/sales-analytics';
import { uuid } from '@/lib/utils';
import { guichet } from '@/routes/sale/parcels';

type ParcelGuichetPageProps = {
    depositHub: HubItem;
    destinations: HubItem[];
    goodsCategories: GoodsCategoryItem[];
    outOfGaugeItems: OutOfGaugeCatalogueItem[];
    tariffVersionNumber: number | null;
    cashSession: CashSessionInfo;
    highValueThresholdFcfa: number;
    isAgencyManager: boolean;
    canCollectPayment: boolean;
    currency: string;
    preregistration: CounterPreregistration | null;
};

export default function ParcelGuichetPage(props: ParcelGuichetPageProps) {
    return (
        <ParcelGuichetWorkflow
            key={props.preregistration?.uuid ?? 'direct'}
            {...props}
        />
    );
}

function ParcelGuichetWorkflow({
    depositHub,
    destinations,
    goodsCategories,
    outOfGaugeItems,
    tariffVersionNumber,
    cashSession,
    highValueThresholdFcfa,
    isAgencyManager,
    canCollectPayment,
    preregistration,
}: ParcelGuichetPageProps) {
    const initialDestination = destinations[0] ?? depositHub;
    const selectedDestination =
        destinations.find(
            (hub) => hub.uuid === preregistration?.destination_hub_uuid,
        ) ?? initialDestination;
    const initialCategory =
        goodsCategories.find(
            (category) => category.code === preregistration?.goods_category,
        ) ?? (preregistration ? undefined : goodsCategories[0]);

    const [step, setStep] = useState(1);
    const [selection, setSelection] = useState<RouteSelection>({
        destination: selectedDestination,
        departure: null,
        freeDeposit: false,
        mode: preregistration ? 'prereg' : 'direct',
        preregItem: preregistration,
    });

    const [details, setDetails] = useState<DetailsState>({
        senderName: preregistration?.sender_name ?? '',
        depositorName: '',
        senderPhone: preregistration?.sender_phone ?? '+229',
        senderNotify: true,
        recipientName: preregistration?.recipient_name ?? '',
        recipientPhone: preregistration?.recipient_phone ?? '+229',
        pickupPointUuid: selectedDestination.uuid,
        recipientNotify: true,
        weightKg: preregistration ? preregistration.weight_grams / 1000 : 0,
        dimension: preregistration?.is_out_of_gauge
            ? OUT_OF_GAUGE_DIMENSION
            : 'Carton M (35 × 25 × 15 cm)',
        nature: initialCategory?.label ?? 'Standard',
        goodsCategory: initialCategory?.code ?? '',
        declaredValue: preregistration?.declared_value ?? 0,
        securityOk: false,
        outOfGaugeItems: preregistration?.out_of_gauge_items ?? [],
    });

    const [method, setMethod] = useState<PaymentMethod>('cash');
    const [tendered, setTendered] = useState(5000);
    const [selectedAccountUuid, setSelectedAccountUuid] = useState<
        string | null
    >(cashSession.payment_accounts[0]?.uuid ?? null);
    const [providerReference, setProviderReference] = useState('');
    const [surchargeRateBasisPoints, setSurchargeRateBasisPoints] = useState<
        number | null
    >(null);
    const [tariffReason, setTariffReason] = useState('');
    const [approvalStatus, setApprovalStatus] =
        useState<ApprovalStatus>('idle');
    const [chargeConfirmed, setChargeConfirmed] = useState(false);
    const [showTariffReview, setShowTariffReview] = useState(true);
    const [submitting, setSubmitting] = useState(false);
    const [directSaleResult, setDirectSaleResult] =
        useState<DirectSaleResponse | null>(null);

    const [itineraryResult, setItineraryResult] = useState<{
        destinationUuid: string;
        items: ApiItinerary[];
        failed?: boolean;
    } | null>(null);
    const itineraries =
        itineraryResult?.destinationUuid === selection.destination.uuid
            ? itineraryResult.items
            : [];
    const loadingItineraries =
        itineraryResult?.destinationUuid !== selection.destination.uuid;
    const [routeAttempt, retryRoute] = useState(0);
    const [preregFailed, setPreregFailed] = useState(false);
    const [saleKey, setSaleKey] = useState(() => uuid());
    const routeFailed = !loadingItineraries && itineraryResult?.failed === true;
    const routeReady =
        !loadingItineraries &&
        !routeFailed &&
        canDispatch({
            origin: depositHub.uuid,
            destination: selection.destination.uuid,
            departure: selection.departure,
            itineraries,
            freeDeposit: selection.freeDeposit,
        });
    const [preregistrations, setPreregistrations] = useState<
        PreregisteredItem[]
    >([]);
    const [loadingPreregs, setLoadingPreregs] = useState(false);
    const [preregSearch, setPreregSearch] = useState('');
    const [preregCount, setPreregCount] = useState(0);
    const [queueFocusRequest, setQueueFocusRequest] = useState(0);
    const latestPreregRequest = useRef(0);

    const [quote, setQuote] = useState<LiveQuote | null>(null);
    const [loadingQuote, setLoadingQuote] = useState(false);
    const isOutOfGauge = details.dimension === OUT_OF_GAUGE_DIMENSION;

    const showToast = useCallback((message: string) => {
        toast(message);
    }, []);

    // Charger les départs quand la destination change
    useEffect(() => {
        if (!selection.destination.uuid || !depositHub.uuid) {
            return;
        }

        let isMounted = true;
        const destinationUuid = selection.destination.uuid;

        fetchRoutingDepartures(depositHub.uuid, destinationUuid)
            .then((data) => {
                if (!isMounted) {
                    return;
                }

                setItineraryResult({ destinationUuid, items: data });
            })
            .catch(() => {
                if (isMounted) {
                    setItineraryResult({
                        destinationUuid,
                        items: [],
                        failed: true,
                    });
                }
            });

        return () => {
            isMounted = false;
        };
    }, [depositHub.uuid, selection.destination.uuid, routeAttempt]);

    // Charger les pré-enregistrements
    const loadPreregistrations = useCallback(
        (search?: string) => {
            const request = ++latestPreregRequest.current;
            setLoadingPreregs(true);
            setPreregFailed(false);
            searchPreregistrations(depositHub.uuid, search)
                .then(({ data, meta }) => {
                    if (request === latestPreregRequest.current) {
                        setPreregistrations(data);

                        if (!search?.trim()) {
                            setPreregCount(meta.total);
                        }
                    }
                })
                .catch(() => {
                    if (request === latestPreregRequest.current) {
                        setPreregistrations([]);
                        setPreregFailed(true);
                    }
                })
                .finally(() => {
                    if (request === latestPreregRequest.current) {
                        setLoadingPreregs(false);
                    }
                });
        },
        [depositHub.uuid],
    );

    const isInitialMount = useRef(true);

    useEffect(() => {
        if (isInitialMount.current) {
            isInitialMount.current = false;
            loadPreregistrations();
        }
    }, [loadPreregistrations]);

    const handlePreregSearchChange = (query: string) => {
        setPreregSearch(query);
        loadPreregistrations(query);
    };

    const openPreregQueue = useCallback(() => {
        setStep(1);
        setQueueFocusRequest((value) => value + 1);
    }, []);
    const clearQueueFocus = useCallback(() => setQueueFocusRequest(0), []);

    // Calcul du devis dynamique en temps réel
    const trackSale = useSaleMetric();
    const refreshQuote = useCallback(
        (signal: AbortSignal) => {
            if (
                !selection.destination.uuid ||
                selection.destination.uuid === depositHub.uuid ||
                !depositHub.uuid ||
                details.weightKg <= 0 ||
                (isOutOfGauge && details.outOfGaugeItems.length === 0)
            ) {
                setQuote(null);
                setLoadingQuote(false);

                return;
            }

            setLoadingQuote(true);
            fetchLiveQuote(
                {
                    deposit_hub_uuid: depositHub.uuid,
                    destination_hub_uuid: selection.destination.uuid,
                    weight_grams: Math.round(details.weightKg * 1000),
                    declared_value: details.declaredValue,
                    goods_category: details.goodsCategory || null,
                    surcharge_basis_points: surchargeRateBasisPoints,
                    is_out_of_gauge: isOutOfGauge,
                    out_of_gauge_items: isOutOfGauge
                        ? details.outOfGaugeItems
                        : null,
                },
                signal,
            )
                .then((data) => {
                    if (signal.aborted) {
                        return;
                    }

                    trackSale({ event: 'search_performed', results: 1 });
                    setQuote(data);
                    setTendered((received) => Math.max(received, data.total));
                })
                .catch((error) => {
                    if (!signal.aborted) {
                        setQuote(null);
                        trackSale({
                            event: 'sale_error',
                            reason: 'unavailable',
                        });
                        showToast(describeApiError(error));
                    }
                })
                .finally(() => {
                    if (!signal.aborted) {
                        setLoadingQuote(false);
                    }
                });
        },
        [
            trackSale,
            isOutOfGauge,
            depositHub.uuid,
            selection.destination.uuid,
            details.weightKg,
            details.declaredValue,
            details.goodsCategory,
            details.outOfGaugeItems,
            surchargeRateBasisPoints,
            showToast,
        ],
    );

    const quoteStepActive = step === 2 || step === 3;

    useEffect(() => {
        if (!quoteStepActive) {
            return;
        }

        const controller = new AbortController();
        const timeout = window.setTimeout(
            () => refreshQuote(controller.signal),
            250,
        );

        return () => {
            controller.abort();
            window.clearTimeout(timeout);
        };
    }, [quoteStepActive, refreshQuote]);

    const referenceRateBasisPoints =
        quote?.rates?.value_reference_basis_points ?? 0;
    const appliedRateBasisPoints =
        surchargeRateBasisPoints ?? referenceRateBasisPoints;
    const approvalRequired = quote?.approval_required ?? false;

    const reasonRequired =
        appliedRateBasisPoints !== referenceRateBasisPoints || approvalRequired;

    const canConfirmCharge =
        quote !== null &&
        !loadingQuote &&
        quote.rates?.value_applied_basis_points === appliedRateBasisPoints &&
        !chargeConfirmed &&
        (!reasonRequired || tariffReason.trim() !== '') &&
        (!approvalRequired || approvalStatus === 'approved');

    const totalTtc = quote?.total ?? 0;
    const canValidate =
        routeReady &&
        canCollectPayment &&
        quote !== null &&
        !loadingQuote &&
        chargeConfirmed &&
        cashSession.is_open &&
        (method === 'cash'
            ? (cashSession.is_partner ||
                  cashSession.cash_opening_balance !== null) &&
              tendered >= totalTtc
            : method === 'mobile_money' &&
              cashSession.payment_accounts.some(
                  (account) => account.uuid === selectedAccountUuid,
              ) &&
              providerReference.trim() !== '');

    const destinationZone = selection.destination.pricing_zone;
    const outOfGaugeComplete =
        !isOutOfGauge ||
        (details.outOfGaugeItems.length > 0 &&
            details.outOfGaugeItems.every((item) => {
                const catalogueItem = outOfGaugeItems.find(
                    (entry) => entry.code === item.code,
                );

                return (
                    destinationZone != null &&
                    catalogueItem != null &&
                    catalogueItem.prices[destinationZone] !== null &&
                    item.quantity > 0 &&
                    (!catalogueItem?.requires_registration_number ||
                        (item.registration_number ?? '').trim() !== '') &&
                    (!catalogueItem?.requires_fuel_drained ||
                        item.fuel_drained === true)
                );
            }));

    const canContinueDetails =
        routeReady &&
        quote !== null &&
        !loadingQuote &&
        details.senderName.trim() !== '' &&
        details.senderPhone.trim().length > 4 &&
        details.recipientName.trim() !== '' &&
        details.recipientPhone.trim().length > 4 &&
        details.securityOk &&
        details.weightKg > 0 &&
        (isOutOfGauge || details.weightKg <= STANDARD_MAX_WEIGHT_KG) &&
        outOfGaugeComplete;

    const resetPricingApproval = useCallback(() => {
        setTariffReason('');
        setApprovalStatus('idle');
        setChargeConfirmed(false);
        setShowTariffReview(true);
    }, []);

    const handleDetailsChange = useCallback(
        (nextDetails: DetailsState) => {
            if (
                nextDetails.weightKg !== details.weightKg ||
                nextDetails.declaredValue !== details.declaredValue ||
                nextDetails.goodsCategory !== details.goodsCategory ||
                nextDetails.outOfGaugeItems !== details.outOfGaugeItems
            ) {
                setQuote(null);
                setLoadingQuote(nextDetails.weightKg > 0);
            }

            setDetails(nextDetails);
            resetPricingApproval();
        },
        [resetPricingApproval, details],
    );

    const handleRouteChange = useCallback(
        (nextSelection: RouteSelection) => {
            setSelection(nextSelection);

            setDetails((prev) => ({
                ...prev,
                pickupPointUuid: nextSelection.destination.uuid,
            }));

            resetPricingApproval();
        },
        [resetPricingApproval],
    );

    const newShipment = useCallback(() => {
        if (preregistration) {
            router.get(guichet.url());

            return;
        }

        setSelection({
            destination: initialDestination,
            departure: null,
            freeDeposit: false,
            mode: 'direct',
            preregItem: null,
        });
        setDetails({
            senderName: '',
            depositorName: '',
            senderPhone: '+229',
            senderNotify: true,
            recipientName: '',
            recipientPhone: '+229',
            pickupPointUuid: initialDestination.uuid,
            recipientNotify: true,
            weightKg: 0,
            dimension: 'Carton M (35 × 25 × 15 cm)',
            nature: goodsCategories[0]?.label ?? 'Standard',
            goodsCategory: goodsCategories[0]?.code ?? '',
            declaredValue: 0,
            securityOk: false,
            outOfGaugeItems: [],
        });
        setMethod('cash');
        setTendered(5000);
        setProviderReference('');
        setSurchargeRateBasisPoints(null);
        setTariffReason('');
        setApprovalStatus('idle');
        setChargeConfirmed(false);
        setShowTariffReview(true);
        setSaleKey(uuid());
        setDirectSaleResult(null);
        setQuote(null);
        setLoadingQuote(false);
        setStep(1);
        showToast('Nouvel envoi ouvert.');
    }, [initialDestination, goodsCategories, preregistration, showToast]);

    // Validation finale et enregistrement atomique
    const handleValidateSale = useCallback(async () => {
        if (!canValidate || submitting) {
            return;
        }

        setSubmitting(true);

        try {
            const result = await executeDirectCounterSale({
                idempotency_key: saleKey,
                deposit_hub_uuid: depositHub.uuid,
                destination_hub_uuid: selection.destination.uuid,
                pickup_point_hub_uuid:
                    details.pickupPointUuid || selection.destination.uuid,
                weight_grams: Math.round(details.weightKg * 1000),
                sender_name: details.senderName,
                depositor_name: details.depositorName.trim() || null,
                sender_phone: details.senderPhone,
                sender_notify: details.senderNotify,
                recipient_name: details.recipientName,
                recipient_phone: details.recipientPhone,
                recipient_notify: details.recipientNotify,
                contents: `Colis ${details.nature} (${details.dimension})`,
                declared_value: details.declaredValue,
                goods_category: details.goodsCategory || null,
                dimensions: details.dimension,
                is_out_of_gauge: isOutOfGauge,
                out_of_gauge_items: isOutOfGauge
                    ? details.outOfGaugeItems.map((item) => ({
                          code: item.code,
                          quantity: item.quantity,
                          registration_number: item.registration_number ?? null,
                          fuel_drained: item.fuel_drained ?? false,
                      }))
                    : null,
                security_declaration: details.securityOk,
                surcharge_basis_points: surchargeRateBasisPoints,
                tariff_reason: tariffReason.trim() || null,
                approve_tariff: approvalStatus === 'approved',
                itinerary_departure_uuids:
                    selection.freeDeposit || !selection.departure
                        ? null
                        : selection.departure.legs.map((l) => l.departure_uuid),
                free_deposit: selection.freeDeposit,
                payment_method: method === 'cash' ? 'cash' : 'mobile_money',
                cash_received_amount:
                    method === 'cash' ? tendered : quote?.total,
                agency_payment_account_uuid:
                    method === 'mobile_money' ? selectedAccountUuid : null,
                provider_reference:
                    method === 'mobile_money' ? providerReference.trim() : null,
                mobile_money_network:
                    method === 'mobile_money'
                        ? cashSession.payment_accounts.find(
                              (a) => a.uuid === selectedAccountUuid,
                          )?.network
                        : null,
                preregistered_parcel_uuid:
                    selection.mode === 'prereg'
                        ? selection.preregItem?.uuid
                        : null,
            });

            setDirectSaleResult(result);
            setStep(4);
            showToast(
                `Colis ${result.parcel.reference} enregistré et encaissé avec succès.`,
            );

            if (result.assignment_warning) {
                toast.warning(
                    `Colis non affecté au car : ${result.assignment_warning}`,
                );
            }
        } catch (error) {
            showToast(describeApiError(error));
        } finally {
            setSubmitting(false);
        }
    }, [
        canValidate,
        saleKey,
        submitting,
        depositHub.uuid,
        selection,
        details,
        isOutOfGauge,
        surchargeRateBasisPoints,
        tariffReason,
        approvalStatus,
        method,
        tendered,
        quote,
        selectedAccountUuid,
        providerReference,
        cashSession.payment_accounts,
        showToast,
    ]);

    // Raccourcis clavier
    useEffect(() => {
        const onKey = (event: KeyboardEvent) => {
            if (event.altKey && event.key === 'Enter' && step === 1) {
                event.preventDefault();

                if (routeReady) {
                    setStep(2);
                }
            } else if (event.altKey && event.key === 'Enter' && step === 2) {
                event.preventDefault();

                if (canContinueDetails) {
                    setStep(3);
                }
            } else if (event.key === 'Enter' && step === 3) {
                const target = event.target as HTMLElement | null;

                if (
                    canValidate &&
                    target?.tagName !== 'INPUT' &&
                    target?.tagName !== 'SELECT' &&
                    target?.tagName !== 'TEXTAREA'
                ) {
                    event.preventDefault();
                    handleValidateSale();
                }
            } else if (event.altKey && event.key.toLowerCase() === 'n') {
                event.preventDefault();

                newShipment();
            } else if (event.altKey && event.key.toLowerCase() === 'r') {
                event.preventDefault();
                openPreregQueue();
            }
        };
        window.addEventListener('keydown', onKey);

        return () => window.removeEventListener('keydown', onKey);
    }, [
        step,
        routeReady,
        canContinueDetails,
        canValidate,
        newShipment,
        openPreregQueue,
        handleValidateSale,
    ]);

    useEffect(() => {
        window.scrollTo({ top: 0 });
    }, [step]);

    const pickupPoints = useMemo(
        () =>
            preregistration
                ? [selection.destination]
                : destinations.filter(
                      (d) => d.city === selection.destination.city,
                  ),
        [destinations, preregistration, selection.destination],
    );

    return (
        <>
            <Head title="Enregistrement Colis Guichet · KORA OPS">
                <link
                    href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20..48,100..700,0..1,-50..200"
                    rel="stylesheet"
                />
            </Head>

            <div className="flex min-h-full flex-col font-sans text-foreground">
                <WorkflowHeader
                    currentStep={step}
                    mode={selection.mode}
                    onModeChange={(mode) =>
                        mode === 'prereg' ? openPreregQueue() : newShipment()
                    }
                    preregCount={preregCount}
                />

                {preregistration && step < 4 && (
                    <div className="mt-3 rounded-lg border border-gold/35 bg-gold/10 px-3 py-2 text-sm">
                        <p className="font-semibold">
                            Pré-enregistrement {preregistration.reference} ·{' '}
                            {preregistration.sender_name}
                        </p>
                        {preregistration.contents && (
                            <p className="mt-1 text-muted-foreground">
                                {preregistration.contents}
                            </p>
                        )}
                    </div>
                )}

                {!canCollectPayment && step < 4 && (
                    <p
                        className="mt-3 rounded-lg border border-border bg-muted px-3 py-2 text-sm text-foreground"
                        role="status"
                    >
                        Votre compte permet de calculer un devis, pas
                        d’encaisser. L’enregistrement se fait avec un compte
                        d’agence.
                    </p>
                )}

                <div
                    className="parcel-workflow-stage-enter flex flex-1 flex-col"
                    key={step}
                >
                    {step === 1 && (
                        <ScreenRoute
                            depositHub={depositHub}
                            destinations={destinations}
                            itineraries={itineraries}
                            loadingItineraries={loadingItineraries}
                            loadingPreregs={loadingPreregs}
                            onChange={handleRouteChange}
                            routeReady={routeReady}
                            routeFailed={routeFailed}
                            onRetryRoute={() => {
                                setItineraryResult(null);
                                retryRoute((x) => x + 1);
                            }}
                            preregFailed={preregFailed}
                            onRetryPreregs={() =>
                                loadPreregistrations(preregSearch)
                            }
                            onContinue={() => routeReady && setStep(2)}
                            onPreregSearchChange={handlePreregSearchChange}
                            preregSearch={preregSearch}
                            preregCount={preregCount}
                            queueFocusRequest={queueFocusRequest}
                            onQueueFocusHandled={clearQueueFocus}
                            preregistrations={preregistrations}
                            selection={selection}
                        />
                    )}

                    {step === 2 && (
                        <ScreenDetails
                            canContinue={canContinueDetails}
                            depositHub={depositHub}
                            destination={selection.destination}
                            details={details}
                            goodsCategories={goodsCategories}
                            isOutOfGauge={isOutOfGauge}
                            loadingQuote={loadingQuote}
                            outOfGaugeItems={outOfGaugeItems}
                            tariffVersionNumber={tariffVersionNumber}
                            onBack={() => {
                                setQuote(null);
                                setLoadingQuote(false);
                                setStep(1);
                            }}
                            onChange={handleDetailsChange}
                            onContinue={() => setStep(3)}
                            pickupPoints={pickupPoints}
                            quote={quote}
                        />
                    )}

                    {step === 3 && (
                        <ScreenPayment
                            appliedRateBasisPoints={appliedRateBasisPoints}
                            approvalRequired={approvalRequired}
                            approvalStatus={approvalStatus}
                            canConfirmCharge={canConfirmCharge}
                            canCollectPayment={canCollectPayment}
                            canValidate={canValidate}
                            cashSession={cashSession}
                            chargeConfirmed={chargeConfirmed}
                            declaredValue={details.declaredValue}
                            departure={selection.departure}
                            depositHub={depositHub}
                            destination={selection.destination}
                            dimensionLabel={details.dimension}
                            freeDeposit={selection.freeDeposit}
                            highValueThresholdFcfa={highValueThresholdFcfa}
                            isAgencyManager={isAgencyManager}
                            method={method}
                            nature={details.nature}
                            onAccountUuidChange={setSelectedAccountUuid}
                            onApprove={() => {
                                setApprovalStatus('approved');
                                showToast(
                                    'Accord du Responsable d’Agence validé pour ce tarif.',
                                );
                            }}
                            onBack={() => {
                                setShowTariffReview(true);
                                setStep(2);
                            }}
                            onConfirmCharge={() => {
                                if (canConfirmCharge) {
                                    setChargeConfirmed(true);
                                    setShowTariffReview(false);
                                    showToast(
                                        canCollectPayment
                                            ? 'Charge confirmée. Le paiement est débloqué.'
                                            : 'Devis confirmé.',
                                    );
                                }
                            }}
                            onEditCharge={() => {
                                setChargeConfirmed(false);
                                setShowTariffReview(true);
                            }}
                            onMethodChange={setMethod}
                            onProviderReferenceChange={setProviderReference}
                            onRateChange={(rate) => {
                                if (rate !== surchargeRateBasisPoints) {
                                    setQuote(null);
                                }

                                setSurchargeRateBasisPoints(rate);
                                setTariffReason('');
                                setApprovalStatus('idle');
                                setChargeConfirmed(false);
                            }}
                            onReasonChange={(reason) => {
                                setTariffReason(reason);
                                setApprovalStatus((status) =>
                                    status === 'approved' ||
                                    status === 'pending'
                                        ? 'idle'
                                        : status,
                                );
                                setChargeConfirmed(false);
                            }}
                            onRequestApproval={() => {
                                if (tariffReason.trim() !== '') {
                                    setApprovalStatus('pending');
                                    showToast(
                                        'Demande transmise au Responsable.',
                                    );
                                }
                            }}
                            onResetRate={() => {
                                setSurchargeRateBasisPoints(null);
                                resetPricingApproval();
                            }}
                            onTenderedChange={setTendered}
                            onValidate={handleValidateSale}
                            providerReference={providerReference}
                            quote={quote}
                            reason={tariffReason}
                            referenceRateBasisPoints={referenceRateBasisPoints}
                            selectedAccountUuid={selectedAccountUuid}
                            showTariffReview={showTariffReview}
                            submitting={submitting}
                            tendered={tendered}
                            weightKg={details.weightKg}
                        />
                    )}

                    {step === 4 && directSaleResult && (
                        <ScreenConfirm
                            departure={selection.departure}
                            onNewShipment={newShipment}
                            result={directSaleResult}
                            showToast={showToast}
                        />
                    )}
                </div>
            </div>
        </>
    );
}
