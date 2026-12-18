import { useEffect, useMemo, useState, type FormEvent } from 'react';
import { useEcho } from '@laravel/echo-react';
import { ChevronRight, LoaderCircle, Plus, Target, Trash2, X } from 'lucide-react';
import { Button } from '../components/ui/button';
import { Card } from '../components/ui/card';
import { Input } from '../components/ui/input';
import { useRouteSegment } from '../lib/routes';
import { request, type Workspace } from './planning-view';
import { Avatar, EmptyState, Notice, PageHeader, ProgressBar, StatusPill, errorMessage, formValues, selectClass, statusOptions, textareaClass, type PersonRef, type StatusUpdate } from './scale-ui';

type Goal = {
    id: number;
    title: string;
    description: string | null;
    period: string | null;
    due_date: string | null;
    parent_id: number | null;
    owner: PersonRef;
    team: PersonRef | null;
    metric: 'projects' | 'subgoals' | 'number' | 'percent' | 'currency';
    start_value: number;
    target_value: number;
    current_value: number;
    status: string;
    progress: number;
    can_edit: boolean;
    latest_status: { status: string; title: string; created_at: string } | null;
    projects: { id: number; name: string; progress: number }[];
};
type Option = { id: number; name: string };

const metricLabels: Record<Goal['metric'], string> = { projects: 'Supporting projects', subgoals: 'Sub-goals', number: 'Number', percent: 'Percentage', currency: 'Currency' };

export function GoalsView({ workspace }: { workspace: Workspace }) {
    const [goals, setGoals] = useState<Goal[] | null>(null);
    const [projects, setProjects] = useState<Option[]>([]);
    const [teams, setTeams] = useState<Option[]>([]);
    const [members, setMembers] = useState<Option[]>([]);
    const [creating, setCreating] = useState(false);
    const [selectedSegment, setSelectedSegment] = useRouteSegment(0);
    const selectedId = Number(selectedSegment) || null;
    const setSelectedId = (id: number | null) => setSelectedSegment(id);
    const [message, setMessage] = useState('');
    const [error, setError] = useState('');
    const canCreate = workspace.role !== 'guest';

    async function load() {
        const { data } = await request<{ data: Goal[] }>(`/api/v1/workspaces/${workspace.id}/goals`);
        setGoals(data);
    }

    useEffect(() => {
        void load();
        request<{ data: Option[] }>(`/api/v1/workspaces/${workspace.id}/projects`).then(({ data }) => setProjects(data));
        request<{ data: Option[] }>(`/api/v1/workspaces/${workspace.id}/teams`).then(({ data }) => setTeams(data));
        request<{ data: Option[] }>(`/api/v1/workspaces/${workspace.id}/members`).then(({ data }) => setMembers(data));
    }, [workspace.id]);

    useEcho<{ subject: string }>(`workspace.${workspace.id}`, '.workspace.updated', (event) => {
        if (event.subject === 'goals' || event.subject === 'projects') void load();
    }, [workspace.id]);

    async function createGoal(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        setError('');
        const form = event.currentTarget;
        const values = formValues(form);
        const projectIds = new FormData(form).getAll('project_ids').map(Number);

        try {
            await request(`/api/v1/workspaces/${workspace.id}/goals`, { method: 'POST', body: JSON.stringify({ ...values, project_ids: projectIds }) });
            form.reset();
            setCreating(false);
            setMessage('Goal created');
            await load();
        } catch (caught) {
            setError(errorMessage(caught, 'Unable to create this goal.'));
        }
    }

    const tree = useMemo(() => {
        const all = goals ?? [];
        const ids = new Set(all.map((goal) => goal.id));
        return { roots: all.filter((goal) => !goal.parent_id || !ids.has(goal.parent_id)), childrenOf: (id: number) => all.filter((goal) => goal.parent_id === id) };
    }, [goals]);

    const selected = goals?.find((goal) => goal.id === selectedId) ?? null;

    return <main className="min-h-[calc(100vh-4.25rem)] bg-[#f7f8f4] p-5 dark:bg-[#13171c] sm:p-8">
        <div className="mx-auto grid max-w-6xl gap-6">
            <PageHeader eyebrow="Strategy" title="Goals" description="Connect day-to-day projects to the outcomes your team is working toward. Progress updates itself from supporting projects, sub-goals or a tracked number." action={canCreate && <Button onClick={() => setCreating(!creating)}><Plus size={16} />New goal</Button>} />
            <Notice message={message} />
            <Notice message={error} error />
            {creating && <Card className="p-5"><form className="grid gap-4" onSubmit={createGoal}>
                <div className="grid gap-4 md:grid-cols-[2fr_1fr_1fr]"><label className="grid gap-1.5 text-sm font-medium">Goal title<Input name="title" required placeholder="Grow active customers by 20%" /></label><label className="grid gap-1.5 text-sm font-medium">Time period<Input name="period" placeholder="Q1 2027" /></label><label className="grid gap-1.5 text-sm font-medium">Due date<Input name="due_date" type="date" /></label></div>
                <div className="grid gap-4 md:grid-cols-4"><label className="grid gap-1.5 text-sm font-medium">Owner<select name="owner_id" className={selectClass} defaultValue=""><option value="">Me</option>{members.map((member) => <option key={member.id} value={member.id}>{member.name}</option>)}</select></label><label className="grid gap-1.5 text-sm font-medium">Team<select name="team_id" className={selectClass} defaultValue=""><option value="">No team</option>{teams.map((team) => <option key={team.id} value={team.id}>{team.name}</option>)}</select></label><label className="grid gap-1.5 text-sm font-medium">Parent goal<select name="parent_id" className={selectClass} defaultValue=""><option value="">None (top level)</option>{(goals ?? []).map((goal) => <option key={goal.id} value={goal.id}>{goal.title}</option>)}</select></label><label className="grid gap-1.5 text-sm font-medium">Measure progress by<select name="metric" className={selectClass} defaultValue="projects">{Object.entries(metricLabels).map(([value, label]) => <option key={value} value={value}>{label}</option>)}</select></label></div>
                <div className="grid gap-4 md:grid-cols-3"><label className="grid gap-1.5 text-sm font-medium">Start value<Input name="start_value" type="number" step="any" placeholder="0" /></label><label className="grid gap-1.5 text-sm font-medium">Target value<Input name="target_value" type="number" step="any" placeholder="100" /></label><label className="grid gap-1.5 text-sm font-medium">Current value<Input name="current_value" type="number" step="any" placeholder="0" /></label></div>
                {projects.length > 0 && <fieldset className="grid gap-2"><legend className="mb-1 text-sm font-medium">Supporting projects</legend><div className="flex flex-wrap gap-2">{projects.map((project) => <label key={project.id} className="flex items-center gap-2 rounded-full border border-[#dce3dc] px-3 py-1.5 text-sm dark:border-[#313d48]"><input type="checkbox" name="project_ids" value={project.id} className="accent-[#245b45]" />{project.name}</label>)}</div></fieldset>}
                <label className="grid gap-1.5 text-sm font-medium">Description<textarea name="description" rows={3} className={textareaClass} placeholder="Why this goal matters and how it will be measured" /></label>
                <div className="flex justify-end gap-2"><Button type="button" variant="ghost" onClick={() => setCreating(false)}>Cancel</Button><Button type="submit">Create goal</Button></div>
            </form></Card>}
            {goals === null ? <div className="grid min-h-48 place-items-center"><LoaderCircle className="animate-spin text-brand-600" /></div> : goals.length === 0 ? <EmptyState icon={<Target size={30} />} title="No goals yet" description="Create a company or team goal, then link the projects that move it forward." /> : <Card className="overflow-hidden">
                <div className="hidden grid-cols-[minmax(0,1fr)_170px_120px_120px] gap-4 border-b border-[#dce3dc] px-5 py-3 text-xs font-bold uppercase tracking-wide text-[#78827b] dark:border-[#313d48] md:grid"><span>Goal</span><span>Progress</span><span>Status</span><span>Owner</span></div>
                {tree.roots.map((goal) => <GoalRow key={goal.id} goal={goal} depth={0} childrenOf={tree.childrenOf} onOpen={setSelectedId} />)}
            </Card>}
        </div>
        {selected && <GoalDrawer goal={selected} projects={projects} onClose={() => setSelectedId(null)} onChanged={load} />}
    </main>;
}

function GoalRow({ goal, depth, childrenOf, onOpen }: { goal: Goal; depth: number; childrenOf: (id: number) => Goal[]; onOpen: (id: number) => void }) {
    const children = childrenOf(goal.id);
    const [open, setOpen] = useState(true);

    return <>
        <div className="grid items-center gap-4 border-b border-[#e5e9e3] px-5 py-3.5 last:border-0 hover:bg-[#f8f9f6] dark:border-[#313d48] dark:hover:bg-[#1e252d] md:grid-cols-[minmax(0,1fr)_170px_120px_120px]">
            <div className="flex min-w-0 items-center gap-2" style={{ paddingLeft: depth * 22 }}>
                {children.length > 0 ? <button aria-label={open ? 'Collapse' : 'Expand'} onClick={() => setOpen(!open)}><ChevronRight size={15} className={`transition ${open ? 'rotate-90' : ''}`} /></button> : <span className="w-[15px]" />}
                <Target size={16} className="shrink-0 text-brand-600 dark:text-brand-300" />
                <button className="min-w-0 text-left" onClick={() => onOpen(goal.id)}><strong className="block truncate text-sm">{goal.title}</strong><small className="text-[#78827b]">{[goal.period, goal.team?.name, metricLabels[goal.metric]].filter(Boolean).join(' · ')}</small></button>
            </div>
            <ProgressBar value={goal.progress} />
            <span><StatusPill status={goal.status} /></span>
            <span className="flex items-center gap-2 text-sm"><Avatar name={goal.owner.name} size="sm" /><span className="truncate">{goal.owner.name.split(' ')[0]}</span></span>
        </div>
        {open && children.map((child) => <GoalRow key={child.id} goal={child} depth={depth + 1} childrenOf={childrenOf} onOpen={onOpen} />)}
    </>;
}

function GoalDrawer({ goal, projects, onClose, onChanged }: { goal: Goal; projects: Option[]; onClose: () => void; onChanged: () => Promise<void> }) {
    const [updates, setUpdates] = useState<StatusUpdate[]>([]);
    const [error, setError] = useState('');

    async function loadUpdates() {
        const { data } = await request<{ data: StatusUpdate[] }>(`/api/v1/goals/${goal.id}/status-updates`);
        setUpdates(data);
    }

    useEffect(() => {
        void loadUpdates();
        const closeOnEscape = (event: KeyboardEvent) => {
            if (event.key === 'Escape') onClose();
        };
        document.addEventListener('keydown', closeOnEscape);

        return () => document.removeEventListener('keydown', closeOnEscape);
    }, [goal.id]);

    async function save(fields: Record<string, unknown>) {
        setError('');
        try {
            await request(`/api/v1/goals/${goal.id}`, { method: 'PATCH', body: JSON.stringify(fields) });
            await onChanged();
        } catch (caught) {
            setError(errorMessage(caught, 'Unable to save the goal.'));
        }
    }

    async function postUpdate(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const form = event.currentTarget;
        try {
            await request(`/api/v1/goals/${goal.id}/status-updates`, { method: 'POST', body: JSON.stringify(formValues(form)) });
            form.reset();
            await loadUpdates();
            await onChanged();
        } catch (caught) {
            setError(errorMessage(caught, 'Unable to post the update.'));
        }
    }

    async function remove() {
        if (!window.confirm(`Delete the goal “${goal.title}”?`)) return;
        await request(`/api/v1/goals/${goal.id}`, { method: 'DELETE' });
        await onChanged();
        onClose();
    }

    const linked = new Set(goal.projects.map((project) => project.id));
    const numeric = goal.metric === 'number' || goal.metric === 'percent' || goal.metric === 'currency';

    return <div className="drawer-backdrop-enter fixed inset-0 z-50 flex justify-end bg-black/30" onMouseDown={(event) => { if (event.currentTarget === event.target) onClose(); }}>
        <aside className="drawer-panel-enter flex h-full w-full max-w-[640px] flex-col overflow-y-auto bg-white shadow-2xl dark:bg-[#1a2027]">
            <header className="flex items-center justify-between border-b border-[#dce3dc] px-6 py-4 dark:border-[#313d48]"><span className="flex items-center gap-2 text-sm font-semibold text-brand-600 dark:text-brand-300"><Target size={16} />Goal</span><div className="flex gap-1">{goal.can_edit && <Button size="icon" variant="ghost" aria-label="Delete goal" onClick={remove}><Trash2 size={16} /></Button>}<Button size="icon" variant="ghost" aria-label="Close goal" onClick={onClose}><X size={18} /></Button></div></header>
            <div className="grid gap-6 p-6">
                <Notice message={error} error />
                <input key={goal.title} defaultValue={goal.title} disabled={!goal.can_edit} onBlur={(event) => { if (event.target.value.trim() && event.target.value !== goal.title) void save({ title: event.target.value.trim() }); }} className="bg-transparent text-2xl font-semibold outline-none" aria-label="Goal title" />
                <div className="grid gap-3 rounded-2xl bg-[#f7f8f4] p-4 dark:bg-[#232b34]"><div className="flex items-center justify-between"><span className="text-sm font-semibold">Progress</span><StatusPill status={goal.status} /></div><ProgressBar value={goal.progress} /><p className="text-xs text-[#68736c] dark:text-[#9aa8b2]">Measured by {metricLabels[goal.metric].toLowerCase()}{numeric ? `: ${goal.current_value} of ${goal.target_value} (from ${goal.start_value})` : ''}.</p>
                    {numeric && goal.can_edit && <label className="flex items-center gap-3 text-sm">Current value<Input key={goal.current_value} type="number" step="any" defaultValue={goal.current_value} onBlur={(event) => { if (Number(event.target.value) !== goal.current_value) void save({ current_value: Number(event.target.value) }); }} className="h-9 w-32" /></label>}
                </div>
                {goal.description && <p className="whitespace-pre-wrap text-sm leading-6 text-[#4f5a53] dark:text-[#bcc6cd]">{goal.description}</p>}
                {goal.metric === 'projects' && <section><h3 className="mb-3 text-sm font-semibold">Supporting projects</h3><div className="grid gap-3">{goal.projects.map((project) => <div key={project.id} className="grid gap-1.5"><div className="flex items-center justify-between text-sm"><span>{project.name}</span>{goal.can_edit && <button className="text-xs text-[#b64545]" onClick={() => save({ project_ids: goal.projects.filter((item) => item.id !== project.id).map((item) => item.id) })}>Remove</button>}</div><ProgressBar value={project.progress} /></div>)}{goal.projects.length === 0 && <p className="text-sm text-[#68736c]">No projects linked yet.</p>}</div>
                    {goal.can_edit && <select className={`${selectClass} mt-3`} value="" onChange={(event) => { if (event.target.value) void save({ project_ids: [...linked, Number(event.target.value)] }); }}><option value="">Link a project…</option>{projects.filter((project) => !linked.has(project.id)).map((project) => <option key={project.id} value={project.id}>{project.name}</option>)}</select>}
                </section>}
                <section><h3 className="mb-3 text-sm font-semibold">Status updates</h3>
                    {goal.can_edit && <form className="mb-4 grid gap-2 rounded-2xl border border-[#dce3dc] p-3 dark:border-[#313d48]" onSubmit={postUpdate}><div className="grid gap-2 sm:grid-cols-[150px_1fr]"><select name="status" defaultValue={goal.status} className={selectClass}>{statusOptions.map(([value, label]) => <option key={value} value={value}>{label}</option>)}</select><Input name="title" required placeholder="Summary, e.g. Ahead of plan" /></div><textarea name="body" rows={3} className={textareaClass} placeholder="What changed, what is next, and any risks" /><Button type="submit" size="sm" className="justify-self-end">Post update</Button></form>}
                    <div className="grid gap-3">{updates.map((update) => <article key={update.id} className="rounded-2xl border border-[#dce3dc] p-4 dark:border-[#313d48]"><div className="flex items-center justify-between gap-2"><strong className="text-sm">{update.title}</strong><StatusPill status={update.status} /></div>{update.body && <p className="mt-2 whitespace-pre-wrap text-sm text-[#4f5a53] dark:text-[#bcc6cd]">{update.body}</p>}<p className="mt-2 text-xs text-[#78827b]">{update.author.name} · {new Date(update.created_at).toLocaleString()}</p></article>)}{updates.length === 0 && <p className="text-sm text-[#68736c]">No updates posted yet.</p>}</div>
                </section>
            </div>
        </aside>
    </div>;
}
