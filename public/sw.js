/*
 * WeberFlow service worker: shows push notifications and opens the right page when one is clicked.
 * Served from the site root so it can receive pushes for every page.
 */
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) => event.waitUntil(self.clients.claim()));

self.addEventListener('push', (event) => {
    let message = { title: 'WeberFlow', body: 'You have a new notification.', url: '/app', tag: undefined };

    try {
        message = { ...message, ...event.data.json() };
    } catch {
        // A push without a readable body still tells the person something happened.
    }

    event.waitUntil((async () => {
        // Someone looking at WeberFlow already sees it arrive in the app, so no system pop-up as well.
        const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
        if (windows.some((client) => client.focused && client.visibilityState === 'visible')) {
            return;
        }

        await self.registration.showNotification(message.title, {
            body: message.body,
            tag: message.tag,
            icon: '/favicon.ico',
            badge: '/favicon.ico',
            data: { url: message.url },
        });
    })());
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const target = new URL(event.notification.data?.url || '/app', self.location.origin);

    event.waitUntil((async () => {
        const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
        const open = windows.find((client) => new URL(client.url).origin === target.origin);

        if (open) {
            await open.focus();
            open.postMessage({ type: 'weberflow:open', url: target.pathname + target.search });
            return;
        }

        await self.clients.openWindow(target.href);
    })());
});
