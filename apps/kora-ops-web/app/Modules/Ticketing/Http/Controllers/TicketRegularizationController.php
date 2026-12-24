<?php

namespace App\Modules\Ticketing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Ticketing\Actions\RegularizeTicketAction;
use App\Modules\Ticketing\Http\Requests\RegularizeTicketRequest;
use App\Modules\Ticketing\Http\Requests\RegularizeTicketsRequest;
use App\Modules\Ticketing\Models\Ticket;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class TicketRegularizationController extends Controller
{
    public function preview(Ticket $ticket, Request $request, RegularizeTicketAction $action): JsonResponse
    {
        return response()->json($action->preview($ticket, $request->user()))
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(Ticket $ticket, RegularizeTicketRequest $request, RegularizeTicketAction $action): JsonResponse
    {
        return response()->json($action->execute($ticket, $request->user(), $request->validated()));
    }

    public function storeBatch(RegularizeTicketsRequest $request, RegularizeTicketAction $action): JsonResponse
    {
        $results = [];
        $ok = 0;
        $failed = 0;

        foreach ($request->validated('tickets') as $uuid) {
            $ticket = Ticket::query()->where('uuid', $uuid)->first();
            if ($ticket === null) {
                $results[] = ['uuid' => $uuid, 'shortCode' => null, 'ok' => false, 'message' => 'Billet introuvable.'];
                $failed++;

                continue;
            }

            try {
                $result = $action->execute($ticket, $request->user(), $request->validated(), false);
                $results[] = ['uuid' => $uuid, 'shortCode' => $ticket->short_code, 'ok' => true, 'reference' => $result['reference']];
                $ok++;
            } catch (AuthorizationException) {
                $results[] = ['uuid' => $uuid, 'shortCode' => $ticket->short_code, 'ok' => false, 'message' => 'Action non autorisée.'];
                $failed++;
            } catch (HttpExceptionInterface $exception) {
                $results[] = ['uuid' => $uuid, 'shortCode' => $ticket->short_code, 'ok' => false, 'message' => $exception->getMessage() ?: 'Régularisation refusée.'];
                $failed++;
            } catch (ModelNotFoundException) {
                $results[] = ['uuid' => $uuid, 'shortCode' => $ticket->short_code, 'ok' => false, 'message' => 'Billet introuvable.'];
                $failed++;
            }
        }

        return response()->json([
            'results' => $results,
            'summary' => ['ok' => $ok, 'failed' => $failed],
        ]);
    }
}
