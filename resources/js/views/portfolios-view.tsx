import { useEffect, useState, type FormEvent } from 'react';
import { useEcho } from '@laravel/echo-react';
import { ArrowLeft, Briefcase, LoaderCircle, Plus, Trash2 } from 'lucide-react';
import { Button } from '../components/ui/button';
import { Card } from '../components/ui/card';
import { Input } from '../components/ui/input';
import { useRouteSegment } from '../lib/routes';
import { request, type Workspace } from './planning-view';
import { EmptyState, Notice, PageHeader, ProgressBar, StatusPill, errorMessage, formValues, selectClass, statusOptions, textareaClass, type PersonRef, type StatusUpdate } from './scale-ui';

type PortfolioProject = { id: number; name: string; status: string; due_date: string | null; progress: number; tasks_count: number; overdue_count: number };
type Portfolio = {
    id: number;
    name: string;
    description: string | null;
    color: string;
    owner: PersonRef;
    can_edit: boolean;
    progress: number;
    latest_status: { status: string; title: string; created_at: string } | null;
    status_updates: StatusUpdate[];
    projects: PortfolioProject[];
};

const colors: Record<string, string> = { green: 'bg-[#2f7a57]', blue: 'bg-[#4573d2]', purple: 'bg-[#8d5bc8]', orange: 'bg-[#e07b39]', red: 'bg-[#c94a4a]', gray: 'bg-[#6d6e6f]' };

export function PortfoliosView({ workspace, onOpenProject }: { workspace: Workspace; onOpenProject: (projectId: number) => void }) {
    const [portfolios, setPortfolios] = useState<Portfolio[] | null>(null);
    const [projects, setProjects] = useState<{ id: number; name: string }[]>([]);
    const [selectedSegment, setSelectedSegment] = useRouteSegment(0);
    const selectedId = Number(selectedSegment) || null;
    const setSelectedId = (id: number | null) => setSelectedSegment(id);
    const [detail, setDetail] = useState<Portfolio | null>(null);
    const [creating, setCreating] = useState(false);
    const [message, setMessage] = useState('');
    const [error, setError] = useState('');

    async function load() {
        const { data } = await request<{ data: Portfolio[] }>(`/api/v1/workspaces/${workspace.id}/portfolios`);
        setPortfolios(data);
    }

    async function loadDetail(id: number) {
        const { data } = await request<{ data: Portfolio }>(`/api/v1/portfolios/${id}`);
        setDetail(data);
    }

    useEffect(() => {
        void load();
        request<{ data: { id: number; name: string }[] }>(`/api/v1/workspaces/${workspace.id}/projects`).then(({ data }) => setProjects(data));
    }, [workspace.id]);

    useEffect(() => {
        setDetail(null);
        if (selectedId) void loadDetail(selectedId);
    }, [selectedId]);

    useEcho<{ subject: string }>(`workspace.${workspace.id}`, ['.workspace.updated', '.task.changed'], () => {
        void load();
        if (selectedId) void loadDetail(selectedId);
    }, [workspace.id, selectedId]);

    async function create(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        setError('');
        const form = event.currentTarget;
        try {
            await request(`/api/v1/workspaces/${workspace.id}/portfolios`, { method: 'POST', body: JSON.stringify({ ...formValues(form), project_ids: new FormData(form).getAll('project_ids').map(Number) }) });
            form.reset();
            setCreating(false);
            setMessage('Portfolio created');
            await load();
        } catch (caught) {
            setError(errorMessage(caught, 'Unable to create this portfolio.'));
        }
    }

    async function save(fields: Record<string, unknown>) {
        if (!detail) return;
        await request(`/api/v1/portfolios/${detail.id}`, { method: 'PATCH', body: JSON.stringify(fields) });
        await loadDetail(detail.id);
        await load();
    }

    async function remove() {
        if (!detail || !window.confirm(`Delete the portfolio “${detail.name}”? Its projects are kept.`)) return;
        await request(`/api/v1/portfolios/${detail.id}`, { method: 'DELETE' });
        setSelectedId(null);
        await load();
    }

    async function postUpdate(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (!detail) return;
        const form = event.currentTarget;
        await request(`/api/v1/portfolios/${detail.id}/status-updates`, { method: 'POST', body: JSON.stringify(formValues(form)) });
        form.reset();
        await loadDetail(detail.id);
        await load();
    }

    if (selectedId) {
        const linked = new Set(detail?.projects.map((project) => project.id) ?? []);

        return <main className="min-h-[calc(100vh-4.25rem)] bg-[#f7f8f4] p-5 dark:bg-[#111512] sm:p-8"><div className="mx-auto grid max-w-6xl gap-6">
            <button className="flex w-fit items-center gap-2 text-sm font-semibold text-brand-600 dark:text-brand-300" onClick={() => setSelectedId(null)}><ArrowLeft size={16} />All portfolios</button>
            {!detail ? <div className="grid min-h-48 place-items-center"><LoaderCircle className="animate-spin text-brand-600" /></div> : <>
                <div className="flex flex-wrap items-start justify-between gap-4"><div className="flex items-center gap-3"><span className={`grid size-11 place-items-center rounded-xl text-white ${colors[detail.color] ?? colors.green}`}><Briefcase size={20} /></span><div><h1 className="text-3xl font-semibold tracking-[-.04em]">{detail.name}</h1><p className="text-sm text-[#68736c] dark:text-[#a8b1ab]">Owned by {detail.owner.name} · {detail.projects.length} projects</p></div></div>{detail.can_edit && <Button variant="ghost" onClick={remove}><Trash2 size={16} />Delete</Button>}</div>
                <div className="grid gap-4 md:grid-cols-3"><Card className="p-5"><p className="text-sm text-[#68736c]">Overall progress</p><div className="mt-3"><ProgressBar value={detail.progress} /></div></Card><Card className="p-5"><p className="text-sm text-[#68736c]">Latest status</p><div className="mt-3"><StatusPill status={detail.latest_status?.status} /></div></Card><Card className="p-5"><p className="text-sm text-[#68736c]">Overdue tasks</p><strong className="mt-2 block text-3xl tracking-[-.04em]">{detail.projects.reduce((sum, project) => sum + project.overdue_count, 0)}</strong></Card></div>
                <Card className="overflow-x-auto"><table className="w-full min-w-[720px] text-sm"><thead><tr className="border-b border-[#dce3dc] text-left text-xs font-bold uppercase tracking-wide text-[#78827b] dark:border-[#303a33]"><th className="px-5 py-3">Project</th><th className="px-3 py-3">Status</th><th className="w-48 px-3 py-3">Progress</th><th className="px-3 py-3">Tasks</th><th className="px-3 py-3">Overdue</th><th className="px-3 py-3">Due</th>{detail.can_edit && <th />}</tr></thead><tbody>{detail.projects.map((project) => <tr key={project.id} className="border-b border-[#e5e9e3] last:border-0 dark:border-[#303a33]"><td className="px-5 py-3"><button className="font-semibold hover:underline" onClick={() => onOpenProject(project.id)}>{project.name}</button></td><td className="px-3 py-3"><StatusPill status={project.status} /></td><td className="px-3 py-3"><ProgressBar value={project.progress} /></td><td className="px-3 py-3 tabular-nums">{project.tasks_count}</td><td className={`px-3 py-3 tabular-nums ${project.overdue_count ? 'font-semibold text-[#b64545]' : ''}`}>{project.overdue_count}</td><td className="px-3 py-3 text-[#68736c]">{project.due_date ?? '—'}</td>{detail.can_edit && <td className="px-3 py-3 text-right"><button className="text-xs text-[#b64545]" onClick={() => save({ project_ids: [...linked].filter((id) => id !== project.id) })}>Remove</button></td>}</tr>)}</tbody></table>
                    {detail.can_edit && <div className="border-t border-[#dce3dc] p-4 dark:border-[#303a33]"><select className={`${selectClass} max-w-sm`} value="" onChange={(event) => { if (event.target.value) void save({ project_ids: [...linked, Number(event.target.value)] }); }}><option value="">Add a project…</option>{projects.filter((project) => !linked.has(project.id)).map((project) => <option key={project.id} value={project.id}>{project.name}</option>)}</select></div>}
                </Card>
                <Card className="p-5"><h2 className="mb-4 font-bold">Status updates</h2>{detail.can_edit && <form className="mb-5 grid gap-2" onSubmit={postUpdate}><div className="grid gap-2 sm:grid-cols-[160px_1fr]"><select name="status" className={selectClass}>{statusOptions.map(([value, label]) => <option key={value} value={value}>{label}</option>)}</select><Input name="title" required placeholder="This week across the portfolio" /></div><textarea name="body" rows={3} className={textareaClass} placeholder="Highlights, risks and next steps" /><Button type="submit" size="sm" className="justify-self-end">Post update</Button></form>}<div className="grid gap-3">{detail.status_updates.map((update) => <article key={update.id} className="rounded-xl bg-[#f7f8f4] p-4 dark:bg-[#222a25]"><div className="flex items-center justify-between gap-2"><strong className="text-sm">{update.title}</strong><StatusPill status={update.status} /></div>{update.body && <p className="mt-2 whitespace-pre-wrap text-sm">{update.body}</p>}<p className="mt-2 text-xs text-[#78827b]">{update.author.name} · {new Date(update.created_at).toLocaleString()}</p></article>)}{detail.status_updates.length === 0 && <p className="text-sm text-[#68736c]">No updates yet.</p>}</div></Card>
            </>}
        </div></main>;
    }

    return <main className="min-h-[calc(100vh-4.25rem)] bg-[#f7f8f4] p-5 dark:bg-[#111512] sm:p-8"><div className="mx-auto grid max-w-6xl gap-6">
        <PageHeader eyebrow="Strategy" title="Portfolios" description="Group related projects to watch their status, progress and overdue work in one place." action={workspace.role !== 'guest' && <Button onClick={() => setCreating(!creating)}><Plus size={16} />New portfolio</Button>} />
        <Notice message={message} />
        <Notice message={error} error />
        {creating && <Card className="p-5"><form className="grid gap-4" onSubmit={create}><div className="grid gap-4 md:grid-cols-[2fr_1fr]"><label className="grid gap-1.5 text-sm font-medium">Name<Input name="name" required placeholder="Product launches" /></label><label className="grid gap-1.5 text-sm font-medium">Color<select name="color" className={selectClass}>{Object.keys(colors).map((color) => <option key={color} value={color}>{color[0].toUpperCase() + color.slice(1)}</option>)}</select></label></div><label className="grid gap-1.5 text-sm font-medium">Description<textarea name="description" rows={2} className={textareaClass} /></label>{projects.length > 0 && <fieldset><legend className="mb-2 text-sm font-medium">Projects</legend><div className="flex flex-wrap gap-2">{projects.map((project) => <label key={project.id} className="flex items-center gap-2 rounded-full border border-[#dce3dc] px-3 py-1.5 text-sm dark:border-[#303a33]"><input type="checkbox" name="project_ids" value={project.id} className="accent-[#245b45]" />{project.name}</label>)}</div></fieldset>}<div className="flex justify-end gap-2"><Button type="button" variant="ghost" onClick={() => setCreating(false)}>Cancel</Button><Button type="submit">Create portfolio</Button></div></form></Card>}
        {portfolios === null ? <div className="grid min-h-48 place-items-center"><LoaderCircle className="animate-spin text-brand-600" /></div> : portfolios.length === 0 ? <EmptyState icon={<Briefcase size={30} />} title="No portfolios yet" description="Create a portfolio to track a set of projects together." /> : <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">{portfolios.map((portfolio) => <button key={portfolio.id} onClick={() => setSelectedId(portfolio.id)} className="text-left"><Card className="grid h-full gap-4 p-5 transition hover:-translate-y-0.5 hover:shadow-md"><div className="flex items-center justify-between"><span className={`grid size-10 place-items-center rounded-xl text-white ${colors[portfolio.color] ?? colors.green}`}><Briefcase size={18} /></span><StatusPill status={portfolio.latest_status?.status} /></div><div><h2 className="font-bold">{portfolio.name}</h2><p className="mt-1 line-clamp-2 text-sm text-[#68736c] dark:text-[#a8b1ab]">{portfolio.description ?? `${portfolio.projects.length} projects`}</p></div><ProgressBar value={portfolio.progress} /><p className="text-xs text-[#78827b]">{portfolio.projects.length} projects · {portfolio.owner.name}</p></Card></button>)}</div>}
    </div></main>;
}
