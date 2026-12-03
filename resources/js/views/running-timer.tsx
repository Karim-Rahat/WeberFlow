import { useEffect, useState } from 'react';
import { Square, Timer } from 'lucide-react';
import { request } from './planning-view';

type RunningEntry = { id: number; started_at: string; task: { id: number; title: string; project_id: number } } | null;

/**
 * Header pill for the person's running timer. Other screens announce timer
 * changes with a "weberflow:timer" window event so the pill updates at once.
 */
export function RunningTimer() {
    const [entry, setEntry] = useState<RunningEntry>(null);
    const [now, setNow] = useState(() => Date.now());

    async function load() {
        const { data } = await request<{ data: RunningEntry }>('/api/v1/timer');
        setEntry(data);
    }

    useEffect(() => {
        void load();
        const reload = () => void load();
        window.addEventListener('weberflow:timer', reload);

        return () => window.removeEventListener('weberflow:timer', reload);
    }, []);

    useEffect(() => {
        if (!entry) return;
        const interval = window.setInterval(() => setNow(Date.now()), 1000);

        return () => window.clearInterval(interval);
    }, [entry]);

    async function stop() {
        await request('/api/v1/timer', { method: 'DELETE' });
        setEntry(null);
        window.dispatchEvent(new Event('weberflow:timer'));
    }

    if (!entry) {
        return null;
    }

    const seconds = Math.max(0, Math.floor((now - new Date(entry.started_at).getTime()) / 1000));
    const clock = `${Math.floor(seconds / 3600)}:${String(Math.floor((seconds % 3600) / 60)).padStart(2, '0')}:${String(seconds % 60).padStart(2, '0')}`;

    return <div className="hidden items-center gap-2 rounded-full border border-[#dce3dc] bg-[#f7f8f4] py-1 pl-3 pr-1 text-xs dark:border-[#303a33] dark:bg-[#222a25] md:flex">
        <Timer size={14} className="text-brand-600 dark:text-brand-300" />
        <span className="max-w-40 truncate font-semibold">{entry.task.title}</span>
        <span className="tabular-nums text-[#68736c] dark:text-[#a8b1ab]">{clock}</span>
        <button aria-label="Stop timer" onClick={stop} className="grid size-6 place-items-center rounded-full bg-[#b64545] text-white"><Square size={10} fill="currentColor" /></button>
    </div>;
}
