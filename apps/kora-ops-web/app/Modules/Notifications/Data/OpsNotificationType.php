<?php

namespace App\Modules\Notifications\Data;

/**
 * Événements opérationnels boarding notifiés au convoyeur et aux opérateurs
 * OPS. Le code (valeur de l'enum) est le contrat renvoyé aux clients.
 */
enum OpsNotificationType: string
{
    case DepartureAssigned = 'departure_assigned';
    case DepartureModified = 'departure_modified';
    case ManifestStale = 'manifest_stale';
    case TerminalRevoked = 'terminal_revoked';
    case ScanConflict = 'scan_conflict';
    case OperationRejected = 'operation_rejected';
    case SyncCompleted = 'sync_completed';
    case SyncFailed = 'sync_failed';
    case NoShowClosed = 'no_show_closed';
    case PrintError = 'print_error';

    /** Le convoyeur a marqué le bus parti (MEZ-98). Information, sans e-mail. */
    case DepartureDeparted = 'departure_departed';

    /** Incident signalé par un convoyeur : panne, retard, autre (MEZ-98). */
    case IncidentReported = 'incident_reported';

    /** Incident grave (accident, sécurité) : alerte critique, non désactivable. */
    case IncidentCritical = 'incident_critical';

    case FiscalizationFailed = 'fiscalization_failed';
    case CashVarianceSubmitted = 'cash_variance_submitted';
    case CashSessionLeftOpen = 'cash_session_left_open';
    case CashSessionForceClosed = 'cash_session_force_closed';
    case AssistedBookingRequested = 'assisted_booking_requested';
    case AssistedBookingReassigned = 'assisted_booking_reassigned';
    case DepartureDelayed = 'departure_delayed';
    case ParcelIncident = 'parcel_incident';
    case ParcelPaymentReconciliation = 'parcel_payment_reconciliation';

    /** Un paiement a été encaissé sans billet émis, ou ne correspond pas au prix attendu. */
    case PaymentNeedsSettlement = 'payment_needs_settlement';

    /** Un billet a été vendu et émis : alerte informative pour les OPS connectés. */
    case TicketSaleCompleted = 'ticket_sale_completed';

    case OnboardRemittanceDeclared = 'onboard_remittance_declared';
    case OnboardRemittanceConductorConfirmed = 'onboard_remittance_conductor_confirmed';
    case OnboardRemittanceRejected = 'onboard_remittance_rejected';
    case OnboardMomoPending = 'onboard_momo_pending';
    case OnboardMomoRejected = 'onboard_momo_rejected';

    public const string ASSISTED_BOOKING_REQUEST_MESSAGE = 'Un voyageur souhaite terminer sa réservation avec votre aide. Ouvrez la demande pour consulter le trajet et prendre contact avec lui.';

    public const string TICKET_SALE_MESSAGE = 'Un nouveau billet a été vendu et émis. Ouvrez le départ pour consulter le manifeste.';

    public function severity(): OpsNotificationSeverity
    {
        return match ($this) {
            self::TerminalRevoked, self::ScanConflict, self::IncidentCritical, self::FiscalizationFailed, self::ParcelIncident, self::ParcelPaymentReconciliation, self::PaymentNeedsSettlement => OpsNotificationSeverity::Critical,
            self::ManifestStale, self::OperationRejected, self::SyncFailed, self::PrintError, self::IncidentReported, self::CashSessionLeftOpen, self::CashSessionForceClosed, self::OnboardRemittanceRejected, self::OnboardMomoRejected => OpsNotificationSeverity::Warning,
            self::DepartureAssigned, self::DepartureModified, self::SyncCompleted, self::NoShowClosed, self::DepartureDeparted, self::CashVarianceSubmitted, self::AssistedBookingRequested, self::AssistedBookingReassigned, self::DepartureDelayed, self::TicketSaleCompleted, self::OnboardRemittanceDeclared, self::OnboardRemittanceConductorConfirmed, self::OnboardMomoPending => OpsNotificationSeverity::Info,
        };
    }

    public function title(): string
    {
        return match ($this) {
            self::DepartureAssigned => 'Départ affecté',
            self::DepartureModified => 'Départ modifié',
            self::ManifestStale => 'Manifeste à actualiser',
            self::TerminalRevoked => 'Terminal révoqué',
            self::ScanConflict => 'Conflit de scan',
            self::OperationRejected => 'Opérations rejetées',
            self::SyncCompleted => 'Synchronisation terminée',
            self::SyncFailed => 'Synchronisation échouée',
            self::NoShowClosed => 'No-show clôturés',
            self::PrintError => 'Erreur d’impression',
            self::DepartureDeparted => 'Bus parti',
            self::IncidentReported => 'Incident signalé',
            self::IncidentCritical => 'Incident grave signalé',
            self::FiscalizationFailed => 'Échec de fiscalisation',
            self::CashVarianceSubmitted => 'Écart de caisse à approuver',
            self::CashSessionLeftOpen => 'Caisse non clôturée',
            self::CashSessionForceClosed => 'Caisse clôturée de force',
            self::AssistedBookingRequested => 'Un voyageur a besoin d’aide pour réserver',
            self::AssistedBookingReassigned => 'Demande réaffectée',
            self::DepartureDelayed => 'Départ retardé',
            self::ParcelIncident => 'Incident Colis',
            self::ParcelPaymentReconciliation => 'Paiement Colis à rapprocher',
            self::PaymentNeedsSettlement => 'Paiement à régulariser',
            self::TicketSaleCompleted => 'Nouveau billet vendu',
            self::OnboardRemittanceDeclared => 'Reversement convoyeur déclaré',
            self::OnboardRemittanceConductorConfirmed => 'Reversement convoyeur confirmé',
            self::OnboardRemittanceRejected => 'Reversement convoyeur rejeté',
            self::OnboardMomoPending => 'Mobile Money à vérifier',
            self::OnboardMomoRejected => 'Mobile Money rejeté',
        };
    }

    public function action(): OpsNotificationAction
    {
        return match ($this) {
            self::DepartureAssigned, self::DepartureModified, self::NoShowClosed, self::DepartureDeparted, self::IncidentReported, self::IncidentCritical, self::DepartureDelayed, self::TicketSaleCompleted => OpsNotificationAction::OpenDeparture,
            self::ManifestStale => OpsNotificationAction::RefreshManifest,
            self::TerminalRevoked => OpsNotificationAction::Reauthenticate,
            self::ScanConflict => OpsNotificationAction::ReviewScanConflict,
            self::OperationRejected => OpsNotificationAction::ReviewRejectedOperations,
            self::SyncFailed => OpsNotificationAction::RetrySync,
            self::PrintError => OpsNotificationAction::CheckPrinter,
            self::SyncCompleted => OpsNotificationAction::None,
            self::FiscalizationFailed, self::CashVarianceSubmitted, self::CashSessionLeftOpen, self::CashSessionForceClosed, self::AssistedBookingRequested, self::AssistedBookingReassigned, self::ParcelIncident, self::ParcelPaymentReconciliation, self::PaymentNeedsSettlement, self::OnboardRemittanceDeclared, self::OnboardRemittanceConductorConfirmed, self::OnboardRemittanceRejected, self::OnboardMomoPending, self::OnboardMomoRejected => OpsNotificationAction::None,
        };
    }

    /**
     * Alerte : en plus de la notification, un e-mail est envoyé (directeurs
     * des opérations de l'agence du convoyeur en destinataires,
     * super-administrateurs en copie) et les super-administrateurs sont
     * notifiés.
     */
    public function sendsMail(): bool
    {
        return match ($this) {
            self::TerminalRevoked, self::ScanConflict, self::OperationRejected, self::SyncFailed, self::PrintError, self::IncidentReported, self::IncidentCritical, self::FiscalizationFailed, self::PaymentNeedsSettlement, self::CashVarianceSubmitted, self::CashSessionLeftOpen, self::CashSessionForceClosed, self::AssistedBookingRequested, self::AssistedBookingReassigned, self::DepartureDelayed, self::OnboardRemittanceDeclared, self::OnboardRemittanceConductorConfirmed, self::OnboardRemittanceRejected, self::OnboardMomoPending, self::OnboardMomoRejected => true,
            default => false,
        };
    }

    public function notifiesSystemAdministrators(): bool
    {
        return match ($this) {
            self::TerminalRevoked, self::ScanConflict, self::OperationRejected, self::SyncFailed, self::PrintError, self::IncidentReported, self::IncidentCritical, self::FiscalizationFailed, self::PaymentNeedsSettlement, self::CashVarianceSubmitted, self::AssistedBookingRequested, self::AssistedBookingReassigned, self::DepartureDelayed => true,
            default => false,
        };
    }

    /** Une alerte critique ne peut pas être désactivée par l'utilisateur. */
    public function isDisableable(): bool
    {
        return $this->severity() !== OpsNotificationSeverity::Critical;
    }

    /** Les directeurs des opérations de l'agence du convoyeur suivent cet événement. */
    public function notifiesOperationsDirectors(): bool
    {
        return match ($this) {
            self::ManifestStale, self::SyncCompleted, self::TicketSaleCompleted, self::OnboardRemittanceDeclared, self::OnboardRemittanceConductorConfirmed, self::OnboardRemittanceRejected, self::OnboardMomoPending, self::OnboardMomoRejected => false,
            default => true,
        };
    }

    /** L'e-mail est envoyé aux seuls destinataires primaires (sans directeurs ni super-admins en To/Cc). */
    public function mailsPrimaryRecipients(): bool
    {
        return match ($this) {
            self::OnboardRemittanceDeclared, self::OnboardRemittanceConductorConfirmed, self::OnboardRemittanceRejected, self::OnboardMomoPending, self::OnboardMomoRejected => true,
            default => false,
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $type): string => $type->value, self::cases());
    }
}
