<?php

namespace App\Modules\Ticketing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Ticketing\Actions\RefundTicketAction;
use App\Modules\Ticketing\Http\Requests\RefundTicketRequest;
use App\Modules\Ticketing\Models\Ticket;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TicketRefundController extends Controller
{
    public function preview(Ticket $ticket, Request $request, RefundTicketAction $action): JsonResponse
    {
        return response()->json($action->execute($ticket, $request->user()) + [
            'reasons' => RefundTicketRequest::REASONS,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function store(Ticket $ticket, RefundTicketRequest $request, RefundTicketAction $action): JsonResponse
    {
        return response()->json($action->execute($ticket, $request->user(), $request->validated()));
    }
}
