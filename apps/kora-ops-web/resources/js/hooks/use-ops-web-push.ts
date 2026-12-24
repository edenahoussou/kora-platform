import { useCallback, useEffect, useState } from 'react';
import {
    isOpsWebPushSupported,
    OPS_WEB_PUSH_RESUMED_KEY,
    readOpsNotificationPermission,
    registerOpsPushDevice,
    registerOpsServiceWorker,
    requestOpsPushToken,
} from '@/lib/firebase-messaging';
import type {
    OpsFirebaseConfig,
    OpsWebPushStatus,
} from '@/lib/firebase-messaging';
import { webPushConfiguration } from '@/routes/api/v1/notifications';

type WebPushConfiguration = {
    configured: boolean;
    firebase: OpsFirebaseConfig | null;
};

export type OpsWebPush = {
    status: OpsWebPushStatus;
    enable: () => Promise<boolean>;
    disable: () => Promise<void>;
};

type SyncOutcome = 'idle' | 'enabled' | 'failed' | 'not-configured';

function reportPushFailure(error: unknown): void {
    const message = error instanceof Error ? error.message : 'unknown-error';
    console.warn('[kora-ops-web-push]', message);
}

async function fetchConfiguration(): Promise<WebPushConfiguration | null> {
    try {
        const response = await fetch(webPushConfiguration.url(), {
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
        });

        return response.ok
            ? ((await response.json()) as WebPushConfiguration)
            : null;
    } catch {
        return null;
    }
}

async function synchronizeRegistration(): Promise<SyncOutcome> {
    const configuration = await fetchConfiguration();

    if (configuration === null) {
        return 'failed';
    }

    if (!configuration.configured || configuration.firebase === null) {
        return 'not-configured';
    }

    const registration = await registerOpsServiceWorker();

    if (registration === null) {
        return 'failed';
    }

    const token = await requestOpsPushToken(
        configuration.firebase,
        registration,
    );

    return (await registerOpsPushDevice(token)) ? 'enabled' : 'failed';
}

export async function isOpsWebPushConfigured(): Promise<boolean> {
    return (await fetchConfiguration())?.configured === true;
}

/**
 * La déconnexion retire le token de ce navigateur : on le réinscrit une fois
 * par session pour un compte qui a gardé les notifications actives.
 */
export async function resumeOpsWebPush(): Promise<void> {
    if (window.sessionStorage.getItem(OPS_WEB_PUSH_RESUMED_KEY)) {
        return;
    }

    if ((await synchronizeRegistration()) === 'enabled') {
        window.sessionStorage.setItem(OPS_WEB_PUSH_RESUMED_KEY, 'true');
    }
}

/** Statut affiché : dérivé de l'environnement, de la préférence et du dernier essai. */
function deriveStatus(
    supported: boolean,
    permission: NotificationPermission,
    enabled: boolean,
    optedOut: boolean,
    outcome: SyncOutcome,
): OpsWebPushStatus {
    if (!supported) {
        return 'unsupported';
    }

    if (permission === 'denied') {
        return 'permission-denied';
    }

    if (!enabled || optedOut) {
        return 'permission-default';
    }

    if (outcome === 'failed') {
        return 'failed';
    }

    if (outcome === 'not-configured') {
        return 'not-configured';
    }

    if (outcome === 'enabled') {
        return 'enabled';
    }

    return permission === 'granted' ? 'registering' : 'permission-default';
}

/**
 * Opt-in push navigateur piloté par la préférence de compte : demander la
 * permission, enregistrer le service worker et inscrire le token FCM.
 * La permission n'est jamais demandée sans geste utilisateur.
 */
export function useOpsWebPush(enabled: boolean): OpsWebPush {
    const [supported] = useState(isOpsWebPushSupported);
    const [permission, setPermission] = useState(readOpsNotificationPermission);
    const [activated, setActivated] = useState(false);
    const [optedOut, setOptedOut] = useState(false);
    const [outcome, setOutcome] = useState<SyncOutcome>('idle');
    const isActive = enabled || activated;

    useEffect(() => {
        if (!supported || !isActive || permission !== 'granted') {
            return;
        }

        let cancelled = false;

        void synchronizeRegistration()
            .then((next) => {
                if (!cancelled) {
                    setOutcome(next);
                }
            })
            .catch((error: unknown) => {
                if (!cancelled) {
                    reportPushFailure(error);
                    setOutcome('failed');
                }
            });

        return () => {
            cancelled = true;
        };
    }, [supported, isActive, permission]);

    const enable = useCallback(async (): Promise<boolean> => {
        if (!isOpsWebPushSupported()) {
            return false;
        }

        setOptedOut(false);

        try {
            const current =
                readOpsNotificationPermission() === 'granted'
                    ? 'granted'
                    : await Notification.requestPermission();

            setPermission(current);

            if (current !== 'granted') {
                return false;
            }

            const next = await synchronizeRegistration();
            setOutcome(next);
            setActivated(next === 'enabled');

            return next === 'enabled';
        } catch (error) {
            reportPushFailure(error);
            setOutcome('failed');

            return false;
        }
    }, []);

    const disable = useCallback(async (): Promise<void> => {
        setActivated(false);
        setOptedOut(true);
        setOutcome('idle');

        try {
            await registerOpsPushDevice(null);
        } catch {
            // La préférence serveur purge aussi les tokens : le retrait local est best-effort.
        }
    }, []);

    return {
        status: deriveStatus(
            supported,
            permission,
            isActive,
            optedOut,
            outcome,
        ),
        enable,
        disable,
    };
}
