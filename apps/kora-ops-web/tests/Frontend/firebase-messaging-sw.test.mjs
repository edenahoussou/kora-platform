import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { createContext, runInContext } from 'node:vm';

const ORIGIN = 'https://ops.kora.test';
const source = readFileSync(
    new URL('../../public/firebase-messaging-sw.js', import.meta.url),
    'utf8',
);

function loadWorker() {
    const listeners = new Map();
    const context = createContext({
        URL,
        console,
        self: {
            location: { origin: ORIGIN },
            addEventListener: (type, handler) => listeners.set(type, handler),
            registration: { showNotification: async () => undefined },
            clients: {
                matchAll: async () => [],
                openWindow: async () => undefined,
            },
        },
    });

    runInContext(source, context);

    return { context, listeners };
}

test('only accepts same-origin paths for notification clicks', () => {
    const { context } = loadWorker();

    assert.equal(context.sameOriginPath('https://evil.example/departures'), '/');
    assert.equal(context.sameOriginPath('//evil.example/departures'), '/');
    assert.equal(context.sameOriginPath('javascript:alert(1)'), '/');
    assert.equal(context.sameOriginPath(''), '/');
    assert.equal(context.sameOriginPath(undefined), '/');
    assert.equal(
        context.sameOriginPath('/departures/abc?open=1#top'),
        '/departures/abc?open=1#top',
    );
    assert.equal(
        context.sameOriginPath(`${ORIGIN}/departures/abc`),
        '/departures/abc',
    );
});

test('reads title, body, icon, badge and tag from a notification payload', () => {
    const { context } = loadWorker();
    const payload = context.readPayload({
        data: {
            json: () => ({
                notification: {
                    title: 'Nouveau billet vendu',
                    body: 'Un billet a été vendu.',
                },
                data: {
                    icon: '/android-chrome-192x192.png',
                    badge: '/favicon-32x32.png',
                    tag: 'ops-123',
                    url: '/departures/abc',
                    notification_uuid: 'notif-1',
                },
            }),
        },
    });

    assert.equal(payload.title, 'Nouveau billet vendu');
    assert.equal(payload.body, 'Un billet a été vendu.');
    assert.equal(payload.icon, '/android-chrome-192x192.png');
    assert.equal(payload.badge, '/favicon-32x32.png');
    assert.equal(payload.tag, 'ops-123');
    assert.equal(payload.url, '/departures/abc');
    assert.equal(payload.notificationUuid, 'notif-1');
});

test('falls back to data fields and ignores a push without payload', () => {
    const { context } = loadWorker();

    assert.equal(context.readPayload({ data: null }), null);

    const payload = context.readPayload({
        data: { json: () => ({ data: { title: 'Alerte', body: 'Texte' } }) },
    });

    assert.equal(payload.title, 'Alerte');
    assert.equal(payload.body, 'Texte');
    assert.equal(payload.icon, '/android-chrome-192x192.png');
    assert.equal(payload.badge, '/favicon-32x32.png');
    assert.equal(payload.tag, '');
});
