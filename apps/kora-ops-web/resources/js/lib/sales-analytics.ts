import { usePage } from '@inertiajs/react';
import { useCallback, useEffect, useRef } from 'react';

type Metric =
    | { event: 'search_performed'; results: number }
    | {
          event: 'payment_method_offered' | 'payment_method_selected';
          method: string;
      }
    | { event: 'sale_error'; reason: 'validation' | 'unavailable' };

let journey: string | undefined;
export function salesHeaders(): Record<string, string> {
    return journey ? { 'X-Sales-Journey': journey } : {};
}
function send(context: unknown, metric: Metric) {
    if (typeof context !== 'string' || !context) {
        return;
    }

    try {
        if (!journey || metric.event === 'search_performed') {
            journey = crypto.randomUUID();
        }

        const token = document.cookie
            .split('; ')
            .find((item) => item.startsWith('XSRF-TOKEN='))
            ?.slice(11);

        if (!token) {
            return;
        }

        void fetch('/sales-metrics', {
            method: 'POST',
            mode: 'same-origin',
            redirect: 'error',
            referrerPolicy: 'no-referrer',
            headers: {
                'X-XSRF-TOKEN': decodeURIComponent(token),
                'Content-Type': 'application/json',
                Accept: 'application/json',
            },
            body: JSON.stringify({
                context,
                journey,
                id: crypto.randomUUID(),
                ...metric,
            }),
        }).catch(() => undefined);
    } catch {
        return;
    }
}

export function searchCompleted(page: { props: Record<string, unknown> }) {
    const results = page.props.outboundItineraries;

    if (Array.isArray(results)) {
        send(page.props.salesContext, {
            event: 'search_performed',
            results: Math.min(results.length, 1000),
        });
    }
}
export function useSaleMetric() {
    const context = usePage().props.salesContext;

    return useCallback((metric: Metric) => send(context, metric), [context]);
}
export function usePaymentMetrics(methods: string[]) {
    const track = useSaleMetric();
    const offered = useRef(new Set<string>());
    useEffect(() => {
        for (const method of methods) {
            if (!offered.current.has(method)) {
                offered.current.add(method);
                track({ event: 'payment_method_offered', method });
            }
        }
    }, [track, methods]);

    return (method: string) =>
        track({ event: 'payment_method_selected', method });
}
