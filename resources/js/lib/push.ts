import { goTo } from './routes';

/**
 * Push notifications on this device: Web Push in browsers, Firebase through Capacitor's
 * PushNotifications plugin inside the Android app.
 */
type PushConfig = { web_public_key: string | null; android: boolean; devices: PushDevice[] };
export type PushDevice = { id: number; platform: 'web' | 'android'; label: string | null; last_used_at: string | null; created_at: string };
export type PushState = 'unsupported' | 'unavailable' | 'blocked' | 'off' | 'on';

type NativePushPlugin = {
    checkPermissions(): Promise<{ receive: string }>;
    requestPermissions(): Promise<{ receive: string }>;
    register(): Promise<void>;
    unregister?(): Promise<void>;
    addListener(event: string, callback: (payload: any) => void): Promise<{ remove(): void }>;
};
type CapacitorGlobal = { isNativePlatform?: () => boolean; Plugins?: { PushNotifications?: NativePushPlugin } };

const nativeTokenKey = 'weberflow-native-push-token';

function capacitor(): CapacitorGlobal | undefined {
    return (window as unknown as { Capacitor?: CapacitorGlobal }).Capacitor;
}

function nativePlugin(): NativePushPlugin | null {
    const native = capacitor();

    return native?.isNativePlatform?.() ? native.Plugins?.PushNotifications ?? null : null;
}

export function isNativeApp(): boolean {
    return Boolean(capacitor()?.isNativePlatform?.());
}

function cookie(name: string): string {
    return decodeURIComponent(document.cookie.split('; ').find((part) => part.startsWith(`${name}=`))?.split('=')[1] ?? '');
}

async function call<T>(path: string, init: RequestInit = {}): Promise<T> {
    const response = await fetch(path, { ...init, credentials: 'include', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': cookie('XSRF-TOKEN'), ...init.headers } });
    if (!response.ok) {
        throw new Error(`Push request failed (${response.status})`);
    }

    return response.status === 204 ? (undefined as T) : response.json();
}

export async function pushConfig(): Promise<PushConfig> {
    return (await call<{ data: PushConfig }>('/api/v1/push')).data;
}

function browserLabel(): string {
    const agent = navigator.userAgent;
    const browser = /Edg\//.test(agent) ? 'Edge' : /Firefox\//.test(agent) ? 'Firefox' : /Chrome\//.test(agent) ? 'Chrome' : /Safari\//.test(agent) ? 'Safari' : 'Browser';
    const system = /Android/.test(agent) ? 'Android' : /iPhone|iPad/.test(agent) ? 'iOS' : /Windows/.test(agent) ? 'Windows' : /Mac OS/.test(agent) ? 'macOS' : /Linux/.test(agent) ? 'Linux' : '';

    return system ? `${browser} on ${system}` : browser;
}

function serverKeyBytes(key: string): Uint8Array<ArrayBuffer> {
    const base64 = (key + '='.repeat((4 - (key.length % 4)) % 4)).replace(/-/g, '+').replace(/_/g, '/');

    return Uint8Array.from(atob(base64), (character) => character.charCodeAt(0));
}

async function browserSubscription(): Promise<PushSubscription | null> {
    const registration = await navigator.serviceWorker.getRegistration('/');

    return registration ? registration.pushManager.getSubscription() : null;
}

/**
 * Whether this device gets pushes now, or why it cannot.
 */
export async function pushState(): Promise<PushState> {
    const plugin = nativePlugin();
    if (isNativeApp()) {
        if (!plugin) {
            return 'unsupported';
        }
        const { receive } = await plugin.checkPermissions();

        return receive === 'denied' ? 'blocked' : receive === 'granted' && localStorage.getItem(nativeTokenKey) ? 'on' : 'off';
    }

    if (!('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) {
        return 'unsupported';
    }
    if (Notification.permission === 'denied') {
        return 'blocked';
    }

    return Notification.permission === 'granted' && (await browserSubscription()) ? 'on' : 'off';
}

/**
 * Ask for permission (when needed) and register this device with the server.
 */
export async function enablePush(): Promise<PushState> {
    const plugin = nativePlugin();
    if (isNativeApp()) {
        if (!plugin) {
            return 'unsupported';
        }
        const { receive } = await plugin.requestPermissions();
        if (receive !== 'granted') {
            return 'blocked';
        }
        listenNative(plugin);
        await plugin.register();

        return 'on';
    }

    const config = await pushConfig();
    if (!config.web_public_key) {
        return 'unavailable';
    }
    if ((await Notification.requestPermission()) !== 'granted') {
        return 'blocked';
    }

    const registration = await navigator.serviceWorker.register('/sw.js', { scope: '/' });
    await navigator.serviceWorker.ready;
    let subscription = await registration.pushManager.getSubscription();
    const expectedKey = serverKeyBytes(config.web_public_key);
    const currentKey = subscription?.options.applicationServerKey ? new Uint8Array(subscription.options.applicationServerKey) : null;

    // A subscription made with an older server key can no longer be delivered to.
    if (subscription && currentKey && currentKey.join() !== expectedKey.join()) {
        await subscription.unsubscribe();
        subscription = null;
    }

    subscription ??= await registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: expectedKey });
    const { endpoint, keys } = subscription.toJSON();
    await call('/api/v1/push/devices', { method: 'POST', body: JSON.stringify({ platform: 'web', token: endpoint, keys, label: browserLabel() }) });

    return 'on';
}

export async function disablePush(): Promise<PushState> {
    const plugin = nativePlugin();
    if (isNativeApp()) {
        const token = localStorage.getItem(nativeTokenKey);
        if (token) {
            await call('/api/v1/push/devices', { method: 'DELETE', body: JSON.stringify({ token }) });
        }
        localStorage.removeItem(nativeTokenKey);
        await plugin?.unregister?.();

        return 'off';
    }

    const subscription = await browserSubscription();
    if (subscription) {
        await call('/api/v1/push/devices', { method: 'DELETE', body: JSON.stringify({ token: subscription.endpoint }) });
        await subscription.unsubscribe();
    }

    return 'off';
}

/**
 * When signing out, stop this device getting the person's notifications (the subscription itself is kept for the next person).
 */
export async function forgetDeviceOnSignOut(): Promise<void> {
    try {
        const token = isNativeApp() ? localStorage.getItem(nativeTokenKey) : (await browserSubscription())?.endpoint;
        if (token) {
            await call('/api/v1/push/devices', { method: 'DELETE', body: JSON.stringify({ token }) });
        }
    } catch {
        // Signing out still works when the device cannot be removed.
    }
}

/**
 * On every app start: keep an already-allowed device registered to whoever is signed in, and open pages from tapped notifications.
 */
export async function resumePush(): Promise<void> {
    try {
        if ('serviceWorker' in navigator) {
            navigator.serviceWorker.addEventListener('message', (event) => {
                if (event.data?.type === 'weberflow:open' && typeof event.data.url === 'string') {
                    goTo(event.data.url);
                }
            });
        }
        if ((await pushState()) === 'on' || (isNativeApp() && nativePlugin() && (await nativePlugin()!.checkPermissions()).receive === 'granted')) {
            await enablePush();
        }
    } catch {
        // Push is optional; the app works without it.
    }
}

let nativeListening = false;

function listenNative(plugin: NativePushPlugin): void {
    if (nativeListening) {
        return;
    }
    nativeListening = true;

    void plugin.addListener('registration', ({ value }: { value: string }) => {
        localStorage.setItem(nativeTokenKey, value);
        void call('/api/v1/push/devices', { method: 'POST', body: JSON.stringify({ platform: 'android', token: value, label: 'Android app' }) });
    });
    void plugin.addListener('pushNotificationActionPerformed', ({ notification }: { notification: { data?: { url?: string } } }) => {
        const url = notification.data?.url;
        if (url) {
            const target = new URL(url, window.location.origin);
            goTo(target.pathname + target.search);
        }
    });
}
