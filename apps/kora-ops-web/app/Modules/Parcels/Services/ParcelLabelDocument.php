<?php

namespace App\Modules\Parcels\Services;

use App\Modules\Parcels\Data\ParcelStatus;
use App\Modules\Parcels\Models\Parcel;
use App\Modules\Settings\Settings\GeneralSettings;
use App\Modules\Support\Services\DocumentBrandingService;
use App\Modules\Ticketing\Actions\GenerateTicketQrCodeAction;

/**
 * Payload du bordereau d’envoi A4 paysage.
 *
 * Le volet collé reste volontairement pauvre : référence, QR, trajet, hub de
 * destination, destinataire et poids. Les données commerciales et le contenu
 * déclaré restent sur la souche agence.
 */
class ParcelLabelDocument
{
    /**
     * Statuts Phase 1 autorisant le bordereau d’envoi.
     *
     * `preregistered` est exclu : le colis n’est pas encore accepté. Les statuts
     * de sortie du flux aller (`withdrawn`, `return_*`, `returned`), les refus,
     * annulations, expirations et annulations en attente sont aussi exclus.
     *
     * @var list<ParcelStatus>
     */
    public const PRINTABLE_STATUSES = [
        ParcelStatus::Weighed,
        ParcelStatus::Registered,
        ParcelStatus::Ready,
        ParcelStatus::Assigned,
        ParcelStatus::Loaded,
        ParcelStatus::InTransit,
        ParcelStatus::Arrived,
        ParcelStatus::Available,
    ];

    public function __construct(
        private readonly GenerateTicketQrCodeAction $qrCode,
        private readonly DocumentBrandingService $branding,
    ) {}

    public static function statusAllowsPrinting(?ParcelStatus $status): bool
    {
        return $status !== null && in_array($status, self::PRINTABLE_STATUSES, true);
    }

    /** @return array<string, mixed> */
    public function build(Parcel $parcel): array
    {
        abort_if($parcel->reference === null || $parcel->reference === '', 409, __('parcels.parcel_no_reference'));
        abort_unless(self::statusAllowsPrinting($parcel->status), 409, __('parcels.label_status_forbidden'));
        $parcel->loadMissing([
            'depositHub.stop',
            'depositHub.agency',
            'destinationHub.stop',
            'registrationEvent.actor',
            'custodyHub.stop',
        ]);

        $originHub = $parcel->depositHub;
        $destinationHub = $parcel->destinationHub;
        $trackingUrl = route('api.v1.parcels.tracking', ['reference' => $parcel->reference]);
        $brand = trim((string) app(GeneralSettings::class)->displayName);
        if ($brand === '') {
            $brand = (string) config('app.name', 'KORA');
        }

        return [
            'brand' => $brand,
            'company' => $this->branding->company(),
            'logoDataUri' => $this->branding->logoDataUri('kora-logo-invoice.png'),
            'document_title' => 'Bordereau d’envoi',
            'reference' => $parcel->reference,
            'tracking_url' => $trackingUrl,
            'qr_svg' => $this->qrCode->execute($trackingUrl, 360),
            'route' => [
                'origin' => $originHub?->stop?->city,
                'destination' => $destinationHub?->stop?->city,
            ],
            'origin_hub' => [
                'name' => $originHub?->displayName(),
                'agency' => $originHub?->agency?->name,
                'city' => $originHub?->stop?->city,
            ],
            'destination_hub' => [
                'name' => $destinationHub?->stop?->name,
                'city' => $destinationHub?->stop?->city,
            ],
            'registered_by' => $parcel->registrationEvent?->details['registered_by_name'] ?? $parcel->registrationEvent?->actor?->name,
            'sender_name' => $parcel->sender_name,
            'recipient_name' => $parcel->recipient_name,
            'contents' => $parcel->contents,
            'weight_grams' => $parcel->weight_grams ?? $parcel->declared_grams,
            'generated_at' => now()->toIso8601String(),
            'generated_at_label' => now()->timezone(config('app.timezone'))->format('d/m/Y H:i'),
        ];
    }
}
