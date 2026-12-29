<?php

namespace App\Modules\Parcels\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Refus d'un scan de soute.
 *
 * Se rend en JSON `{ message, error: { code, message } }` : le convoyeur lit
 * le message, l'app décide avec le code. Reste une HttpException pour que le
 * lot de synchronisation continue de classer le refus d'après son statut.
 */
class ParcelScanException extends HttpException
{
    public const string PARCEL_UNKNOWN = 'parcel_unknown';

    public const string DEPARTURE_NOT_ASSIGNED = 'departure_not_assigned';

    public const string OPERATION_UUID_REUSED = 'operation_uuid_reused';

    public const string PARCEL_NOT_ASSIGNED = 'parcel_not_assigned';

    public const string WRONG_STOP = 'wrong_stop';

    public const string PARCEL_BLOCKED = 'parcel_blocked';

    public const string SCAN_OUTSIDE_WINDOW = 'scan_outside_window';

    public const string PREVIOUS_LEG_NOT_UNLOADED = 'previous_leg_not_unloaded';

    public const string PARCEL_ALREADY_LOADED = 'parcel_already_loaded';

    public const string PARCEL_NOT_LOADABLE = 'parcel_not_loadable';

    public const string DEPARTURE_ALREADY_DEPARTED = 'departure_already_departed';

    public const string HOLD_CAPACITY_INSUFFICIENT = 'hold_capacity_insufficient';

    public const string PARCEL_NOT_LOADED = 'parcel_not_loaded';

    public const string PARCEL_ALREADY_UNLOADED = 'parcel_already_unloaded';

    public const string DEPARTURE_NOT_DEPARTED = 'departure_not_departed';

    public const string UNLOAD_BEFORE_DEPARTURE = 'unload_before_departure';

    private const array MESSAGE_KEYS = [
        self::PARCEL_UNKNOWN => 'parcels.scan_parcel_unknown',
        self::DEPARTURE_NOT_ASSIGNED => 'parcels.scan_departure_not_assigned',
        self::OPERATION_UUID_REUSED => 'parcels.scan_operation_uuid_reused',
        self::PARCEL_NOT_ASSIGNED => 'parcels.scan_parcel_not_assigned',
        self::WRONG_STOP => 'parcels.scan_stop_incorrect',
        self::PARCEL_BLOCKED => 'parcels.parcel_blocked_by_incident',
        self::SCAN_OUTSIDE_WINDOW => 'parcels.scan_outside_window',
        self::PREVIOUS_LEG_NOT_UNLOADED => 'parcels.scan_previous_leg_not_unloaded',
        self::PARCEL_ALREADY_LOADED => 'parcels.scan_parcel_already_loaded',
        self::PARCEL_NOT_LOADABLE => 'parcels.scan_parcel_not_loadable',
        self::DEPARTURE_ALREADY_DEPARTED => 'parcels.scan_departure_already_departed',
        self::HOLD_CAPACITY_INSUFFICIENT => 'parcels.hold_capacity_insufficient',
        self::PARCEL_NOT_LOADED => 'parcels.scan_parcel_not_loaded',
        self::PARCEL_ALREADY_UNLOADED => 'parcels.scan_parcel_already_unloaded',
        self::DEPARTURE_NOT_DEPARTED => 'parcels.scan_departure_not_departed',
        self::UNLOAD_BEFORE_DEPARTURE => 'parcels.scan_unload_before_departure',
    ];

    public function __construct(private readonly string $errorCode)
    {
        parent::__construct(match ($errorCode) {
            self::PARCEL_UNKNOWN => 404,
            self::DEPARTURE_NOT_ASSIGNED => 403,
            default => 409,
        }, __(self::MESSAGE_KEYS[$errorCode]));
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'error' => ['code' => $this->errorCode, 'message' => $this->getMessage()],
        ], $this->getStatusCode());
    }
}
