<?php

namespace App\Modules\Ticketing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Booking\Data\ReservationChannel;
use App\Modules\Booking\Models\ReservationPassenger;
use App\Modules\Booking\Models\ReservationSegment;
use App\Modules\Booking\Services\CancellationWindow;
use App\Modules\Departures\Data\DepartureStatus;
use App\Modules\Departures\Models\Departure;
use App\Modules\IdentityAccess\Models\Agency;
use App\Modules\Payments\Data\MobileMoneyNetwork;
use App\Modules\Payments\Data\PaymentRefundDestination;
use App\Modules\Payments\Models\Payment;
use App\Modules\Ticketing\Actions\ResolveTicketAmountAction;
use App\Modules\Ticketing\Data\TicketStatus;
use App\Modules\Ticketing\Http\Requests\RefundTicketRequest;
use App\Modules\Ticketing\Models\Ticket;
use App\Modules\Ticketing\Services\TicketVisibility;
use App\Notifications\TicketDeliveryNotification;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TicketIndexController extends Controller
{
    public function __construct(
        private readonly TicketVisibility $visibility,
        private readonly ResolveTicketAmountAction $resolveAmount,
        private readonly CancellationWindow $window,
    ) {}

    public function index(Request $request): Response|StreamedResponse
    {
        Gate::authorize('viewAny', Ticket::class);
        $baseQuery = $this->visibility->query($request->user());
        $query = (clone $baseQuery)
            ->with([
                'reservationPassenger.segments.departure.line',
                'reservationPassenger.segments.departure.bus',
                'reservationPassenger.segments.seat',
                'reservationPassenger.segments.originStop',
                'reservationPassenger.segments.destinationStop',
                'reservation.creator',
                'reservation.sellingAgency',
                'reservation.payments' => fn ($q) => $q->where('status', 'confirmed')->latest('id'),
                'reservation.payments.refunds',
                'reservation.payments.cashSession',
                'reservation.payments.onboardReceivable.allocations.remittance',
                'reservation.tickets',
                'reservation.segments.originStop',
                'reservation.segments.destinationStop',
                'reservation.fiscalInvoice.emecfInvoice',
            ])
            ->orderByDesc('issued_at');

        $search = $request->string('q')->trim()->value();
        if ($search !== '') {
            $term = '%'.mb_strtolower($search).'%';
            $query->where(function ($q) use ($term): void {
                $q->whereRaw('LOWER(short_code) LIKE ?', [$term])
                    ->orWhereHas('reservationPassenger', function ($rp) use ($term): void {
                        $rp->whereRaw('LOWER(first_name) LIKE ?', [$term])
                            ->orWhereRaw('LOWER(last_name) LIKE ?', [$term]);
                    });
            });
        }

        $status = $request->string('status')->trim()->value();
        if ($status !== '' && in_array($status, array_column(TicketStatus::cases(), 'value'), true)) {
            $query->where('status', $status);
        }

        $channel = $request->string('channel')->trim()->value();
        if ($channel !== '' && in_array($channel, array_column(ReservationChannel::cases(), 'value'), true)) {
            $query->whereHas('reservation', function ($r) use ($channel): void {
                $r->where('channel', $channel);
            });
        }

        $route = $request->string('route')->trim()->value();
        if ($route !== '' && str_contains($route, '→')) {
            [$originCity, $destinationCity] = explode('→', $route, 2);
            $originCity = trim($originCity);
            $destinationCity = trim($destinationCity);
            $query->whereHas('reservation.segments', function ($s) use ($originCity, $destinationCity): void {
                $s->whereHas('originStop', fn ($stop) => $stop->where('city', $originCity))
                    ->whereHas('destinationStop', fn ($stop) => $stop->where('city', $destinationCity));
            });
        }

        $fiscal = $request->string('fiscal')->trim()->value();
        if ($fiscal === 'certified') {
            $query->whereHas('reservation.fiscalInvoice', fn ($fi) => $fi->where('status', 'certified'));
        } elseif ($fiscal === 'unfiscalized') {
            $query->where(function ($q): void {
                $q->whereDoesntHave('reservation.fiscalInvoice')
                    ->orWhereHas('reservation.fiscalInvoice', fn ($fi) => $fi->where('status', '!=', 'certified')->orWhereNull('status'));
            });
        }

        if ($request->boolean('past')) {
            $query->where('status', TicketStatus::Issued)
                ->whereHas('reservationPassenger.segments.departure', fn (Builder $departure) => $this->scopePastDeparture($departure));
        }

        $filters = $request->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d', 'seller' => 'nullable|string|max:100', 'agency' => 'nullable|string|max:100', 'support' => 'nullable|string|max:30', 'method' => 'nullable|string|max:50']);
        foreach (['from' => '>=', 'to' => '<='] as $field => $operator) {
            if ($request->filled($field)) {
                $query->whereDate('issued_at', $operator, $filters[$field]);
            }
        }
        foreach (['seller' => 'seller_snapshot->name', 'agency' => 'seller_snapshot->agency_name', 'support' => 'sale_support', 'method' => 'method'] as $field => $column) {
            if ($request->filled($field)) {
                $query->whereHas('reservation.payments', fn ($p) => $p->where('status', 'confirmed')->where($column, in_array($field, ['seller', 'agency'], true) ? 'like' : '=', in_array($field, ['seller', 'agency'], true) ? '%'.$filters[$field].'%' : $filters[$field]));
            }
        }
        if ($request->boolean('export')) {
            abort_unless($request->user()->canAny(['cash.view-agency', 'cash.view-network']), 403);

            return response()->streamDownload(function () use ($query): void {
                $out = fopen('php://output', 'w');
                if (! $out) {
                    throw new \RuntimeException('Export impossible.');
                }
                fputcsv($out, ['Billet', 'Canal', 'Support', 'Vendeur', 'Agence', 'Montant', 'Devise', 'Statut', 'Émis le'], ';', escape: '');
                foreach ($query->reorder()->lazyById(300) as $ticket) {
                    $row = $this->serializeTicket($ticket);
                    fputcsv($out, array_map(fn ($key) => preg_replace('/^[=+@-]/u', "'$0", (string) $row[$key]), ['shortCode', 'channelLabel', 'support', 'seller', 'agency', 'amount', 'currency', 'statusLabel', 'issuedAtLabel']), ';', escape: '');
                }
            }, 'billets.csv');
        }
        $kpis = $this->buildKpis((clone $query)->reorder());
        $regularizableCount = $request->user()->can('tickets.regularize')
            ? (clone $baseQuery)
                ->where('status', TicketStatus::Issued)
                ->whereHas('reservationPassenger.segments.departure', fn (Builder $departure) => $this->scopePastDeparture($departure))
                ->count()
            : 0;
        $paginated = $query->paginate(15)->withQueryString();

        $routes = $this->buildRoutes(clone $baseQuery);
        $agencies = Agency::query()->orderBy('name')->pluck('name')->unique()->values()->all();

        return inertia('tickets', [
            'tickets' => $paginated->through(fn (Ticket $ticket): array => $this->serializeTicket($ticket)),
            'statuses' => TicketStatus::options(),
            'canExport' => $request->user()->canAny(['cash.view-agency', 'cash.view-network']),
            'channels' => ReservationChannel::options(),
            'routes' => $routes,
            'agencies' => $agencies,
            'kpis' => $kpis,
            'canRegularizeAny' => $request->user()->can('tickets.regularize'),
            'regularizableCount' => $regularizableCount,
            'regularizationReasons' => RefundTicketRequest::REASONS,
        ]);
    }

    /** @param Builder<Departure> $query */
    private function scopePastDeparture(Builder $query): void
    {
        $query->where(function (Builder $departure): void {
            $departure->whereIn('status', [DepartureStatus::Departed->value, DepartureStatus::Arrived->value])
                ->orWhereNotNull('boarding_started_at')
                ->orWhereNotNull('departed_at')
                ->orWhereNotNull('arrived_at')
                ->orWhere('scheduled_at', '<=', now())
                ->orWhere('departure_date', '<', now()->toDateString());
        });
    }

    /**
     * @param  Builder<Ticket>  $visibleTickets
     * @return array<int, string>
     */
    private function buildRoutes(Builder $visibleTickets): array
    {
        $segments = ReservationSegment::query()
            ->whereIn('reservation_id', $visibleTickets->select('reservation_id'))
            ->with(['originStop', 'destinationStop'])
            ->get();

        $routes = collect();
        foreach ($segments as $segment) {
            $origin = $segment->originStop?->city;
            $destination = $segment->destinationStop?->city;
            if ($origin !== null && $destination !== null) {
                $route = $origin.' → '.$destination;
                if (! $routes->contains($route)) {
                    $routes->push($route);
                }
            }
        }

        return $routes->sort()->values()->all();
    }

    /**
     * @param  Builder<Ticket>  $baseQuery
     * @return array<string, mixed>
     */
    private function buildKpis(Builder $baseQuery): array
    {

        $total = (clone $baseQuery)->count();
        $issued = (clone $baseQuery)->where('status', TicketStatus::Issued)->count();
        $used = (clone $baseQuery)->where('status', TicketStatus::Used)->count();
        $cancelled = (clone $baseQuery)->where('status', TicketStatus::Cancelled)->count();
        $refunded = (clone $baseQuery)->where('status', TicketStatus::Refunded)->count();
        $unfiscalized = (clone $baseQuery)->where(function ($q): void {
            $q->whereDoesntHave('reservation.fiscalInvoice')
                ->orWhereHas('reservation.fiscalInvoice', fn ($fi) => $fi->where('status', '!=', 'certified')->orWhereNull('status'));
        })->count();
        $boardingRate = $total > 0 ? (int) round(($used / $total) * 100) : 0;

        $totalRevenue = 0;
        foreach ((clone $baseQuery)->whereIn('status', [TicketStatus::Issued, TicketStatus::Used])
            ->with(['reservation', 'reservationPassenger'])->lazyById(500) as $ticket) {
            $totalRevenue += $this->resolveAmount->execute($ticket);
        }

        return [
            'total' => $total,
            'issued' => $issued,
            'used' => $used,
            'cancelled' => $cancelled,
            'refunded' => $refunded,
            'unfiscalized' => $unfiscalized,
            'boardingRate' => $boardingRate,
            'totalRevenue' => (int) $totalRevenue,
            'totalRevenueLabel' => $this->formatMoney((int) $totalRevenue, 'XOF'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeTicket(Ticket $ticket): array
    {
        $reservation = $ticket->reservation;
        $passenger = $ticket->reservationPassenger;
        $segments = $reservation?->segments?->sortBy('leg_order') ?? collect();
        $firstSegment = $segments->first();
        $lastSegment = $segments->last();

        $passengerName = $passenger !== null
            ? trim($passenger->first_name.' '.$passenger->last_name)
            : 'Non renseigné';

        $payment = $reservation?->payments->first();
        $snapshot = $payment?->seller_snapshot;
        $financial = request()->user()?->canAny(['cash.view-agency', 'cash.view-network']) || ($payment?->verified_by !== null && $payment->verified_by === request()->user()?->id);
        $debt = $payment?->onboardReceivable;
        $channel = $reservation?->getRawOriginal('channel');
        $amount = $this->resolveAmount->execute($ticket);
        $currency = $reservation->currency ?? 'XOF';
        $fiscalInvoice = $reservation?->fiscalInvoice;
        $soldAt = $ticket->issued_at
            ?? ($payment !== null ? ($payment->confirmed_at ?? $payment->verified_at) : null)
            ?? $reservation?->created_at;

        $originCity = $firstSegment?->originStop->city ?? 'Non renseigné';
        $destinationCity = $lastSegment?->destinationStop->city ?? 'Non renseigné';

        $passengerSegments = $passenger?->segments?->sortBy('leg_order') ?? collect();
        $passengerTickets = ($reservation !== null && $passenger !== null)
            ? $reservation->tickets->where('reservation_passenger_id', $passenger->getKey())->values()
            : collect();
        $windowOpen = $reservation !== null && $passenger !== null
            && $this->window->isOpen($reservation, $passengerTickets, $passengerSegments);
        $lastDeparture = $passengerSegments->last()?->departure;
        $daysSinceDeparture = $lastDeparture === null ? 0 : max(0, (int) $lastDeparture->scheduledDepartureAt()->diffInDays(now()));
        $regularization = $this->regularizationFor($payment, $passenger);
        $legs = $passengerSegments->map(function (ReservationSegment $segment): array {
            $departure = $segment->departure;
            $line = $departure?->line;
            $bus = $departure?->bus;
            $seat = $segment->seat;
            $origin = $segment->originStop->city ?? $segment->originStop->name ?? 'Non renseigné';
            $destination = $segment->destinationStop->city ?? $segment->destinationStop->name ?? 'Non renseigné';

            return [
                'direction' => $segment->direction,
                'directionLabel' => $segment->direction === 'inbound' ? 'Retour' : 'Aller',
                'originCity' => $origin,
                'destinationCity' => $destination,
                'lineCode' => $line->code ?? 'Non renseigné',
                'lineName' => $line->name ?? 'Non renseigné',
                'busRegistration' => $bus->registration_number ?? 'Non renseigné',
                'busModel' => $bus ? trim($bus->brand.' '.$bus->model) : 'Non renseigné',
                'seatCode' => $seat->code ?? 'Non renseigné',
                'departureDate' => $departure?->departure_date ? Carbon::parse($departure->departure_date)->format('d/m/Y') : 'Non renseigné',
                'departureTime' => $departure?->departure_time ? substr((string) $departure->departure_time, 0, 5) : 'Non renseigné',
                'status' => $segment->status,
            ];
        })->values()->all();

        $paymentMethod = $payment?->method->value ?? null;
        $paymentMethodLabel = match ($paymentMethod) {
            'cash' => 'Espèces',
            'mobile_money' => 'Mobile Money',
            'card' => 'Carte bancaire',
            'wallet' => 'Wallet',
            'company_credit' => 'Crédit entreprise',
            default => 'Non renseigné',
        };

        return [
            'uuid' => $ticket->uuid,
            'shortCode' => $ticket->short_code,
            'passengerName' => $passengerName,
            'passengerPhone' => $passenger?->phone,
            'passengerEmail' => $passenger?->email,
            'passengerDocumentType' => $passenger?->document_type?->value,
            'passengerDocumentTypeLabel' => $passenger?->document_type?->label(),
            'passengerDocumentNumber' => $passenger?->document_number,
            'reservationUuid' => $reservation?->uuid,
            'channel' => $channel,
            'channelLabel' => $reservation?->channel?->label() ?? 'Non renseigné',
            'support' => $payment->sale_support ?? $reservation->sale_support ?? 'unknown',
            'seller' => $snapshot['name'] ?? (in_array($channel, ['online', 'mobile'], true) ? 'Achat autonome' : 'Non renseigné'),
            'agency' => $snapshot['agency_name'] ?? $reservation->sellingAgency->name ?? 'Non renseigné',
            'origin' => ['Créateur' => $reservation?->creator?->name, 'Rôle' => $snapshot['role'] ?? null, 'Terminal' => $snapshot['terminal'] ?? null, 'Encaissement' => $payment?->verified_at?->format('d/m/Y H:i'), 'Paiement' => $payment?->method?->value] + ($financial ? ['Référence' => $payment->provider_reference ?? $payment?->uuid, 'Session' => $payment?->cashSession?->uuid, 'Créance' => $debt?->uuid, 'État' => $debt->verification_status->value ?? $debt?->status->value, 'Reversements convoyeurs' => $debt?->allocations->pluck('remittance.uuid')->implode(', ')] : []),
            'originCity' => $originCity,
            'destinationCity' => $destinationCity,
            'route' => $originCity.' → '.$destinationCity,
            'amount' => $amount,
            'currency' => $currency,
            'amountLabel' => $this->formatMoney($amount, $currency),
            'status' => $ticket->status->value,
            'statusLabel' => $this->statusLabel($ticket->status),
            'issuedAt' => $ticket->issued_at?->toIso8601String(),
            'issuedAtLabel' => $ticket->issued_at?->format('d/m/Y H:i') ?? 'Non renseigné',
            'soldAt' => $soldAt?->toIso8601String(),
            'soldAtLabel' => $soldAt?->format('d/m/Y H:i') ?? 'Non renseigné',
            'mecefUid' => $fiscalInvoice?->mecef_uid,
            'mecefCode' => $fiscalInvoice?->emecfInvoice?->code_mec_ef_dgi,
            'mecefNim' => $fiscalInvoice?->emecfInvoice?->nim,
            'fiscalStatus' => $fiscalInvoice?->getRawOriginal('status'),
            'canSendInvoice' => $fiscalInvoice !== null && Gate::allows('view', $fiscalInvoice),
            'canRefund' => $ticket->status === TicketStatus::Issued && $windowOpen && Gate::allows('refund', $ticket),
            'canRegularize' => $ticket->status === TicketStatus::Issued && ! $windowOpen && Gate::allows('regularize', $ticket),
            'daysSinceDeparture' => $daysSinceDeparture,
            'commentRequired' => $daysSinceDeparture > 30,
            'regularization' => $regularization,
            'deliveryMessage' => (new TicketDeliveryNotification($ticket))->message(),
            'paymentMethod' => $paymentMethod,
            'paymentMethodLabel' => $paymentMethodLabel,
            'paymentNetworkLabel' => $payment && $paymentMethod === 'mobile_money' ? $this->networkLabel($payment) : null,
            'paymentProviderLabel' => match ($payment?->provider) {
                'kkiapay' => 'KKiaPay',
                'fedapay' => 'FedaPay',
                'stripe' => 'Stripe',
                'mtn_momo' => ($payment->provider_payload['manualVerification'] ?? false) ? null : 'MTN MoMo Direct',
                default => null,
            },
            'paymentConfirmedAt' => $this->confirmedAtLabel($payment),
            'paymentReference' => $payment->provider_reference ?? $payment?->provider_transaction_id,
            'qrCode' => $ticket->qr_code ?? $ticket->uuid,
            'legs' => $legs,
        ];
    }

    /** @return array<string, mixed>|null */
    private function regularizationFor(?Payment $payment, ?ReservationPassenger $passenger): ?array
    {
        if ($payment === null || $passenger === null) {
            return null;
        }

        $refund = $payment->refunds
            ->where('reservation_passenger_id', $passenger->getKey())
            ->where('destination', PaymentRefundDestination::OutOfBand)
            ->sortByDesc('id')
            ->first();

        if ($refund === null) {
            return null;
        }

        $reason = $refund->metadata['reason'] ?? null;
        $realCancelledAt = $refund->metadata['real_cancelled_at'] ?? null;

        return [
            'reference' => $refund->reference,
            'amountLabel' => $this->formatMoney((int) $refund->amount, $refund->currency),
            'realCancelledAt' => is_string($realCancelledAt) ? Carbon::parse($realCancelledAt)->format('d/m/Y') : null,
            'recordedAt' => $refund->created_at?->format('d/m/Y H:i'),
            'actor' => $refund->metadata['actor_name'] ?? 'Non renseigné',
            'reasonLabel' => $reason !== null ? (RefundTicketRequest::REASONS[$reason] ?? 'Non renseigné') : 'Non renseigné',
        ];
    }

    private function confirmedAtLabel(?Payment $payment): ?string
    {
        return ($payment->confirmed_at ?? $payment?->verified_at)?->format('d/m/Y H:i');
    }

    private function networkLabel(Payment $payment): ?string
    {
        $payload = $payment->provider_payload ?? [];
        if ($payment->provider === 'kkiapay' && ($payload['source'] ?? null) === 'MOBILE_MONEY') {
            $source = $payload['source_common_name'] ?? null;
            if (is_string($source) && preg_match('/^[a-zA-Z][a-zA-Z0-9_-]{1,47}$/D', $source)) {
                return match (strtolower($source)) {
                    'mtn-benin' => 'MTN MoMo Bénin',
                    'moov-benin' => 'Moov Money Bénin',
                    'celtiis-benin' => 'Celtiis Cash Bénin',
                    default => ucwords(str_replace(['-', '_'], ' ', $source)),
                };
            }
        }

        return ($payment->mobile_money_network ?? MobileMoneyNetwork::tryFrom((string) $payment->provider))?->label();
    }

    private function statusLabel(TicketStatus $status): string
    {
        return match ($status) {
            TicketStatus::Issued => 'Émis',
            TicketStatus::Used => 'Utilisé',
            TicketStatus::Cancelled => 'Annulé',
            TicketStatus::Refunded => 'Remboursé',
        };
    }

    private function formatMoney(int $amount, string $currency): string
    {
        $formatted = number_format($amount, 0, ',', ' ');

        return $formatted.' '.$currency;
    }
}
