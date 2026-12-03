import { useEffect, useState, type FormEvent } from 'react';
import { Bookmark, Clock3, LoaderCircle, Trash2 } from 'lucide-react';
import { Button } from '../components/ui/button';
import { Card } from '../components/ui/card';
import { Input } from '../components/ui/input';
import { request, type Workspace } from './planning-view';
import { Notice, PageHeader, errorMessage, formatMinutes, selectClass } from './scale-ui';

type Bucket = { key: string; label: string; total: number; completed: number; overdue: number };
type Report = { group_by: string; total: number; completed: number; overdue: number; buckets: Bucket[] };
type Filters = { project_ids?: number[]; assignee_id?: number; status?: string; priority?: string; due_from?: string; due_to?: string };
type SavedReport = { id: number; name: string; group_by: string; filters: Filters | null };
type Timesheet = { from: string; to: string; total_minutes: number; by_person: { user: { id: number; name: string }; minutes: number }[]; by_project: { project: { id: number; name: string }; minutes: number }[] };
type Option = { id: number; name: string };

const groups: [string, string][] = [['status', 'Status'], ['priority', 'Priority'], ['assignee', 'Assignee'], ['project', 'Project'], ['type', 'Task type']];

export function ReportingView({ workspace }: { workspace: Workspace }) {
    const [groupBy, setGroupBy] = useState('status');
    const [filters, setFilters] = useState<Filters>({});
    const [report, setReport] = useState<Report | null>(null);
    const [saved, setSaved] = useState<SavedReport[]>([]);
    const [projects, setProjects] = useState<Option[]>([]);
    const [members, setMembers] = useState<Option[]>([]);
    const [timesheet, setTimesheet] = useState<Timesheet | null>(null);
    const [message, setMessage] = useState('');
    const [error, setError] = useState('');

    async function run(nextGroupBy = groupBy, nextFilters = filters) {
        setError('');
        try {
            const { data } = await request<{ data: Report }>(`/api/v1/workspaces/${workspace.id}/reports/run`, { method: 'POST', body: JSON.stringify({ group_by: nextGroupBy, filters: nextFilters }) });
            setReport(data);
        } catch (caught) {
            setError(errorMessage(caught, 'Unable to run this report.'));
        }
    }

    async function loadSaved() {
        const { data } = await request<{ data: SavedReport[] }>(`/api/v1/workspaces/${workspace.id}/reports`);
        setSaved(data);
    }

    async function loadTimesheet(from?: string, to?: string) {
        const query = new URLSearchParams(Object.entries({ from, to }).filter(([, value]) => value) as [string, string][]);
        const { data } = await request<{ data: Timesheet }>(`/api/v1/workspaces/${workspace.id}/timesheet?${query}`);
        setTimesheet(data);
    }

    useEffect(() => {
        void run('status', {});
        void loadSaved();
        void loadTimesheet();
        request<{ data: Option[] }>(`/api/v1/workspaces/${workspace.id}/projects`).then(({ data }) => setProjects(data));
        request<{ data: Option[] }>(`/api/v1/workspaces/${workspace.id}/members`).then(({ data }) => setMembers(data));
    }, [workspace.id]);

    function update(nextGroupBy: string, nextFilters: Filters) {
        setGroupBy(nextGroupBy);
        setFilters(nextFilters);
        void run(nextGroupBy, nextFilters);
    }

    function setFilter<K extends keyof Filters>(key: K, value: Filters[K] | '') {
        const next = { ...filters };
        if (value === '' || value === undefined) delete next[key]; else next[key] = value as Filters[K];
        update(groupBy, next);
    }

    async function save(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const form = event.currentTarget;
        const name = String(new FormData(form).get('name') ?? '');
        await request(`/api/v1/workspaces/${workspace.id}/reports`, { method: 'POST', body: JSON.stringify({ name, group_by: groupBy, filters }) });
        form.reset();
        setMessage(`Saved “${name}”`);
        await loadSaved();
    }

    async function removeSaved(report: SavedReport) {
        await request(`/api/v1/reports/${report.id}`, { method: 'DELETE' });
        await loadSaved();
    }

    const max = Math.max(1, ...(report?.buckets.map((bucket) => bucket.total) ?? [1]));
    const maxMinutes = Math.max(1, ...(timesheet?.by_person.map((row) => row.minutes) ?? [1]));

    return <main className="min-h-[calc(100vh-4.25rem)] bg-[#f7f8f4] p-5 dark:bg-[#111512] sm:p-8"><div className="mx-auto grid max-w-6xl gap-6">
        <PageHeader eyebrow="Measure" title="Reporting" description="Slice the work you can see by status, priority, person or project, save the views you use often, and review where time went." />
        <Notice message={message} />
        <Notice message={error} error />
        <div className="grid gap-6 lg:grid-cols-[minmax(0,1fr)_280px]">
            <Card className="p-5">
                <div className="grid gap-3 sm:grid-cols-3 lg:grid-cols-6">
                    <label className="grid gap-1 text-xs font-semibold text-[#68736c]">Group by<select className={selectClass} value={groupBy} onChange={(event) => update(event.target.value, filters)}>{groups.map(([value, label]) => <option key={value} value={value}>{label}</option>)}</select></label>
                    <label className="grid gap-1 text-xs font-semibold text-[#68736c]">Project<select className={selectClass} value={filters.project_ids?.[0] ?? ''} onChange={(event) => setFilter('project_ids', event.target.value ? [Number(event.target.value)] : '')}><option value="">All projects</option>{projects.map((project) => <option key={project.id} value={project.id}>{project.name}</option>)}</select></label>
                    <label className="grid gap-1 text-xs font-semibold text-[#68736c]">Assignee<select className={selectClass} value={filters.assignee_id ?? ''} onChange={(event) => setFilter('assignee_id', event.target.value ? Number(event.target.value) : '')}><option value="">Anyone</option>{members.map((member) => <option key={member.id} value={member.id}>{member.name}</option>)}</select></label>
                    <label className="grid gap-1 text-xs font-semibold text-[#68736c]">Priority<select className={selectClass} value={filters.priority ?? ''} onChange={(event) => setFilter('priority', event.target.value)}><option value="">Any</option><option value="low">Low</option><option value="medium">Medium</option><option value="high">High</option><option value="urgent">Urgent</option></select></label>
                    <label className="grid gap-1 text-xs font-semibold text-[#68736c]">Due from<Input type="date" className="h-10" value={filters.due_from ?? ''} onChange={(event) => setFilter('due_from', event.target.value)} /></label>
                    <label className="grid gap-1 text-xs font-semibold text-[#68736c]">Due to<Input type="date" className="h-10" value={filters.due_to ?? ''} onChange={(event) => setFilter('due_to', event.target.value)} /></label>
                </div>
                {!report ? <div className="grid min-h-48 place-items-center"><LoaderCircle className="animate-spin text-brand-600" /></div> : <>
                    <div className="mt-6 grid grid-cols-3 gap-3"><Stat label="Tasks" value={report.total} /><Stat label="Completed" value={report.completed} /><Stat label="Overdue" value={report.overdue} danger={report.overdue > 0} /></div>
                    <div className="mt-6 grid gap-3">{report.buckets.map((bucket) => <div key={bucket.key} className="grid grid-cols-[120px_minmax(0,1fr)_48px] items-center gap-3 text-sm sm:grid-cols-[160px_minmax(0,1fr)_60px]"><span className="truncate font-medium" title={bucket.label}>{bucket.label}</span><div className="flex h-6 overflow-hidden rounded-md bg-[#eef1ea] dark:bg-[#222a25]" title={`${bucket.completed} completed, ${bucket.overdue} overdue, ${bucket.total} total`}><div className="bg-brand-600 dark:bg-brand-300" style={{ width: `${(bucket.completed / max) * 100}%` }} /><div className="bg-[#d86b5f]" style={{ width: `${(bucket.overdue / max) * 100}%` }} /><div className="bg-[#9db8a8] dark:bg-[#4b6656]" style={{ width: `${((bucket.total - bucket.completed - bucket.overdue) / max) * 100}%` }} /></div><span className="text-right font-semibold tabular-nums">{bucket.total}</span></div>)}{report.buckets.length === 0 && <p className="py-8 text-center text-sm text-[#68736c]">No tasks match these filters.</p>}</div>
                    <div className="mt-4 flex flex-wrap gap-4 text-xs text-[#68736c]"><Legend className="bg-brand-600 dark:bg-brand-300" label="Completed" /><Legend className="bg-[#d86b5f]" label="Overdue" /><Legend className="bg-[#9db8a8] dark:bg-[#4b6656]" label="Open" /></div>
                </>}
            </Card>
            <div className="grid content-start gap-6">
                <Card className="p-5"><h2 className="mb-3 flex items-center gap-2 font-bold"><Bookmark size={16} />Saved reports</h2><form className="mb-4 flex gap-2" onSubmit={save}><Input name="name" required placeholder="Name this view" className="h-9" /><Button type="submit" size="sm">Save</Button></form><div className="grid gap-1">{saved.map((item) => <div key={item.id} className="flex items-center gap-2 rounded-lg px-2 py-1.5 hover:bg-[#f1f3ee] dark:hover:bg-[#222a25]"><button className="min-w-0 flex-1 truncate text-left text-sm font-medium" onClick={() => update(item.group_by, item.filters ?? {})}>{item.name}</button><button aria-label={`Delete ${item.name}`} onClick={() => removeSaved(item)} className="text-[#8a958d] hover:text-[#b64545]"><Trash2 size={14} /></button></div>)}{saved.length === 0 && <p className="text-sm text-[#68736c]">Saved views appear here.</p>}</div></Card>
                <Card className="p-5"><h2 className="mb-1 flex items-center gap-2 font-bold"><Clock3 size={16} />Time tracked</h2>{timesheet && <><p className="mb-3 text-xs text-[#68736c]">{timesheet.from} to {timesheet.to}</p><div className="mb-4 grid grid-cols-2 gap-2"><Input type="date" defaultValue={timesheet.from} className="h-9 px-2 text-xs" onChange={(event) => loadTimesheet(event.target.value, timesheet.to)} /><Input type="date" defaultValue={timesheet.to} className="h-9 px-2 text-xs" onChange={(event) => loadTimesheet(timesheet.from, event.target.value)} /></div><strong className="text-2xl tracking-[-.04em]">{formatMinutes(timesheet.total_minutes)}</strong><div className="mt-4 grid gap-2">{timesheet.by_person.map((row) => <div key={row.user.id} className="grid gap-1 text-sm"><div className="flex justify-between"><span>{row.user.name}</span><span className="tabular-nums text-[#68736c]">{formatMinutes(row.minutes)}</span></div><div className="h-1.5 rounded-full bg-[#eef1ea] dark:bg-[#222a25]"><div className="h-full rounded-full bg-brand-600 dark:bg-brand-300" style={{ width: `${(row.minutes / maxMinutes) * 100}%` }} /></div></div>)}{timesheet.by_person.length === 0 && <p className="text-sm text-[#68736c]">No time logged in this range.</p>}</div>{timesheet.by_project.length > 0 && <div className="mt-4 border-t border-[#dce3dc] pt-3 dark:border-[#303a33]"><p className="mb-2 text-xs font-bold uppercase tracking-wide text-[#78827b]">By project</p>{timesheet.by_project.map((row) => <div key={row.project.id} className="flex justify-between py-0.5 text-sm"><span className="truncate">{row.project.name}</span><span className="tabular-nums text-[#68736c]">{formatMinutes(row.minutes)}</span></div>)}</div>}</>}</Card>
            </div>
        </div>
    </div></main>;
}

function Stat({ label, value, danger = false }: { label: string; value: number; danger?: boolean }) {
    return <div className="rounded-xl bg-[#f7f8f4] p-3 dark:bg-[#222a25]"><p className="text-xs text-[#68736c]">{label}</p><strong className={`text-2xl tracking-[-.04em] ${danger ? 'text-[#b64545]' : ''}`}>{value}</strong></div>;
}

function Legend({ className, label }: { className: string; label: string }) {
    return <span className="flex items-center gap-1.5"><span className={`size-2.5 rounded-sm ${className}`} />{label}</span>;
}
