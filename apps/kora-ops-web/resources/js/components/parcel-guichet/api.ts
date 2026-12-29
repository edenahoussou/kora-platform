import { salesHeaders } from '@/lib/sales-analytics';
import type {
    ApiItinerary,
    DirectSalePayload,
    DirectSaleResponse,
    LiveQuote,
    PreregisteredItem,
} from './types';

export class ApiError extends Error {
    constructor(
        message: string,
        public status: number,
        public errors: Record<string, string[]> = {},
    ) {
        super(message);
    }
}

export function describeApiError(error: unknown): string {
    if (!(error instanceof ApiError)) {
        return error instanceof Error
            ? error.message
            : 'Une erreur inattendue est survenue.';
    }

    const field = Object.keys(error.errors)[0];

    if (field && error.errors[field]?.[0]) {
        return error.errors[field][0];
    }

    if (error.status === 401) {
        return 'Votre session a expiré. Reconnectez-vous.';
    }

    if (error.status === 403) {
        return 'Droits insuffisants pour cette opération guichet.';
    }

    if (error.status === 409) {
        return error.message || 'Opération incompatible avec l’état actuel.';
    }

    if (error.status === 419) {
        return 'Session expirée. Veuillez recharger la page.';
    }

    return error.message || `La requête a échoué (${error.status}).`;
}

async function request<T>(url: string, init: RequestInit = {}): Promise<T> {
    const xsrf = document.cookie
        .split('; ')
        .find((row) => row.startsWith('XSRF-TOKEN='))
        ?.split('=')[1];

    const response = await fetch(url, {
        ...init,
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            ...(xsrf ? { 'X-XSRF-TOKEN': decodeURIComponent(xsrf) } : {}),
            ...init.headers,
        },
    });

    const payload = await response.json().catch(() => ({}));

    if (!response.ok) {
        const errors = (payload.errors ?? {}) as Record<string, string[]>;
        const firstError = Object.values(errors)[0]?.[0];

        throw new ApiError(
            firstError ??
                payload.message ??
                `La requête a échoué (${response.status}).`,
            response.status,
            errors,
        );
    }

    return payload as T;
}

export async function fetchRoutingDepartures(
    originHubUuid: string,
    destinationHubUuid: string,
): Promise<ApiItinerary[]> {
    const query = new URLSearchParams({
        origin_hub_uuid: originHubUuid,
        destination_hub_uuid: destinationHubUuid,
    });
    const payload = await request<{
        data: { itineraries: ApiItinerary[] };
    }>(`/parcels/data/routing/departures?${query.toString()}`);

    return payload.data.itineraries;
}

export async function fetchLiveQuote(
    input: {
        deposit_hub_uuid: string;
        destination_hub_uuid: string;
        weight_grams: number;
        declared_value?: number;
        goods_category?: string | null;
        surcharge_basis_points?: number | null;
        is_out_of_gauge?: boolean;
        out_of_gauge_items?: Array<{
            code: string;
            quantity: number;
            registration_number?: string | null;
            fuel_drained?: boolean | null;
        }> | null;
    },
    signal?: AbortSignal,
): Promise<LiveQuote> {
    const payload = await request<{ data: LiveQuote }>('/parcels/data/quote', {
        method: 'POST',
        body: JSON.stringify(input),
        signal,
    });

    return payload.data;
}

export async function searchPreregistrations(
    hubUuid: string,
    reference?: string,
): Promise<{ data: PreregisteredItem[]; meta: { total: number } }> {
    const query = new URLSearchParams({ counter_hub: hubUuid });

    if (reference && reference.trim() !== '') {
        query.set('reference', reference.trim().toUpperCase());
    }

    return request<{ data: PreregisteredItem[]; meta: { total: number } }>(
        `/parcels/data?${query.toString()}`,
    );
}

export async function executeDirectCounterSale(
    payload: DirectSalePayload,
): Promise<DirectSaleResponse> {
    const res = await request<{ data: DirectSaleResponse }>(
        '/parcels/data/direct-sale',
        {
            headers: salesHeaders(),
            method: 'POST',
            body: JSON.stringify(payload),
        },
    );

    return res.data;
}

export async function notifyParcelRecipient(parcelUuid: string) {
    const payload = await request<{ data: { status: 'queued' | 'sent' } }>(
        `/parcels/data/${encodeURIComponent(parcelUuid)}/notify-recipient`,
        { method: 'POST' },
    );

    return payload.data.status;
}

export function formatFcfa(amount: number): string {
    return `${Math.round(amount)
        .toLocaleString('fr-FR')
        .replace(/[\u00a0\u202f]/g, ' ')} FCFA`;
}

export function formatFcfaShort(amount: number): string {
    return `${Math.round(amount)
        .toLocaleString('fr-FR')
        .replace(/[\u00a0\u202f]/g, ' ')} F`;
}

const BILLS = [10000, 5000, 2000, 1000, 500];
const COINS = [250, 200, 100, 50, 25];

export function computeChangeBreakdown(change: number): string {
    const parts: string[] = [];
    let rest = change;

    for (const bill of BILLS) {
        const count = Math.floor(rest / bill);

        if (count > 0) {
            parts.push(`${count}× Billet ${bill.toLocaleString('fr-FR')} F`);
            rest -= count * bill;
        }
    }

    for (const coin of COINS) {
        const count = Math.floor(rest / coin);

        if (count > 0) {
            parts.push(`${count}× Pièce ${coin.toLocaleString('fr-FR')} F`);
            rest -= count * coin;
        }
    }

    if (rest > 0) {
        parts.push(`${rest.toLocaleString('fr-FR')} F à arrondir`);
    }

    return parts.join(' + ') || 'Aucune monnaie';
}

const COUNTER_TIMEZONE = 'Africa/Porto-Novo';

export function clockLabel(iso: string | null): string {
    if (!iso) {
        return 'À confirmer';
    }

    return new Intl.DateTimeFormat('fr-FR', {
        hour: '2-digit',
        minute: '2-digit',
        hour12: false,
        timeZone: COUNTER_TIMEZONE,
    }).format(new Date(iso));
}

/** Jour civil au Bénin (AAAA-MM-JJ), quel que soit le fuseau du poste. */
export function counterDay(date: Date): string {
    return new Intl.DateTimeFormat('en-CA', {
        timeZone: COUNTER_TIMEZONE,
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
    }).format(date);
}

export function elapsedLabel(start: string, end: string): string {
    const minutes = Math.max(
        0,
        Math.round(
            (new Date(end).getTime() - new Date(start).getTime()) / 60000,
        ),
    );

    return minutes < 60
        ? `${minutes} min`
        : `${Math.floor(minutes / 60)} h ${minutes % 60} min`;
}
