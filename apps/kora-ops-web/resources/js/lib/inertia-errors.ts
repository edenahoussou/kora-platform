import type { HttpExceptionResponse } from '@inertiajs/core';

export function responseMessage(
    response: HttpExceptionResponse,
    fallback: string,
): string {
    const data = response.data;

    if (typeof data === 'object' && data !== null && 'message' in data) {
        const message = data.message;

        return typeof message === 'string' ? message : fallback;
    }

    if (typeof data === 'string' && data !== '') {
        try {
            const parsed = JSON.parse(data) as { message?: unknown };

            return typeof parsed.message === 'string'
                ? parsed.message
                : fallback;
        } catch {
            return fallback;
        }
    }

    return fallback;
}

export function firstError(
    errors: Record<string, string | string[]>,
): string | null {
    const first = Object.values(errors)[0];

    return Array.isArray(first) ? first[0] : (first ?? null);
}
