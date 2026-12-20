<?php

namespace App\Modules\Ticketing\Actions;

use App\Models\User;
use App\Modules\Fiscalization\Actions\InitiateCreditNoteAction;
use App\Modules\Fiscalization\Data\FiscalInvoiceStatus;
use App\Modules\Payments\Models\PaymentRefund;
use Codianselme\LaraSygmef\Models\EmecfInvoiceItem;
use Illuminate\Support\Facades\Log;

class TicketRefundFiscalAction
{
    public function __construct(private readonly InitiateCreditNoteAction $creditNote) {}

    public function execute(PaymentRefund $refund, User $actor): void
    {
        $refund->loadMissing([
            'reservation.fiscalInvoice.emecfInvoice.items',
            'reservationPassenger',
        ]);
        $original = $refund->reservation?->fiscalInvoice;
        if ($original === null || $original->status !== FiscalInvoiceStatus::Certified || $original->emecfInvoice === null) {
            $this->mark($refund, 'not_applicable');

            return;
        }

        $items = $original->emecfInvoice->items->values();
        $index = $items->search(
            fn (EmecfInvoiceItem $item): bool => $item->code === $refund->reservationPassenger?->uuid,
        );
        $item = $index === false ? null : $items->get($index);
        if ($item === null
            || $items->where('code', $item->code)->count() !== 1
            || abs((float) $item->quantity) !== 1.0
            || (int) $item->price !== $refund->amount) {
            $this->mark($refund, 'credit_note_required');

            return;
        }

        try {
            $creditNote = $this->creditNote->execute($original, [
                'mode' => 'lines',
                'reason' => 'Remboursement du billet '.$refund->reference,
                'idempotency_key' => $refund->uuid,
                'lines' => [['key' => 'line-'.$index, 'quantity' => 1]],
            ], $actor);
            $this->mark($refund, 'requested', $creditNote->uuid);
        } catch (\Throwable $exception) {
            Log::warning('Automatic ticket refund credit note skipped.', [
                'payment_refund_id' => $refund->getKey(),
                'error' => $exception->getMessage(),
            ]);
            $this->mark($refund, 'credit_note_required');
        }
    }

    private function mark(PaymentRefund $refund, string $fiscalStatus, ?string $creditNoteUuid = null): void
    {
        $refund->updateQuietly([
            'metadata' => array_merge($refund->metadata ?? [], array_filter([
                'fiscal_status' => $fiscalStatus,
                'fiscal_credit_note_uuid' => $creditNoteUuid,
            ])),
        ]);
    }
}
