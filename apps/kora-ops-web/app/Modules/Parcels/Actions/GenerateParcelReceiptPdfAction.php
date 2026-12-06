<?php

namespace App\Modules\Parcels\Actions;

use App\Modules\Settings\Settings\GeneralSettings;
use App\Modules\Ticketing\Actions\GenerateTicketQrCodeAction;

/**
 * Rend le reçu Colis en PDF A4 portrait, pour le téléchargement côté application
 * passager.
 *
 * Le contenu est le même que celui du reçu ESC/POS du guichet : un reçu certifié
 * porte le code MECeF et son QR, un reçu provisoire l’annonce explicitement.
 * La configuration Chromium est celle du bordereau Colis, pour éviter deux
 * moteurs de rendu divergents.
 */
class GenerateParcelReceiptPdfAction
{
    public function __construct(
        private readonly GenerateParcelLabelPdfAction $renderer,
        private readonly GenerateTicketQrCodeAction $qrCode,
    ) {}

    /**
     * @param  array<string, mixed>  $payload  Payload de ParcelReceipts::build()
     * @return array{content: string, filename: string}
     */
    public function render(array $payload, string $reference): array
    {
        $fiscal = is_array($payload['fiscal'] ?? null) ? $payload['fiscal'] : [];
        $qrPayload = $fiscal['certified'] ?? false ? ($fiscal['qr_payload'] ?? null) : null;
        $html = view('parcels.receipt', [
            'brand' => trim((string) app(GeneralSettings::class)->displayName),
            'receipt' => $payload,
            'qrSvg' => is_string($qrPayload) && $qrPayload !== '' ? $this->qrCode->execute($qrPayload, 220) : null,
            'generatedAt' => now()->timezone(config('app.timezone'))->format('d/m/Y H:i'),
        ])->render();

        return [
            'content' => $this->renderer->renderHtml($html, 'parcel_receipt_a4'),
            'filename' => 'recu-'.preg_replace('/[^A-Za-z0-9_-]+/', '-', $reference).'.pdf',
        ];
    }
}
