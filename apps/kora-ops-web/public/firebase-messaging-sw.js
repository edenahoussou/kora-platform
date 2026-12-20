/* KORA OPS — notifications système hors application.
 *
 * Le service worker ne contient aucun secret : il ne reçoit que des codes,
 * des UUID et les textes d'alerte déjà expurgés par le serveur.
 */

const DEFAULT_ICON = '/android-chrome-192x192.png';
const DEFAULT_BADGE = '/favicon-32x32.png';
const CLIENT_MESSAGE_TYPE = 'kora-ops-push';

self.addEventListener('install', () => {
    self.skipWaiting();
});

self.addEventListener('activate', (event) => {
    event.waitUntil(self.clients.claim());
});

self.addEventListener('push', (event) => {
    const payload = readPayload(event);

    if (payload === null) {
        return;
    }

    const options = {
        body: payload.body,
        icon: payload.icon,
        badge: payload.badge,
        data: {
            url: sameOriginPath(payload.url),
            notification_uuid: payload.notificationUuid,
        },
    };

    if (payload.tag !== '') {
        options.tag = payload.tag;
    }

    event.waitUntil(
        Promise.all([
            self.registration.showNotification(payload.title, options),
            broadcastToClients(payload),
        ]),
    );
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();

    const url = sameOriginPath(event.notification.data?.url);

    event.waitUntil(focusOrOpen(url));
});

/** @returns {{title: string, body: string, icon: string, badge: string, tag: string, url: string, notificationUuid: string}|null} */
function readPayload(event) {
    if (!event.data) {
        return null;
    }

    let message;

    try {
        message = event.data.json();
    } catch {
        return {
            title: 'KORA OPS',
            body: event.data.text(),
            icon: DEFAULT_ICON,
            badge: DEFAULT_BADGE,
            tag: '',
            url: '/',
            notificationUuid: '',
        };
    }

    const notification = message.notification ?? {};
    const data = message.data ?? {};

    return {
        title: notification.title ?? data.title ?? 'KORA OPS',
        body: notification.body ?? data.body ?? '',
        icon: notification.icon ?? data.icon ?? DEFAULT_ICON,
        badge: notification.badge ?? data.badge ?? DEFAULT_BADGE,
        tag: notification.tag ?? data.tag ?? '',
        url: data.url ?? '',
        notificationUuid: data.notification_uuid ?? '',
    };
}

/** N'accepte qu'un chemin du même origin : jamais d'URL externe ni de schéma. */
function sameOriginPath(value) {
    if (typeof value !== 'string' || value === '') {
        return '/';
    }

    try {
        const target = new URL(value, self.location.origin);

        return target.origin === self.location.origin
            ? `${target.pathname}${target.search}${target.hash}`
            : '/';
    } catch {
        return '/';
    }
}

async function broadcastToClients(payload) {
    const windows = await self.clients.matchAll({
        type: 'window',
        includeUncontrolled: true,
    });

    windows.forEach((client) => {
        if (new URL(client.url).origin !== self.location.origin) {
            return;
        }

        client.postMessage({
            type: CLIENT_MESSAGE_TYPE,
            payload: {
                title: payload.title,
                body: payload.body,
                url: sameOriginPath(payload.url),
                notification_uuid: payload.notificationUuid,
            },
        });
    });
}

async function focusOrOpen(path) {
    const target = new URL(path, self.location.origin);
    const windows = await self.clients.matchAll({
        type: 'window',
        includeUncontrolled: true,
    });

    for (const client of windows) {
        if (new URL(client.url).origin !== self.location.origin) {
            continue;
        }

        await client.focus();

        if (client.url !== target.href && 'navigate' in client) {
            try {
                await client.navigate(target.href);
            } catch {
                // La fenêtre existante reste utilisable si la navigation est refusée.
            }
        }

        return;
    }

    await self.clients.openWindow(target.href);
}
