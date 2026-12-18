import { useEffect, useState } from 'react';
import { BellRing, Globe, LoaderCircle, Smartphone, Trash2 } from 'lucide-react';
import { Button } from '../components/ui/button';
import { Card } from '../components/ui/card';
import { disablePush, enablePush, isNativeApp, pushConfig, pushState, type PushDevice, type PushState } from '../lib/push';
import { request } from './planning-view';

const muted = 'text-[#68736c] dark:text-[#a8b1ab]';

const stateText: Record<PushState, string> = {
    on: 'Notifications pop up on this device, even when WeberFlow is closed.',
    off: 'Turn this on to get notifications on this device when WeberFlow is closed.',
    blocked: 'Notifications are blocked for this site. Allow them in your browser or phone settings, then turn this on again.',
    unsupported: 'This browser cannot show push notifications. On iPhone, add WeberFlow to your Home Screen first.',
    unavailable: 'Push notifications are not set up on this server yet.',
};

/**
 * Settings → Notifications: push on this device, and the list of devices that get them.
 */
export function PushSettings({ enabled }: { enabled: boolean }) {
    const [state, setState] = useState<PushState | null>(null);
    const [devices, setDevices] = useState<PushDevice[]>([]);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');

    async function refresh() {
        const [current, config] = await Promise.all([pushState(), pushConfig()]);
        setState(!isNativeApp() && current === 'off' && !config.web_public_key ? 'unavailable' : current);
        setDevices(config.devices);
    }

    useEffect(() => {
        refresh().catch(() => setState('unsupported'));
    }, []);

    async function toggle() {
        setBusy(true);
        setError('');
        try {
            setState(state === 'on' ? await disablePush() : await enablePush());
            await refresh();
        } catch {
            setError('Could not change push notifications on this device. Try again.');
        } finally {
            setBusy(false);
        }
    }

    async function remove(device: PushDevice) {
        await request('/api/v1/push/devices', { method: 'DELETE', body: JSON.stringify({ id: device.id }) });
        await refresh();
    }

    return <Card className="mt-5 p-5 sm:p-6">
        <div className="flex flex-wrap items-start justify-between gap-4">
            <div className="flex gap-3"><span className="grid size-10 shrink-0 place-items-center rounded-xl bg-brand-50 text-brand-700 dark:bg-brand-900 dark:text-brand-300"><BellRing size={18} /></span><div><h2 className="text-lg font-bold">Push notifications</h2><p className={`max-w-xl text-sm ${muted}`}>{state ? stateText[state] : 'Checking this device…'}</p>{!enabled && state === 'on' && <p className="mt-1 text-sm text-[#a35b12]">Push is switched off in your notification settings above, so nothing will be sent.</p>}</div></div>
            {state && ['on', 'off'].includes(state) && <Button onClick={toggle} disabled={busy} variant={state === 'on' ? 'outline' : 'default'}>{busy && <LoaderCircle size={15} className="animate-spin" />}{state === 'on' ? 'Turn off on this device' : 'Turn on for this device'}</Button>}
        </div>
        {error && <p className="mt-3 text-sm text-[#b64545]">{error}</p>}
        {devices.length > 0 && <div className="mt-5"><h3 className="mb-2 text-sm font-semibold">Devices getting your notifications</h3><ul className="grid gap-2">{devices.map((device) => <li key={device.id} className="flex items-center gap-3 rounded-xl bg-[#f7f8f4] px-3 py-2.5 dark:bg-[#222a25]">{device.platform === 'android' ? <Smartphone size={16} className="shrink-0 text-brand-600" /> : <Globe size={16} className="shrink-0 text-brand-600" />}<span className="min-w-0 flex-1"><span className="block truncate text-sm font-medium">{device.label ?? (device.platform === 'android' ? 'Android app' : 'Browser')}</span><small className={muted}>Added {new Date(device.created_at).toLocaleDateString()}{device.last_used_at ? ` · last notified ${new Date(device.last_used_at).toLocaleString()}` : ''}</small></span><button aria-label={`Stop notifications on ${device.label ?? device.platform}`} onClick={() => void remove(device)} className="text-[#8a958d] hover:text-[#b64545]"><Trash2 size={15} /></button></li>)}</ul></div>}
    </Card>;
}
