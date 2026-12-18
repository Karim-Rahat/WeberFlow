import { Fragment, useCallback, useEffect, useState } from 'react';
import { ChevronDown, ChevronRight, CircleCheck, CircleStop, LoaderCircle, Play, RefreshCw, RotateCcw, Search, TriangleAlert } from 'lucide-react';
import { Button } from '../components/ui/button';
import { Card } from '../components/ui/card';
import { request } from './planning-view';

type ProjectResult = {
    gid: string;
    name: string;
    archived?: boolean;
    skipped: boolean;
    project?: 'new' | 'changed' | 'unchanged';
    sections_new?: number;
    tasks_new?: number;
    tasks_changed?: number;
    tasks_unchanged?: number;
    comments_new?: number;
    attachments_new?: number;
    attachments_unavailable?: number;
    dependencies_new?: number;
    new_tasks?: string[];
    changed_tasks?: string[];
};
type Run = {
    id: number;
    dry_run: boolean;
    status: 'queued' | 'running' | 'cancelling' | 'cancelled' | 'failed' | 'completed';
    percent: number;
    project_index: number;
    project_count: number;
    current_project: string | null;
    task_index: number;
    task_count: number;
    results: ProjectResult[];
    teams: { gid: string; name: string; status: 'new' | 'existing'; members_added: string[] }[];
    photos: string[];
    unmatched_people: Record<string, string>;
    error: string | null;
    started_by: string | null;
    started_at: string | null;
    finished_at: string | null;
};
type SyncState = { connected: boolean; skipped_projects: string[]; check: Run | null; import: Run | null; can_resume: boolean };
type ApiError = { message?: string };

const activeStatuses = ['queued', 'running', 'cancelling'];
const isActive = (run: Run | null) => run !== null && activeStatuses.includes(run.status);
const sum = (results: ProjectResult[], key: keyof ProjectResult) => results.reduce((total, result) => total + (result.skipped ? 0 : Number(result[key] ?? 0)), 0);
const muted = 'text-[#68736c] dark:text-[#9aa8b2]';

export function AsanaImportSettings({ workspace }: { workspace: { id: number; name: string; role: string } }) {
    const [state, setState] = useState<SyncState | null>(null);
    const [error, setError] = useState('');
    const [busy, setBusy] = useState(false);
    const canManage = workspace.role === 'owner' || workspace.role === 'admin';
    const base = `/api/v1/workspaces/${workspace.id}/asana-sync`;

    const load = useCallback(async () => {
        const { data } = await request<{ data: SyncState }>(base);
        setState(data);
    }, [base]);

    useEffect(() => {
        if (canManage) load().catch((caught: ApiError) => setError(caught.message ?? 'Could not load the Asana import.'));
    }, [canManage, load]);

    const running = isActive(state?.check ?? null) || isActive(state?.import ?? null);

    useEffect(() => {
        if (!running) return;
        const timer = window.setInterval(() => load().catch(() => undefined), 2000);
        return () => window.clearInterval(timer);
    }, [running, load]);

    async function act(url: string, body?: object, method = 'POST') {
        setBusy(true);
        setError('');
        try {
            const { data } = await request<{ data: SyncState }>(url, { method, body: body ? JSON.stringify(body) : undefined });
            setState(data);
        } catch (caught) {
            setError((caught as ApiError).message ?? 'Something went wrong.');
        } finally {
            setBusy(false);
        }
    }

    function toggleProject(gid: string, include: boolean) {
        if (!state) return;
        const skipped = include ? state.skipped_projects.filter((id) => id !== gid) : [...state.skipped_projects, gid];
        act(`${base}/skipped-projects`, { project_gids: skipped }, 'PUT');
    }

    if (!canManage) {
        return <Card className="p-5 sm:p-6"><h2 className="mb-1 text-lg font-bold">Asana import</h2><p className={`text-sm ${muted}`}>Only workspace owners and admins can import from Asana.</p></Card>;
    }

    const check = state?.check ?? null;
    const latestImport = state?.import ?? null;
    const activeRun = [latestImport, check].find(isActive) ?? null;

    return <div className="flex min-w-0 flex-col gap-5">
        <Card className="p-5 sm:p-6">
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div><h2 className="mb-1 text-lg font-bold">Asana import</h2><p className={`max-w-2xl text-sm ${muted}`}>Bring projects, tasks, comments and files from Asana into <strong>{workspace.name}</strong>. Tasks that already match Asana are left as they are, and a stopped import carries on from where it was.</p></div>
                {state && <span className={`inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold ${state.connected ? 'bg-brand-50 text-brand-700 dark:bg-brand-900 dark:text-brand-300' : 'bg-[#fbeaea] text-[#963939]'}`}>{state.connected ? <CircleCheck size={13} /> : <TriangleAlert size={13} />}{state.connected ? 'Asana connected' : 'Asana not connected'}</span>}
            </div>
            {state && !state.connected && <p className="mt-4 rounded-xl bg-[#fbf3e3] p-3 text-sm text-[#7a5410] dark:bg-[#3a2f17] dark:text-[#f0d79a]">Add a personal access token as <code>ASANA_ACCESS_TOKEN</code> in the server's <code>.env</code> file, then reload this page.</p>}
            {error && <p className="mt-4 rounded-xl bg-[#fbeaea] p-3 text-sm text-[#963939]">{error}</p>}
            {!state && !error && <p className={`mt-5 flex items-center gap-2 text-sm ${muted}`}><LoaderCircle size={15} className="animate-spin" /> Loading…</p>}
            {state && <div className="mt-5 flex flex-wrap gap-2">
                <Button variant="outline" disabled={busy || running || !state.connected} onClick={() => act(base, { dry_run: true })}><Search size={15} /> Check what's new</Button>
                {state.can_resume
                    ? <><Button disabled={busy || running || !state.connected} onClick={() => act(base, { dry_run: false })}><Play size={15} /> Continue import from {latestImport?.percent ?? 0}%</Button><Button variant="ghost" disabled={busy || running || !state.connected} onClick={() => act(base, { dry_run: false, restart: true })}><RotateCcw size={15} /> Start over</Button></>
                    : <Button disabled={busy || running || !state.connected} onClick={() => act(base, { dry_run: false })}><RefreshCw size={15} /> Import from Asana</Button>}
            </div>}
            {activeRun && <Progress run={activeRun} busy={busy} onStop={() => act(`${base}/${activeRun.id}/cancel`)} />}
            {latestImport && !isActive(latestImport) && <LastRun run={latestImport} />}
        </Card>
        {check && <CheckResults run={check} skipped={state?.skipped_projects ?? []} busy={busy || running} onToggle={toggleProject} />}
    </div>;
}

function Progress({ run, busy, onStop }: { run: Run; busy: boolean; onStop: () => void }) {
    const label = run.dry_run ? 'Checking Asana' : 'Importing';
    return <div className="mt-5 rounded-2xl border border-[#dce3dc] p-4 dark:border-[#313d48]" aria-live="polite">
        <div className="flex flex-wrap items-center justify-between gap-2">
            <p className="flex items-center gap-2 text-sm font-semibold"><LoaderCircle size={15} className="animate-spin text-brand-600" />{run.status === 'queued' ? `${label}: waiting for the queue worker…` : run.status === 'cancelling' ? 'Stopping after the current task…' : `${label}… ${run.percent}%`}</p>
            {run.status !== 'cancelling' && <Button size="sm" variant="outline" disabled={busy} onClick={onStop}><CircleStop size={14} /> Stop</Button>}
        </div>
        <div className="mt-3 h-2 overflow-hidden rounded-full bg-[#eef1ea] dark:bg-[#232b34]"><div className="h-full rounded-full bg-brand-600 transition-[width] duration-700 dark:bg-brand-300" style={{ width: `${run.percent}%` }} /></div>
        {run.project_count > 0 && <p className={`mt-2 text-xs ${muted}`}>Project {Math.min(run.project_index + 1, run.project_count)} of {run.project_count}{run.current_project ? ` · ${run.current_project}` : ''}{run.task_count > 0 ? ` · task ${run.task_index} of ${run.task_count}` : ''}</p>}
        {run.status === 'queued' && <p className={`mt-2 text-xs ${muted}`}>If this doesn't move, start the queue worker with <code>php artisan queue:work</code>.</p>}
    </div>;
}

function LastRun({ run }: { run: Run }) {
    const results = run.results;
    const when = run.finished_at ? new Date(run.finished_at).toLocaleString() : '';
    const tone = run.status === 'completed' ? 'bg-brand-50 text-brand-700 dark:bg-brand-900 dark:text-brand-300' : run.status === 'failed' ? 'bg-[#fbeaea] text-[#963939]' : 'bg-[#fbf3e3] text-[#7a5410] dark:bg-[#3a2f17] dark:text-[#f0d79a]';
    const headline = run.status === 'completed' ? `Last import finished ${when}` : run.status === 'failed' ? `Last import stopped with an error at ${run.percent}%` : `Last import was stopped at ${run.percent}%`;
    return <div className={`mt-5 rounded-2xl p-4 text-sm ${tone}`}>
        <p className="font-semibold">{headline}</p>
        <p className="mt-1 opacity-90">{sum(results, 'tasks_new')} tasks added, {sum(results, 'tasks_changed')} updated, {sum(results, 'comments_new')} comments and {sum(results, 'attachments_new')} files added, {run.teams.filter((team) => team.status === 'new').length} teams and {run.photos.length} profile photos brought over{run.started_by ? ` · started by ${run.started_by}` : ''}.</p>
        {run.error && <p className="mt-1 break-words opacity-90">{run.error}</p>}
    </div>;
}

function CheckResults({ run, skipped, busy, onToggle }: { run: Run; skipped: string[]; busy: boolean; onToggle: (gid: string, include: boolean) => void }) {
    const [open, setOpen] = useState<string | null>(null);
    const results = run.results;
    const totals = [
        ['New projects', results.filter((result) => !result.skipped && result.project === 'new').length],
        ['New tasks', sum(results, 'tasks_new')],
        ['Changed tasks', sum(results, 'tasks_changed')],
        ['New comments', sum(results, 'comments_new')],
        ['New files', sum(results, 'attachments_new')],
    ] as const;
    const pending = (result: ProjectResult) => (result.tasks_new ?? 0) + (result.tasks_changed ?? 0) + (result.comments_new ?? 0) + (result.attachments_new ?? 0) + (result.project === 'new' ? 1 : 0);
    const sorted = [...results].sort((a, b) => pending(b) - pending(a));
    const people = Object.entries(run.unmatched_people ?? {});

    return <Card className="p-5 sm:p-6">
        <div className="flex flex-wrap items-baseline justify-between gap-2"><h3 className="text-base font-bold">What's not in WeberFlow yet</h3><p className={`text-xs ${muted}`}>{isActive(run) ? `Checking… ${run.percent}%` : run.status === 'completed' ? `Checked ${run.finished_at ? new Date(run.finished_at).toLocaleString() : ''}` : `Check ${run.status} at ${run.percent}%`}</p></div>
        <div className="mt-4 grid grid-cols-2 gap-2 sm:grid-cols-5">{totals.map(([label, value]) => <div key={label} className="rounded-xl bg-[#f7f8f4] p-3 dark:bg-[#232b34]"><p className="text-xl font-semibold tabular-nums">{value}</p><p className={`text-xs ${muted}`}>{label}</p></div>)}</div>
        {sorted.length > 0 && <div className="mt-5 overflow-x-auto"><table className="w-full min-w-[620px] text-sm">
            <thead><tr className={`border-b border-[#dce3dc] text-left text-xs ${muted} dark:border-[#313d48]`}><th className="w-16 py-2 font-semibold">Import</th><th className="py-2 font-semibold">Project</th><th className="whitespace-nowrap py-2 pl-4 text-right font-semibold">New tasks</th><th className="py-2 pl-4 text-right font-semibold">Changed</th><th className="py-2 pl-4 text-right font-semibold">Comments</th><th className="py-2 pl-4 text-right font-semibold">Files</th></tr></thead>
            <tbody>{sorted.map((result) => {
                const included = !skipped.includes(result.gid);
                const titles = [...(result.new_tasks ?? []).map((title) => `New: ${title}`), ...(result.changed_tasks ?? []).map((title) => `Changed: ${title}`)];
                return <Fragment key={result.gid}>
                    <tr className="border-b border-[#eef1ea] dark:border-[#262f38]">
                        <td className="py-2"><input type="checkbox" aria-label={`Import ${result.name}`} checked={included} disabled={busy} onChange={(event) => onToggle(result.gid, event.target.checked)} className="size-4 accent-[#245b45]" /></td>
                        <td className="py-2"><button type="button" disabled={titles.length === 0} onClick={() => setOpen(open === result.gid ? null : result.gid)} className="flex items-center gap-1 text-left font-medium disabled:cursor-default">{titles.length > 0 ? (open === result.gid ? <ChevronDown size={14} /> : <ChevronRight size={14} />) : <span className="w-3.5" />}<span className={included ? '' : 'line-through opacity-60'}>{result.name}</span>{result.project === 'new' && !result.skipped && <span className="ml-1 rounded-full bg-brand-50 px-2 text-[11px] text-brand-700 dark:bg-brand-900 dark:text-brand-300">new</span>}{result.archived && <span className={`ml-1 text-[11px] ${muted}`}>archived</span>}</button></td>
                        {result.skipped ? <td colSpan={4} className={`py-2 text-right text-xs ${muted}`}>Skipped</td> : <><td className="py-2 pl-4 text-right tabular-nums">{result.tasks_new}</td><td className="py-2 pl-4 text-right tabular-nums">{result.tasks_changed}</td><td className="py-2 pl-4 text-right tabular-nums">{result.comments_new}</td><td className="py-2 pl-4 text-right tabular-nums">{result.attachments_new}</td></>}
                    </tr>
                    {open === result.gid && <tr><td /><td colSpan={5} className={`pb-3 text-xs ${muted}`}><ul className="grid gap-1">{titles.map((title, index) => <li key={index}>{title}</li>)}</ul>{titles.length >= 25 && <p className="mt-1 italic">Showing the first ones only.</p>}</td></tr>}
                </Fragment>;
            })}</tbody>
        </table></div>}
        {(run.teams.length > 0 || run.photos.length > 0) && <div className="mt-5 grid gap-3 sm:grid-cols-2">
            {run.teams.length > 0 && <div className="rounded-xl bg-[#f7f8f4] p-3 text-sm dark:bg-[#232b34]"><p className="font-semibold">Teams</p><ul className="mt-2 grid gap-1.5">{run.teams.map((team) => <li key={team.gid}><strong>{team.name}</strong>{team.status === 'new' && <span className="ml-1 rounded-full bg-brand-50 px-2 text-[11px] text-brand-700 dark:bg-brand-900 dark:text-brand-300">new</span>}<span className={`block text-xs ${muted}`}>{team.members_added.length > 0 ? `Adds ${team.members_added.join(', ')}` : 'Members already match'}</span></li>)}</ul></div>}
            {run.photos.length > 0 && <div className="rounded-xl bg-[#f7f8f4] p-3 text-sm dark:bg-[#232b34]"><p className="font-semibold">Profile photos to bring over</p><p className={`mt-2 text-xs ${muted}`}>{run.photos.join(', ')}</p></div>}
        </div>}
        {people.length > 0 && <div className="mt-5 rounded-xl bg-[#fbf3e3] p-3 text-sm text-[#7a5410] dark:bg-[#3a2f17] dark:text-[#f0d79a]"><p className="font-semibold">People in Asana without a WeberFlow account</p><p className="mt-1 opacity-90">Their tasks come in unassigned. Invite them on the People page first to keep their work assigned.</p><p className="mt-2">{people.map(([name, email]) => `${name} (${email})`).join(', ')}</p></div>}
    </Card>;
}
