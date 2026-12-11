import { Head } from '@inertiajs/react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import {
    computeQuote,
    DEPARTURES_BY_DESTINATION,
    DESTINATIONS,
    DIMENSIONS,
    HIGH_VALUE_APPROVAL_THRESHOLD_FCFA,
    PICKUP_POINTS,
    todayRef,
    valueSurchargeBasisPoints,
} from '@/components/parcel-mock/mock-data';
import type { PaymentMethod } from '@/components/parcel-mock/mock-data';
import { ScreenConfirm } from '@/components/parcel-mock/screen-confirm';
import { ScreenDetails } from '@/components/parcel-mock/screen-details';
import type { DetailsState } from '@/components/parcel-mock/screen-details';
import { ScreenPayment } from '@/components/parcel-mock/screen-payment';
import { ScreenRoute } from '@/components/parcel-mock/screen-route';
import type { RouteSelection } from '@/components/parcel-mock/screen-route';
import type { MockApprovalStatus } from '@/components/parcel-mock/tariff-confirmation-panel';
import { WorkflowHeader } from '@/components/parcel-mock/workflow-header';

const INITIAL_SELECTION: RouteSelection = {
    destination: DESTINATIONS[0],
    departureId: 'vip-042',
    freeDeposit: false,
    mode: 'direct',
    preregRef: null,
    preregName: null,
};

const INITIAL_DETAILS: DetailsState = {
    senderName: 'Bio Bio Salifou',
    senderPhone: '+229 97 12 34 56',
    senderNotify: true,
    recipientName: 'Ousmane Traoré',
    recipientPhone: '+229 95 88 77 66',
    pickupPoint: 0,
    recipientNotify: true,
    weight: 12.5,
    dimension: 2,
    nature: 'standard',
    declaredValue: 150000,
    securityOk: true,
};

export default function ParcelGuichetMockPage() {
    const [step, setStep] = useState(1);
    const [selection, setSelection] =
        useState<RouteSelection>(INITIAL_SELECTION);
    const [details, setDetails] = useState<DetailsState>(INITIAL_DETAILS);
    const [method, setMethod] = useState<PaymentMethod>('cash');
    const [tendered, setTendered] = useState(10000);
    const [surchargeRateBasisPoints, setSurchargeRateBasisPoints] = useState(
        () => valueSurchargeBasisPoints(INITIAL_DETAILS.declaredValue),
    );
    const [tariffReason, setTariffReason] = useState('');
    const [approvalStatus, setApprovalStatus] =
        useState<MockApprovalStatus>('idle');
    const [chargeConfirmed, setChargeConfirmed] = useState(false);
    const [showTariffReview, setShowTariffReview] = useState(true);
    const [toast, setToast] = useState<string | null>(null);
    const toastTimer = useRef<number | null>(null);

    const parcelRef = useMemo(() => todayRef(), []);

    const departures =
        DEPARTURES_BY_DESTINATION[selection.destination.id] ?? [];
    const departure = selection.freeDeposit
        ? null
        : (departures.find((d) => d.id === selection.departureId) ?? null);

    const quote = useMemo(
        () =>
            computeQuote(
                details.weight,
                details.nature,
                details.declaredValue,
                selection.destination.international === true,
                surchargeRateBasisPoints,
            ),
        [
            details.weight,
            details.nature,
            details.declaredValue,
            selection,
            surchargeRateBasisPoints,
        ],
    );

    const showToast = useCallback((message: string) => {
        setToast(message);

        if (toastTimer.current !== null) {
            window.clearTimeout(toastTimer.current);
        }

        toastTimer.current = window.setTimeout(() => setToast(null), 2800);
    }, []);

    const approvalRequired =
        details.declaredValue > HIGH_VALUE_APPROVAL_THRESHOLD_FCFA ||
        surchargeRateBasisPoints > quote.referenceSurchargeBasisPoints;
    const reasonRequired =
        surchargeRateBasisPoints !== quote.referenceSurchargeBasisPoints ||
        approvalRequired;
    const canConfirmCharge =
        !chargeConfirmed &&
        (!reasonRequired || tariffReason.trim() !== '') &&
        (!approvalRequired || approvalStatus === 'approved');
    const canValidate =
        chargeConfirmed && (method !== 'cash' || tendered >= quote.ttc);
    const canContinueDetails =
        details.senderName.trim() !== '' &&
        details.recipientName.trim() !== '' &&
        details.securityOk &&
        details.weight > 0;

    const resetPricingApproval = useCallback(() => {
        setTariffReason('');
        setApprovalStatus('idle');
        setChargeConfirmed(false);
        setShowTariffReview(true);
    }, []);

    const handleDetailsChange = useCallback(
        (nextDetails: DetailsState) => {
            setDetails(nextDetails);
            setSurchargeRateBasisPoints(
                valueSurchargeBasisPoints(nextDetails.declaredValue),
            );
            resetPricingApproval();
        },
        [resetPricingApproval],
    );

    const handleRouteChange = useCallback(
        (nextSelection: RouteSelection) => {
            setSelection(nextSelection);
            resetPricingApproval();
        },
        [resetPricingApproval],
    );

    const newShipment = useCallback(() => {
        setSelection(INITIAL_SELECTION);
        setDetails(INITIAL_DETAILS);
        setMethod('cash');
        setTendered(10000);
        setSurchargeRateBasisPoints(
            valueSurchargeBasisPoints(INITIAL_DETAILS.declaredValue),
        );
        setTariffReason('');
        setApprovalStatus('idle');
        setChargeConfirmed(false);
        setShowTariffReview(true);
        setStep(1);
        showToast('Nouvel envoi ouvert (démonstration).');
    }, [showToast]);

    useEffect(() => {
        const onKey = (event: KeyboardEvent) => {
            if (event.altKey && event.key === 'Enter' && step === 1) {
                event.preventDefault();
                setStep(2);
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
                    target?.tagName !== 'SELECT'
                ) {
                    event.preventDefault();
                    setStep(4);
                    showToast('Encaissement validé (simulation).');
                }
            } else if (event.altKey && event.key.toLowerCase() === 'n') {
                event.preventDefault();

                if (step === 4) {
                    newShipment();
                } else {
                    setSelection((prev) => ({ ...prev, mode: 'direct' }));
                }
            } else if (event.altKey && event.key.toLowerCase() === 'r') {
                event.preventDefault();
                setSelection((prev) => ({ ...prev, mode: 'prereg' }));
            }
        };
        window.addEventListener('keydown', onKey);

        return () => window.removeEventListener('keydown', onKey);
    }, [step, canContinueDetails, canValidate, newShipment, showToast]);

    useEffect(() => {
        window.scrollTo({ top: 0 });
    }, [step]);

    return (
        <>
            <Head title="Guichet Colis · Prototype">
                <link
                    href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20..48,100..700,0..1,-50..200"
                    rel="stylesheet"
                />
            </Head>

            <div className="flex min-h-full flex-col bg-mist font-sans text-graphite">
                <div className="border-b border-pg-line bg-pg-goldsoft/60 px-6 py-1.5 text-center text-[11px] font-bold text-pg-goldink">
                    Démonstration — données fictives, aucune écriture, aucun
                    paiement, aucune impression réelle
                </div>

                <WorkflowHeader
                    currentStep={step}
                    mode={selection.mode}
                    onModeChange={(mode) =>
                        setSelection((previous) => ({ ...previous, mode }))
                    }
                />

                <div
                    className="parcel-mock-stage-enter flex flex-1 flex-col"
                    key={step}
                >
                    {step === 1 && (
                        <ScreenRoute
                            onChange={handleRouteChange}
                            onContinue={() => setStep(2)}
                            selection={selection}
                            showToast={showToast}
                        />
                    )}

                    {step === 2 && (
                        <ScreenDetails
                            departure={departure}
                            destination={selection.destination}
                            details={details}
                            freeDeposit={selection.freeDeposit}
                            onBack={() => setStep(1)}
                            onChange={handleDetailsChange}
                            onContinue={() => setStep(3)}
                            quote={quote}
                        />
                    )}

                    {step === 3 && (
                        <ScreenPayment
                            declaredValue={details.declaredValue}
                            departure={departure}
                            destination={selection.destination}
                            dimensionLabel={DIMENSIONS[details.dimension]}
                            freeDeposit={selection.freeDeposit}
                            method={method}
                            nature={details.nature}
                            onBack={() => {
                                setShowTariffReview(true);
                                setStep(2);
                            }}
                            onMethodChange={setMethod}
                            onTenderedChange={setTendered}
                            approvalRequired={approvalRequired}
                            approvalStatus={approvalStatus}
                            appliedRateBasisPoints={surchargeRateBasisPoints}
                            canConfirmCharge={canConfirmCharge}
                            chargeConfirmed={chargeConfirmed}
                            showTariffReview={showTariffReview}
                            onApprove={() => {
                                setApprovalStatus('approved');
                                showToast(
                                    'Accord du Responsable simulé et associé à ce tarif.',
                                );
                            }}
                            onConfirmCharge={() => {
                                if (canConfirmCharge) {
                                    setChargeConfirmed(true);
                                    setShowTariffReview(false);
                                    showToast(
                                        'Charge confirmée. Le paiement est maintenant autorisé (simulation).',
                                    );
                                }
                            }}
                            onEditCharge={() => {
                                setChargeConfirmed(false);
                                setShowTariffReview(true);
                            }}
                            onRateChange={(rateBasisPoints) => {
                                setSurchargeRateBasisPoints(rateBasisPoints);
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
                                        'Demande transmise au Responsable (simulation).',
                                    );
                                }
                            }}
                            onResetRate={() => {
                                setSurchargeRateBasisPoints(
                                    quote.referenceSurchargeBasisPoints,
                                );
                                resetPricingApproval();
                            }}
                            referenceRateBasisPoints={
                                quote.referenceSurchargeBasisPoints
                            }
                            reason={tariffReason}
                            onValidate={() => {
                                if (canValidate) {
                                    setStep(4);
                                    showToast(
                                        'Encaissement validé (simulation).',
                                    );
                                }
                            }}
                            parcelRef={parcelRef}
                            quote={quote}
                            senderName={details.senderName}
                            showToast={showToast}
                            tendered={tendered}
                            weight={details.weight}
                        />
                    )}

                    {step === 4 && (
                        <ScreenConfirm
                            departure={departure}
                            destination={selection.destination}
                            details={details}
                            method={method}
                            onNewShipment={newShipment}
                            parcelRef={parcelRef}
                            pickupPointLabel={
                                (PICKUP_POINTS[selection.destination.id] ?? [])[
                                    details.pickupPoint
                                ] ?? selection.destination.full
                            }
                            quote={quote}
                            showToast={showToast}
                            tendered={tendered}
                        />
                    )}
                </div>

                {toast && (
                    <div className="fixed right-6 bottom-20 z-50 flex items-center gap-2 rounded-lg bg-kora px-4 py-3 text-[12px] text-white shadow-lg">
                        <span className="material-symbols-outlined text-[18px] text-gold">
                            check_circle
                        </span>
                        <span>{toast}</span>
                    </div>
                )}
            </div>
        </>
    );
}
