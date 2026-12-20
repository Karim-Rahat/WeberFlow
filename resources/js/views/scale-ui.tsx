import { useState, type ReactNode } from 'react';

export type ApiError = { message?: string; errors?: Record<string, string[]> };
export type StatusUpdate = { id: number; status: string; title: string; body: string | null; author: { id: number; name: string }; created_at: string };
export type PersonRef = { id: number; name: string };

export const statusOptions: [string, string][] = [['on_track', 'On track'], ['at_risk', 'At risk'], ['off_track', 'Off track'], ['on_hold', 'On hold'], ['complete', 'Complete']];

export function statusLabel(status: string | null | undefined): string {
    return statusOptions.find(([value]) => value === status)?.[1] ?? 'No status';
}

export function StatusPill({ status }: { status: string | null | undefined }) {
    const tone = status === 'on_track' || status === 'complete'
        ? 'bg-[#e3f4ec] text-[#16704b] dark:bg-[#133a47] dark:text-[#80cfe2]'
        : status === 'at_risk' || status === 'on_hold'
            ? 'bg-[#fbf0d9] text-[#8a5a00] dark:bg-[#3b2f17] dark:text-[#f0c36a]'
            : status === 'off_track'
                ? 'bg-[#fde4e1] text-[#a1271b] dark:bg-[#43201c] dark:text-[#ff9d90]'
                : 'bg-[#eeeceb] text-[#6d6e6f] dark:bg-[#323234] dark:text-[#a2a0a2]';

    return <span className={`inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold ${tone}`}><span className="size-1.5 rounded-full bg-current" />{statusLabel(status)}</span>;
}

export function ProgressBar({ value, tone = 'brand' }: { value: number; tone?: 'brand' | 'blue' }) {
    const clamped = Math.max(0, Math.min(100, value));

    return <div className="flex items-center gap-3"><div className="h-2 flex-1 overflow-hidden rounded-full bg-[#e8ebe5] dark:bg-[#2b343d]"><div className={`h-full rounded-full transition-[width] ${tone === 'blue' ? 'bg-[#4573d2]' : 'bg-brand-600 dark:bg-brand-300'}`} style={{ width: `${clamped}%` }} /></div><span className="w-10 text-right text-xs font-semibold tabular-nums">{clamped}%</span></div>;
}

export function formatMinutes(minutes: number): string {
    const hours = Math.floor(minutes / 60);
    const rest = minutes % 60;

    return hours > 0 ? `${hours}h${rest ? ` ${rest}m` : ''}` : `${rest}m`;
}

export function initials(name: string): string {
    return name.split(' ').map((part) => part[0]).join('').slice(0, 2).toUpperCase();
}

/**
 * A person's photo, or their initials when there is no photo or it fails to load.
 */
export function Avatar({ name, size = 'md', src }: { name: string; size?: 'xs' | 'sm' | 'md'; src?: string | null }) {
    const sizing = size === 'xs' ? 'size-5 text-[8px]' : size === 'sm' ? 'size-6 text-[9px]' : 'size-8 text-[11px]';
    const [failedSrc, setFailedSrc] = useState<string | null>(null);
    if (src && src !== failedSrc) {
        return <img src={src} alt={name} title={name} onError={() => setFailedSrc(src)} className={`${sizing} shrink-0 rounded-full object-cover`} />;
    }
    return <span title={name} className={`grid shrink-0 place-items-center rounded-full bg-brand-100 font-bold text-brand-700 dark:bg-brand-900 dark:text-brand-300 ${sizing}`}>{initials(name)}</span>;
}

export type TaskTag = { id: number; name: string; color: string | null };

const tagHues: Record<string, string> = {
    red: 'bg-[#f06a6a] text-white', orange: 'bg-[#ec8d71] text-white', yellow: 'bg-[#f1bd6c] text-[#1e1f21]', green: 'bg-[#5da283] text-white',
    teal: 'bg-[#4ecbc4] text-[#1e1f21]', blue: 'bg-[#4573d2] text-white', purple: 'bg-[#a66dd4] text-white', pink: 'bg-[#e8829c] text-white',
    brown: 'bg-[#a87e5e] text-white', 'warm-gray': 'bg-[#8d84ad] text-white',
};

/**
 * Asana's tag colors (dark-red, light-teal, none…) as chip classes; tags without a color are gray.
 */
export function tagClass(color: string | null): string {
    const hue = (color ?? '').replace(/^(dark|light)-/, '');

    return tagHues[hue] ?? 'bg-[#e8e5e4] text-[#1e1f21] dark:bg-[#454447] dark:text-[#f5f4f3]';
}

export function TagChip({ tag, onRemove }: { tag: TaskTag; onRemove?: () => void }) {
    return <span className={`inline-flex max-w-full shrink-0 items-center gap-1 rounded px-1.5 py-0.5 text-xs font-medium ${tagClass(tag.color)}`} title={tag.name}>
        <span className="truncate">{tag.name}</span>
        {onRemove && <button type="button" aria-label={`Remove tag ${tag.name}`} onClick={onRemove} className="-mr-0.5 rounded px-0.5 leading-none opacity-70 hover:opacity-100">×</button>}
    </span>;
}

export function PageHeader({ eyebrow, title, description, action }: { eyebrow: string; title: string; description?: string; action?: ReactNode }) {
    return <div className="flex flex-wrap items-end justify-between gap-4"><div><p className="text-sm font-bold text-brand-600 dark:text-brand-300">{eyebrow}</p><h1 className="mt-1 text-3xl font-semibold tracking-[-.04em]">{title}</h1>{description && <p className="mt-2 max-w-2xl text-sm text-[#68736c] dark:text-[#9aa8b2]">{description}</p>}</div>{action}</div>;
}

export function Notice({ message, error = false }: { message: string; error?: boolean }) {
    if (!message) {
        return null;
    }

    return <div className={`rounded-xl px-4 py-3 text-sm font-semibold ${error ? 'bg-red-50 text-red-700 dark:bg-red-950 dark:text-red-300' : 'bg-brand-50 text-brand-700 dark:bg-brand-900 dark:text-brand-300'}`}>{message}</div>;
}

export function EmptyState({ icon, title, description }: { icon: ReactNode; title: string; description: string }) {
    return <div className="grid place-items-center rounded-2xl border border-dashed border-[#cdd5cd] p-10 text-center dark:border-[#3a4652]"><span className="text-[#8a958d]">{icon}</span><h3 className="mt-3 font-semibold">{title}</h3><p className="mt-1 max-w-sm text-sm text-[#68736c] dark:text-[#9aa8b2]">{description}</p></div>;
}

export const selectClass = 'h-10 w-full rounded-xl border border-[#dce3dc] bg-white px-3 text-sm dark:border-[#313d48] dark:bg-[#1a2027]';
export const textareaClass = 'w-full rounded-xl border border-[#dce3dc] bg-white p-3 text-sm outline-none focus:border-brand-600 dark:border-[#313d48] dark:bg-[#1a2027]';

export function errorMessage(caught: unknown, fallback: string): string {
    const apiError = caught as ApiError;
    const firstFieldError = apiError.errors ? Object.values(apiError.errors)[0]?.[0] : undefined;

    return firstFieldError ?? apiError.message ?? fallback;
}

export function formValues(form: HTMLFormElement): Record<string, string> {
    return Object.fromEntries(Array.from(new FormData(form).entries()).filter(([, value]) => value !== '').map(([key, value]) => [key, String(value)]));
}
