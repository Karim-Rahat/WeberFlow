import { useEffect, useRef, useState, type ReactNode } from 'react';
import { useEcho } from '@laravel/echo-react';
import { Check, ChevronDown, Clock3, FolderKanban, LayoutGrid, List, LoaderCircle, Plus, Target, UserRound, Users } from 'lucide-react';
import { Button } from '../components/ui/button';
import { Card } from '../components/ui/card';
import { request } from './planning-view';
import { Avatar, ProgressBar, StatusPill, formatMinutes } from './scale-ui';

type DashboardTask = { id: number; title: string; status: string; priority: string; type: string; due_date: string | null; completed_at: string | null; project: { id: number; name: string }; assignee: { id: number; name: string } | null };
type Person = { id: number; name: string; overdue: number; completed: number; upcoming: number };
type DashboardData = {
    period: Period;
    summary: { completed: number; collaborators: number };
    metrics: { due_today: number; overdue: number; completed_this_week: number; active_projects: number; pending_approvals: number; minutes_this_week: number };
    task_tabs: Record<TaskTab, DashboardTask[]>;
    projects: { id: number; name: string; status: string; progress: number; due_date: string | null }[];
    people: Person[];
    assigned_by_me: DashboardTask[];
    goals: { id: number; title: string; status: string; progress: number }[];
};
type Period = 'week' | 'month';
type TaskTab = 'upcoming' | 'overdue' | 'completed';
type Widget = 'tasks' | 'projects' | 'people' | 'assigned' | 'goals';

const widgetLabels: [Widget, string][] = [['tasks', 'My tasks'], ['projects', 'Projects'], ['people', 'People'], ['assigned', "Tasks I've assigned"], ['goals', 'Goals']];
const projectTones = ['bg-[#f06a6a]', 'bg-[#a66dd4]', 'bg-[#4573d2]', 'bg-[#00a88b]', 'bg-[#e8a33d]', 'bg-[#2f9fb5]'];

export function HomeDashboard({ userName, workspace, onCreateTask, onOpenProject, onNavigate }: {
    userName: string;
    workspace: { id: number; name: string; slug: string };
    onCreateTask: () => void;
    onOpenProject: (projectId: number, taskId?: number) => void;
    onNavigate: (view: 'goals' | 'planning' | 'people') => void;
}) {
    const [data, setData] = useState<DashboardData | null>(null);
    const [period, setPeriod] = useState<Period>(() => localStorage.getItem('weberflow-home-period') === 'month' ? 'month' : 'week');
    const [tab, setTab] = useState<TaskTab>('upcoming');
    const [hidden, setHidden] = useState<Widget[]>(() => JSON.parse(localStorage.getItem('weberflow-home-hidden') ?? '[]') as Widget[]);
    const [customizing, setCustomizing] = useState(false);

    async function load() {
        const response = await request<{ data: DashboardData }>(`/api/v1/dashboard?period=${period}`);
        setData(response.data);
    }

    useEffect(() => {
        localStorage.setItem('weberflow-home-period', period);
        void load();
    }, [workspace.id, period]);

    useEffect(() => {
        localStorage.setItem('weberflow-home-hidden', JSON.stringify(hidden));
    }, [hidden]);

    useEcho(`workspace.${workspace.id}`, ['.task.changed', '.workspace.updated'], () => {
        void load();
    }, [workspace.id, period]);

    async function toggleComplete(task: DashboardTask) {
        await request(`/api/v1/tasks/${task.id}`, { method: 'PATCH', body: JSON.stringify({ status: task.status === 'complete' ? 'not_started' : 'complete' }) });
        await load();
    }

    const now = new Date();
    const hour = now.getHours();
    const greeting = hour < 12 ? 'Good morning' : hour < 18 ? 'Good afternoon' : 'Good evening';
    const shows = (widget: Widget) => !hidden.includes(widget);

    if (!data) {
        return <div className="grid min-h-[60vh] place-items-center"><LoaderCircle className="animate-spin text-brand-600" /></div>;
    }

    return <main className="mx-auto max-w-[1280px] p-4 sm:p-6 lg:p-8">
        <header className="mb-7 grid gap-5 lg:grid-cols-[minmax(0,1fr)_auto] lg:items-end">
            <div className="min-w-0 text-center lg:text-left">
                <p className="text-sm font-semibold text-[#68736c] dark:text-[#a8b1ab]">{now.toLocaleDateString(undefined, { weekday: 'long', month: 'long', day: 'numeric' })}</p>
                <h1 className="mt-1 truncate text-3xl font-semibold tracking-[-.045em] sm:text-4xl">{greeting}, {userName.split(' ')[0]}</h1>
            </div>
            <div className="flex flex-wrap items-center justify-center gap-2 lg:justify-end">
                <div className="flex items-center gap-3 rounded-full border border-[#dce3dc] bg-white px-3 py-1.5 text-xs text-[#536058] dark:border-[#303a33] dark:bg-[#181d1a] dark:text-[#b4bdb7]">
                    <label className="relative flex items-center gap-1 font-semibold"><span className="sr-only">Summary period</span><select value={period} onChange={(event) => setPeriod(event.target.value as Period)} className="appearance-none bg-transparent pr-4 outline-none"><option value="week">My week</option><option value="month">My month</option></select><ChevronDown size={13} className="pointer-events-none absolute right-0" /></label>
                    <span className="h-4 w-px bg-[#dce3dc] dark:bg-[#303a33]" />
                    <span className="flex items-center gap-1"><Check size={13} />{data.summary.completed} task{data.summary.completed === 1 ? '' : 's'} completed</span>
                    <span className="flex items-center gap-1"><Users size={13} />{data.summary.collaborators} collaborator{data.summary.collaborators === 1 ? '' : 's'}</span>
                    {data.metrics.minutes_this_week > 0 && <span className="flex items-center gap-1"><Clock3 size={13} />{formatMinutes(data.metrics.minutes_this_week)} this week</span>}
                </div>
                <CustomizeMenu open={customizing} onOpenChange={setCustomizing} hidden={hidden} onToggle={(widget) => setHidden(hidden.includes(widget) ? hidden.filter((item) => item !== widget) : [...hidden, widget])} />
                <Button size="sm" onClick={onCreateTask}><Plus size={15} />Create task</Button>
            </div>
        </header>

        <div className="grid gap-5 stagger-children lg:grid-cols-2">
            {shows('tasks') && <Widget title={<span className="flex items-center gap-2"><Avatar name={userName} size="sm" />My tasks</span>} action={<span className="text-xs text-[#78827b]">{data.metrics.due_today} due today</span>}>
                <div role="tablist" className="flex gap-1 border-b border-[#e5e9e3] px-5 dark:border-[#303a33]">
                    {(['upcoming', 'overdue', 'completed'] as TaskTab[]).map((name) => <button key={name} role="tab" aria-selected={tab === name} onClick={() => setTab(name)} className={`-mb-px border-b-2 px-2.5 py-2 text-sm font-semibold capitalize transition ${tab === name ? 'border-brand-600 text-brand-700 dark:border-brand-300 dark:text-brand-300' : 'border-transparent text-[#68736c] hover:text-[#17221b] dark:text-[#a8b1ab] dark:hover:text-white'}`}>{name}{name === 'overdue' && data.metrics.overdue > 0 && <span className="ml-1.5 rounded-full bg-[#fbe4e4] px-1.5 text-[11px] text-[#b64545] dark:bg-[#3a1f1f] dark:text-[#f08a8a]">{data.metrics.overdue}</span>}</button>)}
                </div>
                <TaskList tasks={data.task_tabs[tab]} onToggle={toggleComplete} onOpen={(task) => onOpenProject(task.project.id, task.id)} empty={tab === 'upcoming' ? 'Nothing coming up. Enjoy the calm.' : tab === 'overdue' ? 'No overdue tasks. Nicely done.' : 'Tasks you complete will show up here.'} />
            </Widget>}

            {shows('projects') && <ProjectsWidget projects={data.projects} onOpenProject={onOpenProject} onBrowse={() => onNavigate('planning')} />}

            {shows('people') && <Widget title="People" action={<button className="text-xs font-semibold text-brand-600 dark:text-brand-300" onClick={() => onNavigate('people')}>View all</button>}>
                <p className="px-5 pt-1 pb-2 text-xs text-[#78827b]">How everyone's work is going {period === 'week' ? 'this week' : 'this month'}.</p>
                <div className="divide-y divide-[#e5e9e3] dark:divide-[#303a33]">
                    {data.people.map((person) => <div key={person.id} className="flex items-center gap-3 px-5 py-2.5">
                        <Avatar name={person.name} size="sm" /><strong className="min-w-0 flex-1 truncate text-sm">{person.name}</strong>
                        <span className="flex shrink-0 gap-3 text-[11px] text-[#78827b]"><span className={person.overdue > 0 ? 'font-semibold text-[#b64545] dark:text-[#f08a8a]' : ''}>{person.overdue} overdue</span><span className={person.completed > 0 ? 'font-semibold text-brand-600 dark:text-brand-300' : ''}>{person.completed} completed</span><span className="max-sm:hidden">{person.upcoming} upcoming</span></span>
                    </div>)}
                </div>
            </Widget>}

            {shows('assigned') && <Widget title="Tasks I've assigned" action={<span className="text-xs text-[#78827b]">{data.assigned_by_me.length} open</span>}>
                <TaskList tasks={data.assigned_by_me} showAssignee onToggle={toggleComplete} onOpen={(task) => onOpenProject(task.project.id, task.id)} empty="Tasks you create and assign to teammates will show up here, so you can follow up." />
            </Widget>}

            {shows('goals') && <Widget title={<span className="flex items-center gap-2"><Target size={17} />Goals</span>} action={<button className="text-xs font-semibold text-brand-600 dark:text-brand-300" onClick={() => onNavigate('goals')}>View all</button>}>
                <div className="grid gap-4 px-5 py-3">{data.goals.map((goal) => <div key={goal.id} className="grid gap-2"><div className="flex items-center justify-between gap-2"><strong className="truncate text-sm">{goal.title}</strong><StatusPill status={goal.status} /></div><ProgressBar value={goal.progress} /></div>)}{data.goals.length === 0 && <p className="py-6 text-center text-sm text-[#68736c]">No open goals. Set one to connect projects to outcomes.</p>}</div>
            </Widget>}
        </div>
        {hidden.length === widgetLabels.length && <p className="mt-10 text-center text-sm text-[#68736c]">Every widget is hidden. Use <strong>Customize</strong> to bring some back.</p>}
    </main>;
}

function Widget({ title, action, children }: { title: ReactNode; action?: ReactNode; children: ReactNode }) {
    return <Card className="flex h-[440px] min-w-0 flex-col overflow-hidden">
        <div className="flex shrink-0 items-center justify-between gap-3 px-5 pt-5 pb-3"><h2 className="min-w-0 truncate text-lg font-semibold tracking-[-.02em]">{title}</h2>{action}</div>
        <div className="min-h-0 flex-1 overflow-y-auto">{children}</div>
    </Card>;
}

function TaskList({ tasks, onToggle, onOpen, empty, showAssignee = false }: { tasks: DashboardTask[]; onToggle: (task: DashboardTask) => void; onOpen: (task: DashboardTask) => void; empty: string; showAssignee?: boolean }) {
    const today = new Date().toISOString().slice(0, 10);

    if (tasks.length === 0) {
        return <div className="grid h-full place-items-center p-8 text-center"><div><span className="mx-auto mb-3 grid size-11 place-items-center rounded-full bg-brand-50 text-brand-600 dark:bg-brand-900 dark:text-brand-300"><Check size={20} /></span><p className="max-w-64 text-sm text-[#68736c] dark:text-[#a8b1ab]">{empty}</p></div></div>;
    }

    return <ul className="divide-y divide-[#e5e9e3] dark:divide-[#303a33]">{tasks.map((task) => {
        const done = task.status === 'complete';
        const late = !done && task.due_date !== null && task.due_date < today;

        return <li key={task.id} className="group flex items-center gap-3 px-5 py-2.5 hover:bg-[#f8f9f6] dark:hover:bg-[#1e2520]">
            <button aria-label={done ? `Reopen ${task.title}` : `Complete ${task.title}`} onClick={() => onToggle(task)} className={`grid size-[18px] shrink-0 place-items-center rounded-full border transition ${done ? 'border-brand-600 bg-brand-600 text-white' : 'border-[#9aa59d] text-transparent hover:border-brand-600 hover:text-brand-600'}`}><Check size={11} strokeWidth={3} /></button>
            <button className="min-w-0 flex-1 text-left" onClick={() => onOpen(task)}><span className={`block truncate text-sm ${done ? 'text-[#78827b] line-through' : ''}`}>{task.title}{task.type === 'approval' && <span className="ml-2 rounded bg-[#fbf0d9] px-1.5 py-0.5 text-[10px] font-bold uppercase text-[#8a5a00] dark:bg-[#3b2f17] dark:text-[#f0c36a]">Approval</span>}</span><small className="block truncate text-[11px] text-[#78827b]">{task.project.name}</small></button>
            <span className={`shrink-0 text-xs ${late ? 'font-semibold text-[#b64545] dark:text-[#f08a8a]' : task.due_date === today ? 'font-semibold text-brand-600 dark:text-brand-300' : 'text-[#78827b]'}`}>{done && task.completed_at ? formatDue(task.completed_at.slice(0, 10), today) : task.due_date ? formatDue(task.due_date, today) : ''}</span>
            {showAssignee && task.assignee && <span title={task.assignee.name} className="shrink-0"><Avatar name={task.assignee.name} size="sm" /></span>}
        </li>;
    })}</ul>;
}

function ProjectsWidget({ projects, onOpenProject, onBrowse }: { projects: DashboardData['projects']; onOpenProject: (projectId: number) => void; onBrowse: () => void }) {
    const [expanded, setExpanded] = useState(false);
    const [layout, setLayout] = useState<'grid' | 'list'>(() => localStorage.getItem('weberflow-home-projects-layout') === 'list' ? 'list' : 'grid');
    const visible = expanded ? projects : projects.slice(0, 7);

    useEffect(() => {
        localStorage.setItem('weberflow-home-projects-layout', layout);
    }, [layout]);

    return <Widget title={<span className="flex items-center gap-2"><FolderKanban size={17} />Projects <small className="text-xs font-normal text-[#78827b]">Recent</small></span>} action={<div className="flex items-center gap-1"><button aria-label="Show as grid" aria-pressed={layout === 'grid'} onClick={() => setLayout('grid')} className={`rounded-md p-1.5 ${layout === 'grid' ? 'bg-[#eef1ea] text-[#17221b] dark:bg-[#222a25] dark:text-white' : 'text-[#78827b]'}`}><LayoutGrid size={15} /></button><button aria-label="Show as list" aria-pressed={layout === 'list'} onClick={() => setLayout('list')} className={`rounded-md p-1.5 ${layout === 'list' ? 'bg-[#eef1ea] text-[#17221b] dark:bg-[#222a25] dark:text-white' : 'text-[#78827b]'}`}><List size={15} /></button><button className="ml-1 text-xs font-semibold text-brand-600 dark:text-brand-300" onClick={onBrowse}>Browse all</button></div>}>
        <div className={`grid gap-1 px-3 pb-3 ${layout === 'grid' ? 'sm:grid-cols-2' : ''}`}>
            <button onClick={onBrowse} className="flex items-center gap-3 rounded-xl p-2.5 text-left text-sm font-semibold text-[#536058] hover:bg-[#f4f6f1] dark:text-[#b4bdb7] dark:hover:bg-[#222a25]"><span className="grid size-10 shrink-0 place-items-center rounded-xl border-2 border-dashed border-[#cfd6cf] dark:border-[#3b463e]"><Plus size={17} /></span>Create project</button>
            {visible.map((project) => <button key={project.id} onClick={() => onOpenProject(project.id)} title={project.name} className="flex min-w-0 items-center gap-3 rounded-xl p-2.5 text-left hover:bg-[#f4f6f1] dark:hover:bg-[#222a25]">
                <span className={`grid size-10 shrink-0 place-items-center rounded-xl text-base font-bold text-white ${projectTones[project.id % projectTones.length]}`}>{project.name.slice(0, 1).toUpperCase()}</span>
                <span className="min-w-0 flex-1"><strong className="block truncate text-sm">{project.name}</strong><span className="mt-1 flex items-center gap-2"><span className="h-1 flex-1 overflow-hidden rounded-full bg-[#e5e9e3] dark:bg-[#303a33]"><span className="block h-full rounded-full bg-brand-600 dark:bg-brand-300" style={{ width: `${project.progress}%` }} /></span><small className="text-[10px] text-[#78827b]">{project.progress}%</small></span></span>
            </button>)}
        </div>
        {projects.length === 0 && <p className="px-5 pb-5 text-sm text-[#68736c]">No active projects yet.</p>}
        {projects.length > 7 && <button className="mx-5 mb-4 text-xs font-semibold text-[#536058] hover:text-[#17221b] dark:text-[#b4bdb7] dark:hover:text-white" onClick={() => setExpanded(!expanded)}>{expanded ? 'Show less' : 'Show more'}</button>}
    </Widget>;
}

function CustomizeMenu({ open, onOpenChange, hidden, onToggle }: { open: boolean; onOpenChange: (open: boolean) => void; hidden: Widget[]; onToggle: (widget: Widget) => void }) {
    const menu = useRef<HTMLDivElement>(null);

    useEffect(() => {
        if (!open) {
            return;
        }
        const close = (event: MouseEvent | KeyboardEvent) => {
            if (event instanceof KeyboardEvent ? event.key === 'Escape' : !menu.current?.contains(event.target as Node)) {
                onOpenChange(false);
            }
        };
        document.addEventListener('mousedown', close);
        document.addEventListener('keydown', close);

        return () => {
            document.removeEventListener('mousedown', close);
            document.removeEventListener('keydown', close);
        };
    }, [open]);

    return <div ref={menu} className="relative">
        <Button size="sm" variant="outline" aria-expanded={open} onClick={() => onOpenChange(!open)}><LayoutGrid size={15} />Customize</Button>
        {open && <Card className="absolute right-0 top-11 z-30 w-60 animate-pop-in p-2">
            <p className="px-2 pt-1 pb-2 text-[11px] font-bold uppercase tracking-[.12em] text-[#78827b]">Widgets</p>
            {widgetLabels.map(([widget, label]) => <label key={widget} className="flex cursor-pointer items-center justify-between gap-3 rounded-lg px-2 py-2 text-sm hover:bg-[#eef1ea] dark:hover:bg-[#222a25]"><span className="flex items-center gap-2">{widget === 'people' ? <Users size={15} /> : widget === 'assigned' ? <UserRound size={15} /> : widget === 'goals' ? <Target size={15} /> : widget === 'projects' ? <FolderKanban size={15} /> : <Check size={15} />}{label}</span><input type="checkbox" checked={!hidden.includes(widget)} onChange={() => onToggle(widget)} className="size-4 accent-[#245b45]" /></label>)}
        </Card>}
    </div>;
}

function formatDue(date: string, today: string): string {
    if (date === today) return 'Today';
    const days = Math.round((new Date(date).getTime() - new Date(today).getTime()) / 86_400_000);
    if (days === 1) return 'Tomorrow';
    if (days === -1) return 'Yesterday';
    if (days > 1 && days < 7) return new Date(`${date}T00:00:00`).toLocaleDateString(undefined, { weekday: 'long' });
    return new Date(`${date}T00:00:00`).toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: date.slice(0, 4) === today.slice(0, 4) ? undefined : 'numeric' });
}
