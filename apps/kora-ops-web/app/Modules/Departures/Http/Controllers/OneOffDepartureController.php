<?php

namespace App\Modules\Departures\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Departures\Http\Requests\OneOffDepartureRequest;
use App\Modules\Departures\Services\OneOffDepartureService;
use Illuminate\Http\JsonResponse;

class OneOffDepartureController extends Controller
{
    public function preview(OneOffDepartureRequest $request, OneOffDepartureService $service): JsonResponse
    {
        return response()->json($service->preview($request->validated()));
    }

    public function save(OneOffDepartureRequest $request, OneOffDepartureService $service): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        $entry = $service->save($request->validated(), $actor);

        return response()->json($service->serialize($entry));
    }
}
