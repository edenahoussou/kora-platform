import { getApp, getApps, initializeApp } from 'firebase/app';
import type { FirebaseOptions } from 'firebase/app';
import { getMessaging, getToken, isSupported } from 'firebase/messaging';
import type { Messaging } from 'firebase/messaging';
import { update as updatePushPreference } from '@/routes/settings/notifications/push';

export type OpsFirebaseConfig = FirebaseOptions & { vapidKey: string };

/** État d'activation du push navigateur, distinct de la préférence serveur. */
export type OpsWebPushStatus =
    | 'unsupported'
    | 'permission-default'
    | 'permission-denied'
    | 'not-configured'
    | 'registering'
    | 'enabled'
    | 'failed';

export type OpsPushClientPayload = {
    title?: string;
    body?: string;
    url?: string;
    notification_uuid?: string | null;
};

export const OPS_WEB_PUSH_SW_PATH = '/firebase-messaging-sw.js';
export const OPS_WEB_PUSH_SW_SCOPE = '/';
export const OPS_WEB_PUSH_CLIENT_MESSAGE = 'kora-ops-push';

export const OPS_WEB_PUSH_RESUMED_KEY = 'kora-ops-web-push-resumed';

const DEVICE_KEY = 'kora-ops-web-push-device';

let messagingPromise: Promise<Messaging | null> | null = null;

/** HTTPS, Notification, service worker et PushManager sont tous requis. */
export function isOpsWebPushSupported(): boolean {
    return (
        typeof window !== 'undefined' &&
        window.isSecureContext &&
        'Notification' in window &&
        'serviceWorker' in navigator &&
        'PushManager' in window
    );
}

export function readOpsNotificationPermission(): NotificationPermission {
    return 'Notification' in window ? Notification.permission : 'default';
}

export async function getOpsMessaging(
    config: OpsFirebaseConfig,
): Promise<Messaging | null> {
    if (!(await isSupported())) {
        return null;
    }

    messagingPromise ??= Promise.resolve(
        getApps().length ? getApp() : initializeApp(config),
    ).then((app) => getMessaging(app));

    return messagingPromise;
}

/** Enregistre le worker au scope racine ; un appel répété ne crée pas de doublon. */
export async function registerOpsServiceWorker(): Promise<ServiceWorkerRegistration | null> {
    if (!isOpsWebPushSupported()) {
        return null;
    }

    const registration = await navigator.serviceWorker.register(
        OPS_WEB_PUSH_SW_PATH,
        { scope: OPS_WEB_PUSH_SW_SCOPE },
    );
    await navigator.serviceWorker.ready;

    return registration;
}

export async function requestOpsPushToken(
    config: OpsFirebaseConfig,
    registration: ServiceWorkerRegistration,
): Promise<string> {
    const messaging = await getOpsMessaging(config);

    if (messaging === null) {
        throw new Error('push-messaging-unsupported');
    }

    return getToken(messaging, {
        vapidKey: config.vapidKey,
        serviceWorkerRegistration: registration,
    });
}

/**
 * Le service worker affiche la notification et prévient la page : la page met
 * à jour son compteur et joue le son d'alerte si l'utilisateur l'a activé.
 */
export function listenForOpsPush(
    onNotification: (payload: OpsPushClientPayload) => void,
): () => void {
    if (!('serviceWorker' in navigator)) {
        return () => undefined;
    }

    const handler = (event: MessageEvent) => {
        const data = event.data as {
            type?: string;
            payload?: OpsPushClientPayload;
        } | null;

        if (data?.type !== OPS_WEB_PUSH_CLIENT_MESSAGE) {
            return;
        }

        onNotification(data.payload ?? {});
    };

    navigator.serviceWorker.addEventListener('message', handler);

    return () =>
        navigator.serviceWorker.removeEventListener('message', handler);
}

function readFingerprint(): string {
    try {
        const stored = window.localStorage.getItem(DEVICE_KEY);

        if (stored) {
            return stored;
        }

        const created = crypto.randomUUID();
        window.localStorage.setItem(DEVICE_KEY, created);

        return created;
    } catch {
        return crypto.randomUUID();
    }
}

/**
 * Inscrit (ou retire avec `null`) le navigateur courant pour le compte
 * authentifié. Le token ne quitte jamais le serveur vers le stockage local.
 */
export async function registerOpsPushDevice(
    pushToken: string | null,
): Promise<boolean> {
    const xsrf = document.cookie
        .split('; ')
        .find((part) => part.startsWith('XSRF-TOKEN='))
        ?.slice('XSRF-TOKEN='.length);
    const response = await fetch(updatePushPreference.url(), {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            ...(xsrf ? { 'X-XSRF-TOKEN': decodeURIComponent(xsrf) } : {}),
        },
        body: JSON.stringify({
            device_fingerprint: readFingerprint(),
            device_name: 'Navigateur Web',
            push_token: pushToken,
        }),
    });

    if (!response.ok) {
        throw new Error(`push-registration-${response.status}`);
    }

    const result = (await response.json()) as { data?: { enabled?: boolean } };

    return result.data?.enabled === true;
}

/** Retrait best-effort au logout : n'appelle le serveur que si ce navigateur s'est inscrit. */
export async function unregisterOpsPushDevice(): Promise<void> {
    window.sessionStorage.removeItem(OPS_WEB_PUSH_RESUMED_KEY);

    if (!window.localStorage.getItem(DEVICE_KEY)) {
        return;
    }

    await registerOpsPushDevice(null);
}
