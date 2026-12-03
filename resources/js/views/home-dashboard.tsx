import { useEffect, useMemo, useState } from 'react';
import { useEcho } from '@laravel/echo-react';
import { CheckCircle2, Clock3, FolderKanban, LoaderCircle, Plus, Target } from 'lucide-react';
import { Button } from '../components/ui/button';
import { Card } from '../components/ui/card';
import { request } from './planning-view';
import { EmptyState, ProgressBar, StatusPill, formatMinutes } from './scale-ui';

type DashboardTask = { id: number; title: string; status: string; priority: string; type: string; due_date: string | null; project: { id: number; name: string } };
type DashboardData = {
    metrics: { due_today: number; overdue: number; completed_this_week: number; active_projects: number; pending_approvals: number; minutes_this_week: number };
    my_tasks: DashboardTask[];
    projects: { id: number; name: string; status: string; progress: number; due_date: string | null }[];
    goals: { id: number; title: string; status: string; progress: number }[];
};

export function HomeDashboard({ userName, workspace, query, onCreateTask, onOpenProject, onNavigate }: {
    userName: string;
    workspace: { id: number; name: string; slug: string };
    query: string;
    onCreateTask: () => void;
    onOpenProject: (projectId: number, taskId?: number) => void;
    onNavigate: (view: 'goals' | 'planning') => void;
}) {
    const [data, setData] = useState<DashboardData | null>(null);

    async function load() {
        const response = await request<{ data: DashboardData }>('/api/v1/dashboard');
        setData(response.data);
    }

    useEffect(() => {
        void load();
    }, [workspace.id]);

    useEcho(`workspace.${workspace.id}`, ['.task.changed', '.workspace.updated'], () => {
        void load();
    }, [workspace.id]);

    async function complete(task: DashboardTask) {
        await request(`/api/v1/tasks/${task.id}`, { method: 'PATCH', body: JSON.stringify({ status: 'complete' }) });
        await load();
    }

    const tasks = useMemo(() => (data?.my_tasks ?? []).filter((task) => `${task.title} ${task.project.name}`.toLowerCase().includes(query.toLowerCase())), [data, query]);
    const today = new Date().toISOString().slice(0, 10);
    const hour = new Date().getHours();
    const greeting = hour < 12 ? 'Good morning' : hour < 18 ? 'Good afternoon' : 'Good evening';

    if (!data) {
        return <div className="grid min-h-[60vh] place-items-center"><LoaderCircle className="animate-spin text-brand-600" /></div>;
    }

    return <main className="mx-auto max-w-[1480px] p-4 sm:p-6 lg:p-8">
        <div className="mb-8 flex flex-wrap items-end justify-between gap-4"><div><p className="mb-1 text-sm text-[#68736c] dark:text-[#a8b1ab]">{workspace.name}</p><h1 className="text-3xl font-semibold tracking-[-.045em] sm:text-4xl">{greeting}, {userName.split(' ')[0]}</h1></div><Button onClick={onCreateTask}><Plus size={17} />Create task</Button></div>
        <section className="mb-8 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <Metric label="Due today" value={data.metrics.due_today} />
            <Metric label="Overdue" value={data.metrics.overdue} danger={data.metrics.overdue > 0} />
            <Metric label="Completed this week" value={data.metrics.completed_this_week} />
            <Metric label="Active projects" value={data.metrics.active_projects} />
        </section>
        <div className="grid gap-6 xl:grid-cols-[minmax(0,1.5fr)_minmax(320px,1fr)]">
            <Card className="overflow-hidden">
                <div className="flex items-center justify-between border-b border-[#dce3dc] px-5 py-4 dark:border-[#303a33]"><div><h2 className="font-bold">My tasks</h2><p className="text-xs text-[#68736c] dark:text-[#a8b1ab]">Open work assigned to you, soonest first</p></div><div className="flex gap-3 text-xs text-[#68736c] dark:text-[#a8b1ab]">{data.metrics.pending_approvals > 0 && <span className="font-semibold text-[#8a5a00] dark:text-[#f0c36a]">{data.metrics.pending_approvals} approval{data.metrics.pending_approvals === 1 ? '' : 's'} waiting</span>}<span className="flex items-center gap-1"><Clock3 size={13} />{formatMinutes(data.metrics.minutes_this_week)} this week</span></div></div>
                <div className="divide-y divide-[#e5e9e3] dark:divide-[#303a33]">
                    {tasks.map((task) => <div key={task.id} className="grid grid-cols-[auto_1fr_auto] items-center gap-3 px-5 py-3.5 hover:bg-[#f8f9f6] dark:hover:bg-[#1e2520]">
                        <button aria-label={`Complete ${task.title}`} onClick={() => complete(task)} className="grid size-5 place-items-center rounded-full border-2 border-[#aeb8b1] text-transparent hover:border-brand-600 hover:text-brand-600"><CheckCircle2 size={12} /></button>
                        <button className="min-w-0 text-left" onClick={() => onOpenProject(task.project.id, task.id)}><strong className="block truncate text-sm">{task.title}{task.type === 'approval' && <span className="ml-2 rounded bg-[#fbf0d9] px-1.5 py-0.5 text-[10px] font-bold uppercase text-[#8a5a00] dark:bg-[#3b2f17] dark:text-[#f0c36a]">Approval</span>}</strong><small className="text-[#78827b]">{task.project.name}</small></button>
                        <span className={`text-xs font-semibold ${task.due_date && task.due_date < today ? 'text-[#b64545]' : 'text-[#68736c] dark:text-[#a8b1ab]'}`}>{task.due_date ? formatDue(task.due_date, today) : 'No date'}</span>
                    </div>)}
                    {tasks.length === 0 && <div className="p-6"><EmptyState icon={<CheckCircle2 size={28} />} title={query ? 'No matching tasks' : 'You are all caught up'} description={query ? 'Try a different search.' : 'Tasks assigned to you will show up here.'} /></div>}
                </div>
            </Card>
            <div className="grid content-start gap-6">
                <Card className="p-5"><div className="mb-4 flex items-center justify-between"><h2 className="flex items-center gap-2 font-bold"><FolderKanban size={17} />Projects</h2><button className="text-xs font-semibold text-brand-600 dark:text-brand-300" onClick={() => onNavigate('planning')}>View all</button></div><div className="grid gap-4">{data.projects.map((project) => <button key={project.id} className="grid gap-2 text-left" onClick={() => onOpenProject(project.id)}><div className="flex items-center justify-between gap-2"><strong className="truncate text-sm">{project.name}</strong><StatusPill status={project.status} /></div><ProgressBar value={project.progress} /></button>)}{data.projects.length === 0 && <p className="text-sm text-[#68736c]">No active projects yet.</p>}</div></Card>
                <Card className="p-5"><div className="mb-4 flex items-center justify-between"><h2 className="flex items-center gap-2 font-bold"><Target size={17} />Goals</h2><button className="text-xs font-semibold text-brand-600 dark:text-brand-300" onClick={() => onNavigate('goals')}>View all</button></div><div className="grid gap-4">{data.goals.map((goal) => <div key={goal.id} className="grid gap-2"><div className="flex items-center justify-between gap-2"><strong className="truncate text-sm">{goal.title}</strong><StatusPill status={goal.status} /></div><ProgressBar value={goal.progress} /></div>)}{data.goals.length === 0 && <p className="text-sm text-[#68736c]">No open goals. Set one to connect projects to outcomes.</p>}</div></Card>
            </div>
        </div>
    </main>;
}

function Metric({ label, value, danger = false }: { label: string; value: number; danger?: boolean }) {
    return <Card className="p-5"><p className="text-sm text-[#68736c] dark:text-[#a8b1ab]">{label}</p><strong className={`mt-2 block text-3xl tracking-[-.04em] ${danger ? 'text-[#b64545]' : ''}`}>{value}</strong></Card>;
}

function formatDue(date: string, today: string): string {
    if (date === today) return 'Today';
    const days = Math.round((new Date(date).getTime() - new Date(today).getTime()) / 86_400_000);
    if (days === 1) return 'Tomorrow';
    if (days === -1) return 'Yesterday';
    return new Date(`${date}T00:00:00`).toLocaleDateString(undefined, { month: 'short', day: 'numeric' });
}
