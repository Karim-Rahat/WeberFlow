import { useEffect, useMemo, useRef, useState, type ChangeEvent, type CSSProperties, type DragEvent, type FormEvent, type ReactNode } from 'react';
import { createPortal } from 'react-dom';
import { CalendarDays, Check, CheckCircle2, ChevronDown, ChevronRight, Filter, LayoutDashboard, List, ListChecks, MessageSquare, MoreHorizontal, PanelLeftOpen, Paperclip, Pencil, Plus, Search, SlidersHorizontal, Star, Trash2, Users, X } from 'lucide-react';
import { ResizeHandle, useResizableWidth } from '../components/resize-handle';
import { Button } from '../components/ui/button';
import { Input } from '../components/ui/input';
import { useEcho } from '@laravel/echo-react';
import { AsanaTaskDetail } from './asana-task-detail';
import { appPath, goTo, useRouteSegment } from '../lib/routes';
import { request, type Task, type Workspace } from './planning-view';
import { ProjectOverview, ProjectRules, type ProjectDetails } from './project-extras';
import { Avatar, StatusPill, TagChip, initials } from './scale-ui';

type Project = Omit<ProjectDetails, 'tasks' | 'sections'> & {
    start_date?: string | null;
    due_date?: string | null;
    tasks_count: number;
    is_favorite?: boolean;
    tasks?: Task[];
    sections?: Section[];
};

type Section = { id: number; name: string; position: number; completes_tasks?: boolean };

const projectStatuses: { value: string; label: string; dot: string }[] = [
    { value: 'on_track', label: 'On track', dot: 'bg-[#00a88b]' },
    { value: 'at_risk', label: 'At risk', dot: 'bg-[#f1bd6c]' },
    { value: 'off_track', label: 'Off track', dot: 'bg-[#f06a6a]' },
    { value: 'complete', label: 'Complete', dot: 'bg-[#4573d2]' },
];

type View = 'overview' | 'list' | 'board' | 'timeline' | 'calendar' | 'dashboard' | 'messages' | 'rules';
type Member = { id: number; name: string; email: string; avatar_url?: string | null };
type GroupBy = 'section' | 'status' | 'priority' | 'assignee';
type SortBy = 'position' | 'title' | 'due_date' | 'priority' | 'assignee';
type Filters = { status: string; priority: string; assignee: string; due: string };
type SavedSearch = { id: number; name: string; filters: { status?: string; priority?: string; assignee?: string; due?: string; sortBy?: SortBy; sortDirection?: 'asc' | 'desc'; groupBy?: GroupBy } };
type ProjectMessage = { id: number; body: string; user_id: number; author?: { id: number; name: string }; can_delete: boolean; created_at: string };
type ListOptions = { showCompleted: boolean; compact: boolean; assignee: boolean; dueDate: boolean; priority: boolean; status: boolean; createdBy: boolean; tags: boolean };

const views: { id: View; label: string }[] = [
    { id: 'overview', label: 'Overview' },
    { id: 'list', label: 'List' },
    { id: 'board', label: 'Board' },
    { id: 'timeline', label: 'Timeline' },
    { id: 'dashboard', label: 'Dashboard' },
    { id: 'calendar', label: 'Calendar' },
    { id: 'messages', label: 'Messages' },
    { id: 'rules', label: 'Rules' },
];
const taskViews: View[] = ['list', 'board', 'timeline', 'calendar', 'dashboard'];

export function AsanaPlanningView({ workspace, currentUserId, initialProjectId = null, initialTaskId = null }: { workspace: Workspace; currentUserId: number; initialProjectId?: number | null; initialTaskId?: number | null }) {
    const [projects, setProjects] = useState<Project[]>([]);
    const [members, setMembers] = useState<Member[]>([]);
    const [selected, setSelected] = useState<Project | null>(null);
    const [viewSegment, setViewSegment] = useRouteSegment(0);
    const view: View = views.find((candidate) => candidate.id === viewSegment)?.id ?? 'list';
    const setView = (next: View) => setViewSegment(next === 'list' ? null : next);
    const [query, setQuery] = useState('');
    const [notice, setNotice] = useState('');
    const [showNewProject, setShowNewProject] = useState(false);
    const [projectDrawer, setProjectDrawer] = useState(false);
    const projectList = useResizableWidth('weberflow-project-list-width', 270, 220, 480);

    useEffect(() => {
        if (!projectDrawer) {
            return;
        }

        const close = (event: KeyboardEvent) => {
            if (event.key === 'Escape') {
                setProjectDrawer(false);
            }
        };
        window.addEventListener('keydown', close);

        return () => window.removeEventListener('keydown', close);
    }, [projectDrawer]);
    const [selectedTaskId, setSelectedTaskId] = useState<number | null>(null);
    const [openMenu, setOpenMenu] = useState<'filter' | 'sort' | 'group' | 'options' | 'data' | null>(null);
    const [filters, setFilters] = useState<Filters>({ status: 'all', priority: 'all', assignee: 'all', due: 'all' });
    const [sortBy, setSortBy] = useState<SortBy>('position');
    const [sortDirection, setSortDirection] = useState<'asc' | 'desc'>('asc');
    const [groupBy, setGroupBy] = useState<GroupBy>('section');
    const [listOptions, setListOptions] = useState<ListOptions>({ showCompleted: true, compact: false, assignee: true, dueDate: true, priority: true, status: true, createdBy: true, tags: true });
    const [editingProject, setEditingProject] = useState(false);
    const [statusMenu, setStatusMenu] = useState(false);
    const [savedSearches, setSavedSearches] = useState<SavedSearch[]>([]);
    const [savedName, setSavedName] = useState('');
    const [savingSearch, setSavingSearch] = useState(false);
    const importInput = useRef<HTMLInputElement | null>(null);

    useEffect(() => {
        request<{ data: Member[] }>(`/api/v1/workspaces/${workspace.id}/members`).then(({ data }) => setMembers(data));
        request<{ data: SavedSearch[] }>('/api/v1/saved-searches').then(({ data }) => setSavedSearches(data));
        request<{ data: Project[] }>(`/api/v1/workspaces/${workspace.id}/projects`).then(({ data }) => {
            setProjects(data);
            const initialProject = data.find((project) => project.id === initialProjectId) ?? data[0];
            if (initialProject) {
                void openProject(initialProject, 'replace', initialProject.id === initialProjectId ? initialTaskId : null);
            }
        });
    }, [workspace.id]);

    useEffect(() => {
        function restoreProjectFromHistory() {
            const match = window.location.pathname.match(/^\/app\/([^/]+)\/(\d+)(?:\/[a-z]+)?\/?$/);
            const projectId = Number(match?.[2]);
            const project = projects.find((candidate) => candidate.id === projectId);
            const taskId = Number(new URLSearchParams(window.location.search).get('task'));

            if (match && decodeURIComponent(match[1]) === workspace.slug && project) {
                void openProject(project, 'none', Number.isInteger(taskId) && taskId > 0 ? taskId : null);
            }
        }

        window.addEventListener('popstate', restoreProjectFromHistory);

        return () => window.removeEventListener('popstate', restoreProjectFromHistory);
    }, [projects, workspace.slug]);

    function projectUrl(project: Project, taskId: number | null = null, tab: View = 'list') {
        const url = appPath(workspace.slug, project.id, tab === 'list' ? null : tab);

        return taskId ? `${url}?task=${taskId}` : url;
    }

    async function openProject(project: Project, historyMode: 'push' | 'replace' | 'none' = 'push', taskId: number | null = null) {
        setProjectDrawer(false);
        const { data } = await request<{ data: Project }>(`/api/v1/projects/${project.id}`);
        setSelected(data);
        setSelectedTaskId(taskId);
        if (historyMode !== 'none') {
            // The first load keeps the tab in the address it was opened with; switching projects starts on List.
            goTo(projectUrl(project, taskId, project.id === selected?.id || historyMode === 'replace' ? view : 'list'), historyMode);
        }
    }

    async function refreshProject() {
        if (selected) {
            const { data } = await request<{ data: Project }>(`/api/v1/projects/${selected.id}`);
            setSelected(data);
        }
    }

    useEcho<{ project_id?: number; subject?: string }>(`workspace.${workspace.id}`, ['.task.changed', '.workspace.updated'], (event) => {
        if (selected && (event.project_id === selected.id || event.subject === 'projects' || event.subject === 'rules')) {
            void refreshProject();
        }
    }, [workspace.id, selected?.id]);

    const canManageProject = Boolean(selected && (workspace.role === 'owner' || workspace.role === 'admin' || selected.owner_id === currentUserId));

    function openTask(taskId: number) {
        if (!selected) {
            return;
        }

        setSelectedTaskId(taskId);
        goTo(projectUrl(selected, taskId, view));
    }

    function closeTask() {
        if (!selected) {
            return;
        }

        setSelectedTaskId(null);
        goTo(projectUrl(selected, null, view));
    }

    async function shareProject() {
        await navigator.clipboard.writeText(window.location.origin + (selected ? projectUrl(selected) : window.location.pathname));
        setNotice('Project link copied');
    }

    async function createProject(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const form = event.currentTarget;
        const payload = Object.fromEntries(new FormData(form).entries());
        await fetch('/sanctum/csrf-cookie', { credentials: 'include' });
        const { data } = await request<{ data: Project }>(`/api/v1/workspaces/${workspace.id}/projects`, { method: 'POST', body: JSON.stringify(payload) });
        setProjects([data, ...projects]);
        await openProject({ ...data, tasks: [] });
        setShowNewProject(false);
        setNotice('Project created');
        form.reset();
    }

    async function createTask(title: string, isMilestone = false, sectionId: number | null = null) {
        if (!selected || !title.trim()) {
            return;
        }

        await fetch('/sanctum/csrf-cookie', { credentials: 'include' });
        await request(`/api/v1/projects/${selected.id}/tasks`, {
            method: 'POST',
            body: JSON.stringify({ title: title.trim(), is_milestone: isMilestone, ...(sectionId ? { section_id: sectionId } : {}) }),
        });
        await refreshProject();
        setNotice(isMilestone ? 'Milestone added' : 'Task added');
    }

    async function createSection(name: string) {
        if (!selected || !name.trim()) {
            return;
        }

        await fetch('/sanctum/csrf-cookie', { credentials: 'include' });
        await request(`/api/v1/projects/${selected.id}/sections`, {
            method: 'POST',
            body: JSON.stringify({ name: name.trim() }),
        });
        await refreshProject();
        setNotice('Section added');
    }

    async function updateSection(sectionId: number, fields: Record<string, unknown>) {
        await request(`/api/v1/sections/${sectionId}`, { method: 'PATCH', body: JSON.stringify(fields) });
        await refreshProject();
    }

    async function deleteSection(sectionId: number) {
        await request(`/api/v1/sections/${sectionId}`, { method: 'DELETE' });
        await refreshProject();
        setNotice('Section deleted');
    }

    async function updateTask(task: Task, fields: Record<string, unknown>) {
        await request(`/api/v1/tasks/${task.id}`, { method: 'PATCH', body: JSON.stringify(fields) });
        await refreshProject();
    }

    async function updateProject(fields: Record<string, unknown>) {
        if (!selected) {
            return;
        }

        await fetch('/sanctum/csrf-cookie', { credentials: 'include' });
        await request(`/api/v1/projects/${selected.id}`, { method: 'PATCH', body: JSON.stringify(fields) });
        await refreshProject();
        setProjects(projects.map((project) => (project.id === selected.id ? { ...project, ...fields } as Project : project)));
        setStatusMenu(false);
        setNotice('Project updated');
    }

    async function toggleFavorite(project: Project) {
        const isFavorite = !project.is_favorite;
        const markFavorite = (candidate: Project) => (candidate.id === project.id ? { ...candidate, is_favorite: isFavorite } : candidate);
        setProjects((current) => current.map(markFavorite));
        setSelected((current) => (current ? markFavorite(current) : current));

        try {
            await fetch('/sanctum/csrf-cookie', { credentials: 'include' });
            await request(`/api/v1/projects/${project.id}/favorite`, { method: isFavorite ? 'PUT' : 'DELETE' });
            setNotice(isFavorite ? 'Added to favorites' : 'Removed from favorites');
        } catch {
            const restore = (candidate: Project) => (candidate.id === project.id ? { ...candidate, is_favorite: !isFavorite } : candidate);
            setProjects((current) => current.map(restore));
            setSelected((current) => (current ? restore(current) : current));
            setNotice('Unable to update favorites');
        }
    }

    const favoriteProjects = projects.filter((project) => project.is_favorite);

    const filteredTasks = useMemo(() => {
        const priorityOrder = { low: 1, medium: 2, high: 3, urgent: 4 } as Record<string, number>;
        const tasks = (selected?.tasks ?? []).filter((task) => {
            const matchesSearch = task.title.toLowerCase().includes(query.toLowerCase());
            const matchesStatus = filters.status === 'all' || task.status === filters.status;
            const matchesPriority = filters.priority === 'all' || task.priority === filters.priority;
            const matchesAssignee = filters.assignee === 'all' || (filters.assignee === 'unassigned' ? !task.assignee : task.assignee?.id === Number(filters.assignee));
            const today = new Date().toISOString().slice(0, 10);
            const matchesDue = filters.due === 'all'
                || (filters.due === 'overdue' && Boolean(task.due_date && task.due_date < today && task.status !== 'complete'))
                || (filters.due === 'today' && task.due_date === today)
                || (filters.due === 'none' && !task.due_date);

            return matchesSearch && matchesStatus && matchesPriority && matchesAssignee && matchesDue && (listOptions.showCompleted || task.status !== 'complete');
        });

        if (sortBy === 'position') {
            return tasks;
        }

        return [...tasks].sort((left, right) => {
            const leftValue = sortBy === 'priority' ? priorityOrder[left.priority] : sortBy === 'assignee' ? left.assignee?.name ?? '' : sortBy === 'due_date' ? left.due_date ?? '9999-12-31' : left.title.toLowerCase();
            const rightValue = sortBy === 'priority' ? priorityOrder[right.priority] : sortBy === 'assignee' ? right.assignee?.name ?? '' : sortBy === 'due_date' ? right.due_date ?? '9999-12-31' : right.title.toLowerCase();
            const comparison = leftValue < rightValue ? -1 : leftValue > rightValue ? 1 : 0;

            return sortDirection === 'asc' ? comparison : -comparison;
        });
    }, [selected?.tasks, query, filters, sortBy, sortDirection, listOptions.showCompleted]);

    const activeFilterCount = Object.values(filters).filter((value) => value !== 'all').length;

    async function saveCurrentSearch() {
        const name = savedName.trim();

        if (!name || savingSearch) {
            return;
        }

        setSavingSearch(true);

        try {
            const { data } = await request<{ data: SavedSearch }>('/api/v1/saved-searches', {
                method: 'POST',
                body: JSON.stringify({ name, filters: { ...filters, sortBy, sortDirection, groupBy } }),
            });
            setSavedSearches((current) => [data, ...current]);
            setSavedName('');
            setNotice(`Saved view "${data.name}"`);
        } catch {
            setNotice('Unable to save this view');
        } finally {
            setSavingSearch(false);
        }
    }

    function applySavedSearch(search: SavedSearch) {
        setFilters({
            status: search.filters.status ?? 'all',
            priority: search.filters.priority ?? 'all',
            assignee: search.filters.assignee ?? 'all',
            due: search.filters.due ?? 'all',
        });

        if (search.filters.sortBy) {
            setSortBy(search.filters.sortBy);
        }

        if (search.filters.sortDirection) {
            setSortDirection(search.filters.sortDirection);
        }

        if (search.filters.groupBy) {
            setGroupBy(search.filters.groupBy);
        }

        setNotice(`Applied saved view "${search.name}"`);
        setOpenMenu(null);
    }

    async function deleteSavedSearch(id: number) {
        await request(`/api/v1/saved-searches/${id}`, { method: 'DELETE' });
        setSavedSearches((current) => current.filter((item) => item.id !== id));
    }

    function exportCsv() {
        if (!selected) {
            return;
        }

        const link = document.createElement('a');
        link.href = `/api/v1/projects/${selected.id}/tasks/export`;
        link.download = `${selected.name}-tasks.csv`;
        document.body.appendChild(link);
        link.click();
        link.remove();
        setNotice('Exporting tasks to CSV');
        setOpenMenu(null);
    }

    async function importCsv(event: ChangeEvent<HTMLInputElement>) {
        const file = event.target.files?.[0];
        event.target.value = '';

        if (!file || !selected) {
            return;
        }

        const body = new FormData();
        body.append('file', file);

        try {
            const { data } = await request<{ data: { imported: number; skipped: number } }>(`/api/v1/projects/${selected.id}/tasks/import`, { method: 'POST', body });
            await refreshProject();
            setNotice(`Imported ${data.imported} task${data.imported === 1 ? '' : 's'}${data.skipped ? `, skipped ${data.skipped}` : ''}`);
        } catch {
            setNotice('Unable to import that CSV file');
        } finally {
            setOpenMenu(null);
        }
    }
    const currentStatus = projectStatuses.find((option) => option.value === (selected?.status ?? 'on_track')) ?? projectStatuses[0];

    return <main className="min-h-[calc(100vh-4.25rem)] bg-white text-[#1e1f21] dark:bg-[#1e1f21] dark:text-[#f5f4f3]">
        <div className="relative grid min-h-[calc(100vh-4.25rem)] lg:grid-cols-[var(--project-list-width)_minmax(0,1fr)]" style={{ '--project-list-width': `${projectList.width}px` } as CSSProperties}>
            <ResizeHandle label="Resize project list" width={projectList.width} min={projectList.min} max={projectList.max} onResize={projectList.setWidth} onReset={projectList.reset} className="left-(--project-list-width) hidden lg:block" />
            {projectDrawer && <button aria-label="Close projects" className="fixed inset-0 z-40 bg-black/40 animate-fade-in lg:hidden" onClick={() => setProjectDrawer(false)} />}
            <aside id="project-drawer" aria-label="Projects" className={`fixed inset-y-0 left-0 z-50 w-[86vw] max-w-[300px] min-w-0 overflow-y-auto overscroll-contain border-r border-[#edeae9] bg-[#f7f5f4] transition-transform duration-300 ease-out dark:border-[#3d3e40] dark:bg-[#292a2c] lg:sticky lg:top-17 lg:z-auto lg:h-[calc(100vh-4.25rem)] lg:w-auto lg:max-w-none lg:translate-x-0 lg:shadow-none lg:transition-none ${projectDrawer ? 'translate-x-0 shadow-2xl' : '-translate-x-full'}`}>
                <div className="flex items-center justify-between border-b border-[#edeae9] px-4 py-4 dark:border-[#3d3e40]">
                    <div><p className="text-xs font-semibold text-[#6d6e6f] dark:text-[#a2a0a2]">Workspace</p><h2 className="font-semibold">{workspace.name}</h2></div>
                    <div className="flex items-center gap-1"><Button size="icon" variant="ghost" aria-label="Create project" onClick={() => setShowNewProject(!showNewProject)}><Plus size={18} /></Button><Button size="icon" variant="ghost" aria-label="Close projects" className="lg:hidden" onClick={() => setProjectDrawer(false)}><X size={18} /></Button></div>
                </div>
                {showNewProject && <form className="grid gap-2 border-b border-[#edeae9] p-3 dark:border-[#3d3e40]" onSubmit={createProject}>
                    <Input autoFocus name="name" required placeholder="Project name" className="h-9 rounded-lg" />
                    <div className="grid grid-cols-2 gap-2"><Input name="start_date" type="date" className="h-9 rounded-lg px-2" /><Input name="due_date" type="date" className="h-9 rounded-lg px-2" /></div>
                    <select name="privacy" defaultValue="workspace" aria-label="Project privacy" className="h-9 rounded-lg border border-[#cfcbca] bg-transparent px-2 text-sm dark:border-[#565557]"><option value="workspace">Visible to workspace</option><option value="private">Private to members</option></select>
                    <div className="flex justify-end gap-2"><Button type="button" variant="ghost" size="sm" onClick={() => setShowNewProject(false)}>Cancel</Button><Button type="submit" size="sm">Create</Button></div>
                </form>}
                {favoriteProjects.length > 0 && <div className="px-3 pt-4">
                    <div className="mb-3 flex items-center justify-between px-2 text-xs font-semibold text-[#6d6e6f] dark:text-[#a2a0a2]"><span>Favorites</span><Star size={14} className="fill-[#f1bd6c] text-[#f1bd6c]" /></div>
                    <div className="grid grid-cols-[minmax(0,1fr)] gap-1">{favoriteProjects.map((project) => <button key={project.id} title={project.name} onClick={() => openProject(project)} className={`flex w-full min-w-0 items-center gap-3 rounded-lg px-2.5 py-2 text-left text-sm transition ${selected?.id === project.id ? 'bg-[#e8e5e4] font-semibold dark:bg-[#454447]' : 'hover:bg-[#eeeceb] dark:hover:bg-[#363638]'}`}>
                        <span className={`grid size-6 shrink-0 place-items-center rounded-md text-xs font-bold text-white ${['bg-[#f06a6a]', 'bg-[#a66dd4]', 'bg-[#4573d2]', 'bg-[#00a88b]'][projects.indexOf(project) % 4]}`}>{project.name.slice(0, 1).toUpperCase()}</span>
                        <span className="min-w-0 flex-1 truncate">{project.name}</span>
                        <span className="shrink-0 text-xs text-[#8b8c8d]">{project.tasks_count}</span>
                    </button>)}</div>
                </div>}
                <div className="px-3 py-4">
                    <div className="mb-3 flex items-center justify-between px-2 text-xs font-semibold text-[#6d6e6f] dark:text-[#a2a0a2]"><span>Projects</span><MoreHorizontal size={16} /></div>
                    <div className="grid grid-cols-[minmax(0,1fr)] gap-1">{projects.map((project, index) => <button key={project.id} title={project.name} onClick={() => openProject(project)} className={`flex w-full min-w-0 items-center gap-3 rounded-lg px-2.5 py-2 text-left text-sm transition ${selected?.id === project.id ? 'bg-[#e8e5e4] font-semibold dark:bg-[#454447]' : 'hover:bg-[#eeeceb] dark:hover:bg-[#363638]'}`}>
                        <span className={`grid size-6 shrink-0 place-items-center rounded-md text-xs font-bold text-white ${['bg-[#f06a6a]', 'bg-[#a66dd4]', 'bg-[#4573d2]', 'bg-[#00a88b]'][index % 4]}`}>{project.name.slice(0, 1).toUpperCase()}</span>
                        <span className="min-w-0 flex-1 truncate">{project.name}</span>
                        <span className="shrink-0 text-xs text-[#8b8c8d]">{project.tasks_count}</span>
                    </button>)}</div>
                    {projects.length === 0 && <button className="w-full rounded-lg border border-dashed border-[#c9c6c4] p-5 text-sm text-[#6d6e6f]" onClick={() => setShowNewProject(true)}>Create your first project</button>}
                </div>
            </aside>

            <section className="min-w-0">
                {selected ? <>
                    <header className="border-b border-[#edeae9] dark:border-[#3d3e40]">
                        <div className="flex flex-wrap items-center justify-between gap-4 px-4 pt-5 sm:px-6">
                            <div className="flex min-w-0 max-w-full items-center gap-3"><Button size="icon" variant="ghost" aria-label="Show projects" aria-controls="project-drawer" aria-expanded={projectDrawer} className="-ml-2 shrink-0 lg:hidden" onClick={() => setProjectDrawer(true)}><PanelLeftOpen size={20} /></Button><span className="grid size-9 shrink-0 place-items-center rounded-lg bg-[#a66dd4] font-bold text-white">{selected.name.slice(0, 1).toUpperCase()}</span><h1 title={selected.name} className="min-w-0 truncate text-xl font-semibold">{selected.name}</h1><button type="button" aria-label={selected.is_favorite ? 'Remove from favorites' : 'Add to favorites'} aria-pressed={Boolean(selected.is_favorite)} title={selected.is_favorite ? 'Remove from favorites' : 'Add to favorites'} onClick={() => void toggleFavorite(selected)} className="grid size-7 shrink-0 place-items-center rounded-md transition hover:bg-[#eeeceb] dark:hover:bg-[#363638]"><Star size={17} className={selected.is_favorite ? 'fill-[#f1bd6c] text-[#f1bd6c]' : 'text-[#6d6e6f]'} /></button>{selected.privacy === 'private' && <span className="rounded bg-[#f1f0ef] px-1.5 py-0.5 text-[10px] font-bold uppercase text-[#6d6e6f] dark:bg-[#323234]">Private</span>}<div className="relative shrink-0"><button onClick={() => setStatusMenu(!statusMenu)} className="flex items-center gap-1.5 whitespace-nowrap rounded-md px-1.5 py-1 text-xs text-[#6d6e6f] hover:bg-[#eeeceb] dark:hover:bg-[#363638]"><span className={`size-2 rounded-full ${currentStatus.dot}`} />{currentStatus.label}</button>{statusMenu && <div className="absolute left-0 top-7 z-30 grid w-40 gap-0.5 rounded-xl border border-[#edeae9] bg-white p-1 shadow-lg animate-pop-in dark:border-[#3d3e40] dark:bg-[#1e1f21]">{projectStatuses.map((option) => <button key={option.value} onClick={() => void updateProject({ status: option.value })} className="flex items-center gap-2 rounded-lg px-2 py-1.5 text-left text-xs hover:bg-[#eeeceb] dark:hover:bg-[#363638]"><span className={`size-2 rounded-full ${option.dot}`} />{option.label}{selected.status === option.value && <Check size={12} className="ml-auto" />}</button>)}</div>}</div></div>
                            <div className="flex items-center gap-2"><button className="flex -space-x-2" aria-label="Project members" onClick={() => setView('overview')}>{(selected.members ?? []).slice(0, 4).map((member, index) => <span key={member.id} title={member.name} className={`grid size-7 place-items-center rounded-full border-2 border-white text-[10px] font-bold text-white dark:border-[#1e1f21] ${['bg-[#4573d2]', 'bg-[#00a88b]', 'bg-[#a66dd4]', 'bg-[#f06a6a]'][index % 4]}`}>{initials(member.name)}</span>)}{(selected.members ?? []).length === 0 && <span className="grid size-7 place-items-center rounded-full border-2 border-white bg-[#4573d2] text-[10px] font-bold text-white dark:border-[#1e1f21]">{initials(workspace.name)}</span>}</button><Button size="sm" variant="ghost" aria-label="Edit project" onClick={() => setEditingProject(true)}><Pencil size={15} /></Button><Button size="sm" onClick={shareProject}>Share</Button><Button size="sm" variant="outline" onClick={() => setOpenMenu(openMenu === 'options' ? null : 'options')}><SlidersHorizontal size={14} />Customize</Button></div>
                        </div>
                        <nav className="mt-3 flex gap-1 overflow-x-auto px-3 sm:px-5">{views.map((item) => <button key={item.id} onClick={() => setView(item.id)} className={`shrink-0 border-b-2 px-3 py-3 text-sm font-semibold ${view === item.id ? 'border-[#4573d2] text-[#4573d2]' : 'border-transparent text-[#6d6e6f] hover:text-[#1e1f21] dark:hover:text-white'}`}>{item.label}</button>)}</nav>
                    </header>

                    {notice && <div className="mx-6 mt-4 flex items-center gap-2 rounded-lg bg-[#e8f7f2] px-3 py-2 text-sm text-[#147d64] dark:bg-[#123c4b] dark:text-[#74c9e2]"><Check size={15} />{notice}</div>}
                    {view === 'overview' && <ProjectOverview project={selected} members={members} canManage={canManageProject} onChanged={refreshProject} />}
                    {view === 'messages' && <ProjectMessages project={selected} />}
                    {view === 'rules' && <ProjectRules project={selected} members={members} canManage={canManageProject} projects={projects.filter((project) => project.id !== selected.id)} />}
                    {taskViews.includes(view) && <><div className="flex flex-wrap items-center justify-between gap-3 border-b border-[#edeae9] px-4 py-3 sm:px-6 dark:border-[#3d3e40]">
                        <InlineAddTask onCreate={(title) => createTask(title)} compact />
                        <div className="flex flex-wrap items-center gap-1 text-sm text-[#6d6e6f]">
                            <ToolbarMenu open={openMenu === 'filter'} button={<ToolbarButton active={activeFilterCount > 0} icon={<Filter size={15} />} label={`Filter${activeFilterCount ? ` (${activeFilterCount})` : ''}`} onClick={() => setOpenMenu(openMenu === 'filter' ? null : 'filter')} />}>
                                <MenuSelect label="Status" value={filters.status} onChange={(value) => setFilters({ ...filters, status: value })} options={[['all', 'All statuses'], ['not_started', 'Not started'], ['in_progress', 'In progress'], ['blocked', 'Blocked'], ['complete', 'Completed']]} />
                                <MenuSelect label="Priority" value={filters.priority} onChange={(value) => setFilters({ ...filters, priority: value })} options={[['all', 'All priorities'], ['low', 'Low'], ['medium', 'Medium'], ['high', 'High'], ['urgent', 'Urgent']]} />
                                <MenuSelect label="Assignee" value={filters.assignee} onChange={(value) => setFilters({ ...filters, assignee: value })} options={[['all', 'Anyone'], ['unassigned', 'Unassigned'], ...members.map((member) => [String(member.id), member.name] as [string, string])]} />
                                <MenuSelect label="Due date" value={filters.due} onChange={(value) => setFilters({ ...filters, due: value })} options={[['all', 'Any date'], ['overdue', 'Overdue'], ['today', 'Due today'], ['none', 'No due date']]} />
                                <button className="text-left text-xs font-semibold text-[#4573d2]" onClick={() => setFilters({ status: 'all', priority: 'all', assignee: 'all', due: 'all' })}>Clear filters</button>
                                <div className="mt-2 border-t border-[#edeae9] pt-2 dark:border-[#3d3e40]">
                                    <p className="text-[11px] font-bold uppercase tracking-wide text-[#8b8c8d]">Saved views</p>
                                    {savedSearches.length === 0 && <p className="mt-1 text-xs text-[#8b8c8d]">No saved views yet.</p>}
                                    {savedSearches.map((search) => <div key={search.id} className="mt-1 flex items-center gap-1"><button className="flex-1 truncate rounded-md px-2 py-1 text-left text-xs hover:bg-[#f1f1ef] dark:hover:bg-[#2c2d2f]" onClick={() => applySavedSearch(search)}>{search.name}</button><button aria-label={`Delete ${search.name}`} className="rounded-md p-1 text-[#8b8c8d] hover:bg-[#f1f1ef] hover:text-[#c53b3b] dark:hover:bg-[#2c2d2f]" onClick={() => void deleteSavedSearch(search.id)}><Trash2 size={13} /></button></div>)}
                                    <div className="mt-2 flex items-center gap-1">
                                        <input value={savedName} onChange={(event) => setSavedName(event.target.value)} onKeyDown={(event) => { if (event.key === 'Enter') { void saveCurrentSearch(); } }} className="h-7 flex-1 rounded-md border border-[#cfcbca] bg-transparent px-2 text-xs outline-none focus:border-[#4573d2]" placeholder="Save current view" />
                                        <button disabled={savingSearch || !savedName.trim()} className="rounded-md bg-[#4573d2] px-2 py-1 text-xs font-semibold text-white disabled:opacity-40" onClick={() => void saveCurrentSearch()}>Save</button>
                                    </div>
                                </div>
                            </ToolbarMenu>
                            <ToolbarMenu open={openMenu === 'sort'} button={<ToolbarButton active={sortBy !== 'position'} icon={<ChevronDown size={15} />} label="Sort" onClick={() => setOpenMenu(openMenu === 'sort' ? null : 'sort')} />}>
                                <MenuSelect label="Sort by" value={sortBy} onChange={(value) => setSortBy(value as SortBy)} options={[['position', 'Default order'], ['title', 'Task name'], ['due_date', 'Due date'], ['priority', 'Priority'], ['assignee', 'Assignee']]} />
                                <MenuSelect label="Direction" value={sortDirection} onChange={(value) => setSortDirection(value as 'asc' | 'desc')} options={[['asc', 'Ascending'], ['desc', 'Descending']]} />
                            </ToolbarMenu>
                            <ToolbarMenu open={openMenu === 'group'} button={<ToolbarButton active={groupBy !== 'section'} icon={<LayoutDashboard size={15} />} label="Group" onClick={() => setOpenMenu(openMenu === 'group' ? null : 'group')} />}>
                                <MenuSelect label="Group tasks by" value={groupBy} onChange={(value) => setGroupBy(value as GroupBy)} options={[['section', 'Project section'], ['status', 'Status'], ['priority', 'Priority'], ['assignee', 'Assignee']]} />
                            </ToolbarMenu>
                            <ToolbarMenu open={openMenu === 'options'} button={<ToolbarButton active={!listOptions.showCompleted || listOptions.compact} icon={<SlidersHorizontal size={15} />} label="Options" onClick={() => setOpenMenu(openMenu === 'options' ? null : 'options')} />}>
                                <MenuToggle label="Show completed tasks" checked={listOptions.showCompleted} onChange={(checked) => setListOptions({ ...listOptions, showCompleted: checked })} />
                                <MenuToggle label="Compact rows" checked={listOptions.compact} onChange={(checked) => setListOptions({ ...listOptions, compact: checked })} />
                                <p className="pt-1 text-[11px] font-bold uppercase tracking-wide text-[#8b8c8d]">Visible fields</p>
                                <MenuToggle label="Assignee" checked={listOptions.assignee} onChange={(checked) => setListOptions({ ...listOptions, assignee: checked })} />
                                <MenuToggle label="Due date" checked={listOptions.dueDate} onChange={(checked) => setListOptions({ ...listOptions, dueDate: checked })} />
                                <MenuToggle label="Priority" checked={listOptions.priority} onChange={(checked) => setListOptions({ ...listOptions, priority: checked })} />
                                <MenuToggle label="Task progress" checked={listOptions.status} onChange={(checked) => setListOptions({ ...listOptions, status: checked })} />
                                <MenuToggle label="Created by" checked={listOptions.createdBy} onChange={(checked) => setListOptions({ ...listOptions, createdBy: checked })} />
                                <MenuToggle label="Tags" checked={listOptions.tags} onChange={(checked) => setListOptions({ ...listOptions, tags: checked })} />
                            </ToolbarMenu>
                            <ToolbarMenu open={openMenu === 'data'} button={<ToolbarButton icon={<MoreHorizontal size={15} />} label="More" onClick={() => setOpenMenu(openMenu === 'data' ? null : 'data')} />}>
                                <button className="text-left text-xs font-semibold text-[#4573d2]" onClick={exportCsv}>Export tasks (CSV)</button>
                                <button className="text-left text-xs font-semibold text-[#4573d2]" onClick={() => importInput.current?.click()}>Import tasks (CSV)</button>
                                <input ref={importInput} type="file" accept=".csv,text/csv" className="hidden" onChange={(event) => void importCsv(event)} />
                            </ToolbarMenu>
                            <div className="relative ml-2"><Search className="absolute left-2.5 top-1/2 -translate-y-1/2" size={14} /><input value={query} onChange={(event) => setQuery(event.target.value)} className="h-8 w-36 rounded-lg border border-[#cfcbca] bg-transparent pl-8 pr-2 text-xs outline-none focus:border-[#4573d2]" placeholder="Search" /></div>
                        </div>
                    </div>

                    <div className="overflow-x-auto">
                        {view === 'list' && <TaskList tasks={filteredTasks} members={members} groupBy={groupBy} options={listOptions} sections={selected.sections ?? []} onOpen={openTask} onCreate={createTask} onCreateSection={createSection} onUpdate={updateTask} onUpdateSection={updateSection} onDeleteSection={deleteSection} />}
                        {view === 'board' && <TaskBoard tasks={filteredTasks} sections={selected.sections ?? []} onOpen={openTask} onUpdate={updateTask} onCreate={createTask} />}
                        {view === 'timeline' && <TaskTimeline tasks={filteredTasks} onOpen={openTask} />}
                        {view === 'calendar' && <TaskCalendar tasks={filteredTasks} onOpen={openTask} />}
                        {view === 'dashboard' && <ProjectDashboard tasks={filteredTasks} />}
                    </div></>}
                </> : <div className="grid min-h-[70vh] place-items-center p-8 text-center"><div><List className="mx-auto text-[#a2a0a2]" size={44} /><h2 className="mt-4 text-xl font-semibold">Select a project</h2><p className="mt-2 text-sm text-[#6d6e6f]">Choose a project from the sidebar or create a new one.</p><Button className="mt-5 lg:hidden" onClick={() => setProjectDrawer(true)}><PanelLeftOpen size={16} />Browse projects</Button></div></div>}
            </section>
        </div>
        {selectedTaskId && selected && <AsanaTaskDetail taskId={selectedTaskId} projectId={selected.id} workspace={workspace} onClose={closeTask} onChanged={refreshProject} />}
        {editingProject && selected && <ProjectSettingsModal project={selected} onClose={() => setEditingProject(false)} onSave={updateProject} />}
    </main>;
}

function ProjectSettingsModal({ project, onClose, onSave }: { project: Project; onClose: () => void; onSave: (fields: Record<string, unknown>) => Promise<void> }) {
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');

    async function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const payload = Object.fromEntries(new FormData(event.currentTarget).entries());
        setBusy(true);
        setError('');
        try {
            await onSave(payload);
            onClose();
        } catch {
            setError('Could not save the project. Check the dates and try again.');
        } finally {
            setBusy(false);
        }
    }

    return <div className="fixed inset-0 z-50 grid place-items-center p-4">
        <button aria-label="Close project settings" onClick={onClose} className="drawer-backdrop-enter absolute inset-0 bg-black/40" />
        <form onSubmit={submit} className="animate-pop-in relative z-10 w-full max-w-lg rounded-2xl border border-[#edeae9] bg-white p-6 shadow-xl dark:border-[#3d3e40] dark:bg-[#1e1f21]">
            <h2 className="text-lg font-semibold">Project settings</h2>
            <div className="mt-4 grid gap-3">
                <label className="grid gap-1 text-xs font-semibold text-[#6d6e6f] dark:text-[#a2a0a2]">Project name<Input name="name" defaultValue={project.name} required className="h-9 rounded-lg" /></label>
                <label className="grid gap-1 text-xs font-semibold text-[#6d6e6f] dark:text-[#a2a0a2]">Description<textarea name="description" defaultValue={project.description ?? ''} rows={3} className="rounded-lg border border-[#cfcbca] bg-transparent px-3 py-2 text-sm text-[#1e1f21] outline-none focus:border-[#4573d2] dark:border-[#3d3e40] dark:text-[#f5f4f3]" /></label>
                <div className="grid grid-cols-2 gap-3">
                    <label className="grid gap-1 text-xs font-semibold text-[#6d6e6f] dark:text-[#a2a0a2]">Start date<Input name="start_date" type="date" defaultValue={project.start_date ?? ''} className="h-9 rounded-lg px-2" /></label>
                    <label className="grid gap-1 text-xs font-semibold text-[#6d6e6f] dark:text-[#a2a0a2]">Due date<Input name="due_date" type="date" defaultValue={project.due_date ?? ''} className="h-9 rounded-lg px-2" /></label>
                </div>
                <label className="grid gap-1 text-xs font-semibold text-[#6d6e6f] dark:text-[#a2a0a2]">Status<select name="status" defaultValue={project.status ?? 'on_track'} className="h-9 rounded-lg border border-[#cfcbca] bg-transparent px-2 text-sm text-[#1e1f21] dark:border-[#3d3e40] dark:text-[#f5f4f3]">{projectStatuses.map((option) => <option key={option.value} value={option.value}>{option.label}</option>)}</select></label>
                {error && <p className="text-xs font-semibold text-[#b64545]">{error}</p>}
            </div>
            <div className="mt-5 flex justify-end gap-2"><Button type="button" variant="ghost" size="sm" onClick={onClose}>Cancel</Button><Button type="submit" size="sm" disabled={busy}>{busy ? 'Saving…' : 'Save project'}</Button></div>
        </form>
    </div>;
}

function TaskList({ tasks, members, groupBy, options, sections, onOpen, onCreate, onCreateSection, onUpdate, onUpdateSection, onDeleteSection }: { tasks: Task[]; members: Member[]; groupBy: GroupBy; options: ListOptions; sections: Section[]; onOpen: (id: number) => void; onCreate: (title: string, isMilestone?: boolean, sectionId?: number | null) => Promise<void>; onCreateSection: (name: string) => Promise<void>; onUpdate: (task: Task, fields: Record<string, unknown>) => Promise<void>; onUpdateSection: (sectionId: number, fields: Record<string, unknown>) => Promise<void>; onDeleteSection: (sectionId: number) => Promise<void> }) {
    const groups = taskGroups(tasks, groupBy, sections);
    const columns = ['minmax(320px,1fr)', options.assignee && '170px', options.dueDate && '130px', options.priority && '120px', options.status && '140px', options.createdBy && '170px', options.tags && '180px'].filter(Boolean).join(' ');
    const [collapsed, setCollapsed] = useState<Set<string>>(() => new Set());
    const drag = useTaskDrop(tasks, onUpdate);
    const bySection = groupBy === 'section';

    function toggle(key: string) {
        setCollapsed((current) => {
            const next = new Set(current);
            if (next.has(key)) {
                next.delete(key);
            } else {
                next.add(key);
            }
            return next;
        });
    }

    return <div className="min-w-[760px] px-4 pb-12 sm:px-6">
        <div className="grid border-b border-[#edeae9] text-xs text-[#6d6e6f] dark:border-[#3d3e40]" style={{ gridTemplateColumns: columns }}><span className="px-2 py-3">Name</span>{options.assignee && <span className="border-l border-[#edeae9] px-3 py-3 dark:border-[#3d3e40]">Assignee</span>}{options.dueDate && <span className="border-l border-[#edeae9] px-3 py-3 dark:border-[#3d3e40]">Due date</span>}{options.priority && <span className="border-l border-[#edeae9] px-3 py-3 dark:border-[#3d3e40]">Priority</span>}{options.status && <span className="border-l border-[#edeae9] px-3 py-3 dark:border-[#3d3e40]">Task progress</span>}{options.createdBy && <span className="border-l border-[#edeae9] px-3 py-3 dark:border-[#3d3e40]">Created by</span>}{options.tags && <span className="border-l border-[#edeae9] px-3 py-3 dark:border-[#3d3e40]">Tags</span>}</div>
        {groups.map((group) => {
            const key = String(group.sectionId ?? group.title);
            const section = sections.find((item) => item.id === group.sectionId);
            const isCollapsed = collapsed.has(key);

            return <section key={key} className={`mt-4 rounded-lg transition-colors ${drag.over === group.sectionId && bySection ? 'bg-[#eef3fb] ring-1 ring-[#4573d2]/40 dark:bg-[#24324a]' : ''}`} {...(bySection && group.sectionId ? drag.target(group.sectionId) : {})}>
                <SectionHeader title={group.title} count={group.tasks.length} collapsed={isCollapsed} onToggle={() => toggle(key)} section={bySection ? section : undefined} onUpdate={onUpdateSection} onDelete={onDeleteSection} />
                {!isCollapsed && <div className="stagger-children">
                    {group.tasks.map((task) => <TaskRow key={task.id} task={task} members={members} options={options} columns={columns} onOpen={onOpen} onUpdate={onUpdate} draggable={bySection} />)}
                    {bySection && <InlineAddTask onCreate={(title) => onCreate(title, false, group.sectionId)} />}
                </div>}
            </section>;
        })}
        {groups.length === 0 && <div className="grid min-h-44 place-items-center text-sm text-[#8b8c8d]">No tasks match these filters.</div>}
        {!bySection && <InlineAddTask onCreate={onCreate} />}
        {bySection && <AddSection onAdd={onCreateSection} />}
    </div>;
}

/**
 * Drag a task onto a section to move it there; dropping into a "marks complete" section completes it.
 */
function useTaskDrop(tasks: Task[], onUpdate: (task: Task, fields: Record<string, unknown>) => Promise<void>) {
    const [over, setOver] = useState<number | null>(null);

    return {
        over,
        target: (sectionId: number) => ({
            onDragOver: (event: DragEvent<HTMLElement>) => {
                if (event.dataTransfer.types.includes('text/weberflow-task')) {
                    event.preventDefault();
                    event.dataTransfer.dropEffect = 'move';
                    setOver(sectionId);
                }
            },
            onDragLeave: (event: DragEvent<HTMLElement>) => {
                if (!event.currentTarget.contains(event.relatedTarget as Node | null)) {
                    setOver(null);
                }
            },
            onDrop: (event: DragEvent<HTMLElement>) => {
                event.preventDefault();
                setOver(null);
                const task = tasks.find((item) => String(item.id) === event.dataTransfer.getData('text/weberflow-task'));

                if (task && task.section_id !== sectionId) {
                    void onUpdate(task, { section_id: sectionId });
                }
            },
        }),
    };
}

function startTaskDrag(event: DragEvent<HTMLElement>, task: Task) {
    event.dataTransfer.setData('text/weberflow-task', String(task.id));
    event.dataTransfer.effectAllowed = 'move';
}

function SectionHeader({ title, count, collapsed, onToggle, section, onUpdate, onDelete }: { title: string; count: number; collapsed: boolean; onToggle: () => void; section?: Section; onUpdate: (sectionId: number, fields: Record<string, unknown>) => Promise<void>; onDelete: (sectionId: number) => Promise<void> }) {
    const [menu, setMenu] = useState(false);
    const [renaming, setRenaming] = useState(false);
    const [name, setName] = useState(title);
    const menuItem = 'flex items-center gap-2 rounded-lg px-2.5 py-2 text-left text-xs hover:bg-[#f1f0ef] dark:hover:bg-[#363638]';

    async function rename(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        setRenaming(false);

        if (section && name.trim() && name.trim() !== section.name) {
            await onUpdate(section.id, { name: name.trim() });
        }
    }

    return <div className="group/section relative flex min-h-11 items-center gap-2 px-2 py-1.5">
        <button aria-label={`${collapsed ? 'Expand' : 'Collapse'} ${title}`} aria-expanded={!collapsed} onClick={onToggle} className="rounded p-0.5 text-[#6d6e6f] hover:bg-[#eeeceb] dark:hover:bg-[#363638]">{collapsed ? <ChevronRight size={16} /> : <ChevronDown size={16} />}</button>
        {renaming
            ? <form onSubmit={rename}><input autoFocus aria-label="Section name" value={name} onChange={(event) => setName(event.target.value)} onBlur={() => setRenaming(false)} onKeyDown={(event) => { if (event.key === 'Escape') setRenaming(false); }} className="h-8 w-64 max-w-full rounded-md border border-[#4573d2] bg-transparent px-2 font-semibold outline-none" /></form>
            : <h2 className="truncate font-semibold" onDoubleClick={() => { if (section) { setName(section.name); setRenaming(true); } }}>{title}</h2>}
        <span className="text-xs text-[#8b8c8d]">{count}</span>
        {section?.completes_tasks && <span title="Tasks moved here are marked complete, and completed tasks move here" className="flex shrink-0 items-center gap-1 rounded-full bg-[#e8f7f2] px-2 py-0.5 text-[11px] font-semibold text-[#147d64] dark:bg-[#123c4b] dark:text-[#74c9e2]"><CheckCircle2 size={12} />Marks complete</span>}
        {section && <button aria-label={`Section options for ${title}`} onClick={() => setMenu(!menu)} className="rounded p-1 text-[#8b8c8d] opacity-0 transition hover:bg-[#eeeceb] focus:opacity-100 group-hover/section:opacity-100 dark:hover:bg-[#363638]"><MoreHorizontal size={15} /></button>}
        {menu && section && <>
            <button aria-hidden tabIndex={-1} className="fixed inset-0 z-20 cursor-default" onClick={() => setMenu(false)} />
            <div className="absolute left-8 top-10 z-30 grid w-72 gap-0.5 rounded-xl border border-[#edeae9] bg-white p-1 shadow-lg animate-pop-in dark:border-[#3d3e40] dark:bg-[#1e1f21]">
                <button className={menuItem} onClick={() => { setMenu(false); setName(section.name); setRenaming(true); }}><Pencil size={13} />Rename section</button>
                <button className={menuItem} onClick={() => { setMenu(false); void onUpdate(section.id, { completes_tasks: !section.completes_tasks }); }}><CheckCircle2 size={13} />{section.completes_tasks ? 'Stop marking tasks complete here' : 'Mark tasks complete when moved here'}</button>
                <button className={`${menuItem} text-[#c53b3b]`} onClick={() => { setMenu(false); if (window.confirm(`Delete the "${section.name}" section? Its tasks move to another section.`)) { void onDelete(section.id); } }}><Trash2 size={13} />Delete section</button>
            </div>
        </>}
    </div>;
}

function AddSection({ onAdd }: { onAdd: (name: string) => Promise<void> }) {
    const [editing, setEditing] = useState(false);
    const [name, setName] = useState('');

    async function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (!name.trim()) {
            return;
        }
        await onAdd(name.trim());
        setName('');
        setEditing(false);
    }

    if (!editing) {
        return <button onClick={() => setEditing(true)} className="mt-4 flex items-center gap-2 px-2 py-2 text-sm font-semibold text-[#6d6e6f] hover:text-[#1e1f21] dark:hover:text-white"><Plus size={17} />Add section</button>;
    }

    return <form onSubmit={submit} className="mt-4 flex items-center gap-2 px-2"><Input autoFocus value={name} onChange={(event) => setName(event.target.value)} placeholder="Section name" className="h-9 w-72 rounded-lg" /><Button type="submit" size="sm" className="whitespace-nowrap">Add section</Button><Button type="button" size="sm" variant="ghost" onClick={() => setEditing(false)}>Cancel</Button></form>;
}

/**
 * The list's assignee cell: a menu of people with their photos. The menu is placed on the page body, since the
 * list's entrance animations leave a transform behind that would otherwise move and clip a fixed menu.
 */
function AssigneePicker({ task, members, onChange }: { task: Task; members: Member[]; onChange: (assigneeId: number | null) => void }) {
    const button = useRef<HTMLButtonElement | null>(null);
    const menu = useRef<HTMLDivElement | null>(null);
    const [position, setPosition] = useState<CSSProperties | null>(null);
    const [search, setSearch] = useState('');
    const matches = members.filter((member) => member.name.toLowerCase().includes(search.trim().toLowerCase()));

    useEffect(() => {
        if (!position) {
            return;
        }

        const isInside = (target: EventTarget | null) => target instanceof Node && (menu.current?.contains(target) || button.current?.contains(target));
        const closeOnOutsideClick = (event: MouseEvent) => { if (!isInside(event.target)) setPosition(null); };
        const closeOnEscape = (event: KeyboardEvent) => { if (event.key === 'Escape') setPosition(null); };
        const closeOnScroll = (event: Event) => { if (!isInside(event.target)) setPosition(null); };
        const close = () => setPosition(null);
        document.addEventListener('mousedown', closeOnOutsideClick);
        document.addEventListener('keydown', closeOnEscape);
        window.addEventListener('scroll', closeOnScroll, true);
        window.addEventListener('resize', close);

        return () => {
            document.removeEventListener('mousedown', closeOnOutsideClick);
            document.removeEventListener('keydown', closeOnEscape);
            window.removeEventListener('scroll', closeOnScroll, true);
            window.removeEventListener('resize', close);
        };
    }, [position]);

    function toggle() {
        if (position || !button.current) {
            setPosition(null);
            return;
        }

        const rect = button.current.getBoundingClientRect();
        const opensUp = rect.bottom + 320 > window.innerHeight && rect.top > window.innerHeight - rect.bottom;
        setSearch('');
        setPosition({ left: Math.min(rect.left, window.innerWidth - 248), width: 240, ...(opensUp ? { bottom: window.innerHeight - rect.top + 4 } : { top: rect.bottom + 4 }) });
    }

    function choose(assigneeId: number | null) {
        setPosition(null);
        if (assigneeId !== (task.assignee?.id ?? null)) {
            onChange(assigneeId);
        }
    }

    const unassignedIcon = <span className="grid size-5 shrink-0 place-items-center rounded-full border border-dashed border-[#a2a0a2]"><Users size={10} /></span>;

    return <>
        <button ref={button} type="button" aria-label={`Assignee for ${task.title}`} aria-haspopup="listbox" aria-expanded={Boolean(position)} onClick={toggle} className="flex w-full min-w-0 items-center gap-1.5 rounded px-1 py-1 text-left text-xs hover:bg-[#eeeceb] dark:hover:bg-[#363638]">
            {task.assignee ? <Avatar name={task.assignee.name} src={task.assignee.avatar_url} size="xs" /> : unassignedIcon}
            <span className="min-w-0 flex-1 truncate">{task.assignee?.name ?? 'Unassigned'}</span>
            <ChevronDown size={14} className="shrink-0" />
        </button>
        {position && createPortal(<div ref={menu} style={position} className="fixed z-50 grid max-h-80 grid-rows-[auto_minmax(0,1fr)] overflow-hidden rounded-lg border border-[#e0dddc] bg-white text-sm shadow-xl dark:border-[#4b4c4f] dark:bg-[#252628]">
            <input autoFocus value={search} onChange={(event) => setSearch(event.target.value)} onKeyDown={(event) => { if (event.key === 'Enter' && matches[0]) choose(matches[0].id); }} placeholder="Search people" aria-label="Search people" className="border-b border-[#edeae9] bg-transparent px-3 py-2 text-xs outline-none dark:border-[#3d3e40]" />
            <ul role="listbox" aria-label={`Choose assignee for ${task.title}`} className="overflow-y-auto p-1">
                {search.trim() === '' && <li role="option" aria-selected={!task.assignee}><button type="button" onClick={() => choose(null)} className="flex w-full items-center gap-2 rounded px-2 py-1.5 text-left text-xs hover:bg-[#f1f0ef] dark:hover:bg-[#363638]">{unassignedIcon}<span className="flex-1">Unassigned</span>{!task.assignee && <Check size={14} />}</button></li>}
                {matches.map((member) => <li key={member.id} role="option" aria-selected={task.assignee?.id === member.id}><button type="button" onClick={() => choose(member.id)} className="flex w-full items-center gap-2 rounded px-2 py-1.5 text-left text-xs hover:bg-[#f1f0ef] dark:hover:bg-[#363638]"><Avatar name={member.name} src={member.avatar_url} size="xs" /><span className="min-w-0 flex-1 truncate">{member.name}</span>{task.assignee?.id === member.id && <Check size={14} />}</button></li>)}
                {matches.length === 0 && <li className="px-2 py-3 text-center text-xs text-[#8b8c8d]">No one matches “{search.trim()}”</li>}
            </ul>
        </div>, document.body)}
    </>;
}

function TaskRow({ task, members, options, columns, onOpen, onUpdate, draggable = false }: { task: Task; members: Member[]; options: ListOptions; columns: string; onOpen: (id: number) => void; onUpdate: (task: Task, fields: Record<string, unknown>) => Promise<void>; draggable?: boolean }) {
    return <div draggable={draggable} onDragStart={draggable ? (event) => startTaskDrag(event, task) : undefined} className="group grid border-b border-[#edeae9] text-sm hover:bg-[#f9f8f8] dark:border-[#3d3e40] dark:hover:bg-[#28282a]" style={{ gridTemplateColumns: columns }}>
        <div onClick={() => onOpen(task.id)} className={`flex min-w-0 cursor-pointer items-center gap-3 px-7 ${options.compact ? 'py-1' : 'py-2'} hover:bg-[#f7f5f4] dark:hover:bg-[#292a2c]`}><button aria-label={`${task.status === 'complete' ? 'Reopen' : 'Complete'} ${task.title}`} onClick={(event) => { event.stopPropagation(); void onUpdate(task, { status: task.status === 'complete' ? 'not_started' : 'complete' }); }} className={`grid size-4 shrink-0 place-items-center rounded-full border ${task.status === 'complete' ? 'border-[#00a88b] bg-[#00a88b] text-white' : 'border-[#8b8c8d] hover:border-[#00a88b] hover:text-[#00a88b]'}`}>{task.status === 'complete' && <Check size={11} />}</button><button onClick={(event) => { event.stopPropagation(); onOpen(task.id); }} className="min-w-0 truncate text-left">{task.title}</button></div>
        {options.assignee && <div className="flex min-w-0 items-center border-l border-[#edeae9] px-1 dark:border-[#3d3e40]"><AssigneePicker task={task} members={members} onChange={(assigneeId) => onUpdate(task, { assignee_id: assigneeId })} /></div>}
        {options.dueDate && <div className="flex items-center border-l border-[#edeae9] px-2 dark:border-[#3d3e40]"><input aria-label={`Due date for ${task.title}`} type="date" value={task.due_date ?? ''} onChange={(event) => onUpdate(task, { due_date: event.target.value || null })} className="w-full bg-transparent text-xs text-[#6d6e6f] outline-none" /></div>}
        {options.priority && <div className="flex items-center border-l border-[#edeae9] px-2 dark:border-[#3d3e40]"><select aria-label={`Priority for ${task.title}`} value={task.priority} onChange={(event) => onUpdate(task, { priority: event.target.value })} className={`w-full rounded px-2 py-1 text-xs font-semibold outline-none ${priorityClass(task.priority)}`}><option value="low">Low</option><option value="medium">Medium</option><option value="high">High</option><option value="urgent">Urgent</option></select></div>}
        {options.status && <div className="flex items-center border-l border-[#edeae9] px-2 dark:border-[#3d3e40]"><select aria-label={`Status for ${task.title}`} value={task.status} onChange={(event) => onUpdate(task, { status: event.target.value })} className={`w-full rounded px-2 py-1 text-xs font-semibold outline-none ${statusClass(task.status)}`}><option value="not_started">Not started</option><option value="in_progress">In progress</option><option value="blocked">Blocked</option><option value="complete">Done</option></select></div>}
        {options.createdBy && <div className="flex min-w-0 items-center gap-1.5 border-l border-[#edeae9] px-2 text-xs text-[#6d6e6f] dark:border-[#3d3e40] dark:text-[#a2a0a2]">{task.creator ? <><Avatar name={task.creator.name} src={task.creator.avatar_url} size="xs" /><span className="truncate" title={task.creator.name}>{task.creator.name}</span></> : <span>—</span>}</div>}
        {options.tags && <div className="flex min-w-0 items-center gap-1 overflow-hidden border-l border-[#edeae9] px-2 dark:border-[#3d3e40]" title={(task.tags ?? []).map((tag) => tag.name).join(', ')}>{(task.tags ?? []).map((tag) => <TagChip key={tag.id} tag={tag} />)}</div>}
    </div>;
}

function InlineAddTask({ onCreate, compact = false }: { onCreate: (title: string) => Promise<void>; compact?: boolean }) {
    const [editing, setEditing] = useState(false);
    const [title, setTitle] = useState('');

    async function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        await onCreate(title);
        setTitle('');
        setEditing(false);
    }

    if (!editing) {
        return <button onClick={() => setEditing(true)} className={`flex items-center gap-2 text-sm ${compact ? 'rounded-lg border border-[#cfcbca] px-3 py-1.5 font-semibold' : 'px-14 py-2 text-[#6d6e6f]'}`}><Plus size={15} />Add task{compact && <ChevronDown size={14} />}</button>;
    }

    return <form onSubmit={submit} className={`flex items-center gap-2 ${compact ? '' : 'px-7 py-1.5'}`}><Input autoFocus value={title} onChange={(event) => setTitle(event.target.value)} placeholder="Task name" className="h-8 w-72 rounded-lg" /><Button type="submit" size="sm">Add</Button><Button type="button" size="sm" variant="ghost" onClick={() => setEditing(false)}>Cancel</Button></form>;
}

function TaskBoard({ tasks, sections, onOpen, onUpdate, onCreate }: { tasks: Task[]; sections: Section[]; onOpen: (id: number) => void; onUpdate: (task: Task, fields: Record<string, unknown>) => Promise<void>; onCreate: (title: string, isMilestone?: boolean, sectionId?: number | null) => Promise<void> }) {
    const drag = useTaskDrop(tasks, onUpdate);
    const knownSections = new Set(sections.map((section) => section.id));
    const unsectioned = tasks.filter((task) => !task.section_id || !knownSections.has(task.section_id));
    const columns: { key: string; title: string; section: Section | undefined; tasks: Task[] }[] = sections.length > 0
        ? sections.map((section) => ({ key: String(section.id), title: section.name, section, tasks: tasks.filter((task) => task.section_id === section.id) }))
        : [{ key: 'all', title: 'Tasks', section: undefined, tasks }];

    // Tasks outside every section (an interrupted import, say) still get a column instead of vanishing.
    if (sections.length > 0 && unsectioned.length > 0) {
        columns.unshift({ key: 'none', title: 'No section', section: undefined, tasks: unsectioned });
    }

    return <div className="flex min-h-[60vh] items-start gap-4 overflow-x-auto p-4 sm:p-6">
        {columns.map((column) => <section key={column.key} className={`flex max-h-[calc(100vh-15rem)] w-[300px] shrink-0 flex-col rounded-xl bg-[#f7f5f4] transition-colors dark:bg-[#292a2c] ${column.section && drag.over === column.section.id ? 'ring-2 ring-[#4573d2]/50' : ''}`} {...(column.section ? drag.target(column.section.id) : {})}>
            <h2 className="flex items-center gap-2 px-3 pt-3 pb-2 text-sm font-semibold"><span className="truncate">{column.title}</span><span className="text-xs font-normal text-[#8b8c8d]">{column.tasks.length}</span>{column.section?.completes_tasks && <span title="Tasks moved here are marked complete"><CheckCircle2 size={14} className="text-[#00a88b]" /></span>}</h2>
            <div className="grid min-h-0 auto-rows-max gap-2 overflow-y-auto px-3 pb-2">
                {column.tasks.map((task) => <BoardCard key={task.id} task={task} onOpen={onOpen} onUpdate={onUpdate} />)}
            </div>
            <div className="px-1 pb-2"><InlineAddTask onCreate={(title) => onCreate(title, false, column.section?.id ?? null)} /></div>
        </section>)}
    </div>;
}

/**
 * A board card: optional image cover, completion toggle, title, priority, then assignee, due date and counts.
 */
function BoardCard({ task, onOpen, onUpdate }: { task: Task; onOpen: (id: number) => void; onUpdate: (task: Task, fields: Record<string, unknown>) => Promise<void> }) {
    const done = task.status === 'complete';
    const today = new Date().toISOString().slice(0, 10);
    const late = !done && task.due_date !== null && task.due_date < today;

    return <article draggable onDragStart={(event) => startTaskDrag(event, task)} onClick={() => onOpen(task.id)} className="cursor-grab overflow-hidden rounded-lg border border-[#edeae9] bg-white text-sm shadow-sm transition hover:border-[#cfcbca] hover:shadow-md active:cursor-grabbing dark:border-[#3d3e40] dark:bg-[#1e1f21] dark:hover:border-[#565557]">
        {task.cover_url && <img src={task.cover_url} alt="" loading="lazy" draggable={false} className="block max-h-44 w-full bg-[#f1f0ef] object-cover object-top dark:bg-[#2a2b2d]" onError={(event) => { event.currentTarget.style.display = 'none'; }} />}
        <div className="grid gap-2.5 p-3">
            <div className="flex items-start gap-2"><button aria-label={`${done ? 'Reopen' : 'Complete'} ${task.title}`} onClick={(event) => { event.stopPropagation(); void onUpdate(task, { status: done ? 'not_started' : 'complete' }); }} className={`mt-0.5 grid size-4 shrink-0 place-items-center rounded-full border ${done ? 'border-[#00a88b] bg-[#00a88b] text-white' : 'border-[#8b8c8d] hover:border-[#00a88b]'}`}>{done && <Check size={11} />}</button><span className={`min-w-0 break-words leading-snug ${done ? 'text-[#8b8c8d]' : ''}`}>{task.title}</span></div>
            {task.priority !== 'low' && <span className={`w-fit rounded px-1.5 py-0.5 text-[11px] font-semibold capitalize ${priorityClass(task.priority)}`}>{task.priority}</span>}
            <div className="flex items-center gap-2 text-xs text-[#6d6e6f] dark:text-[#a2a0a2]">
                {task.assignee
                    ? <Avatar name={task.assignee.name} src={task.assignee.avatar_url} size="sm" />
                    : <span title="Unassigned" className="grid size-6 shrink-0 place-items-center rounded-full border border-dashed border-[#a2a0a2]"><Users size={11} /></span>}
                {task.due_date && <span className={late ? 'font-semibold text-[#c92f54]' : ''}>{new Date(`${task.due_date}T00:00:00`).toLocaleDateString(undefined, { month: 'short', day: 'numeric' })}</span>}
                <span className="ml-auto flex items-center gap-2.5">
                    {(task.subtasks_count ?? 0) > 0 && <span title="Subtasks" className="flex items-center gap-0.5"><ListChecks size={13} />{task.subtasks_count}</span>}
                    {(task.comments_count ?? 0) > 0 && <span title="Comments" className="flex items-center gap-0.5"><MessageSquare size={13} />{task.comments_count}</span>}
                    {(task.attachments_count ?? 0) > 0 && <span title="Attachments" className="flex items-center gap-0.5"><Paperclip size={13} />{task.attachments_count}</span>}
                </span>
            </div>
        </div>
    </article>;
}

function TaskTimeline({ tasks, onOpen }: { tasks: Task[]; onOpen: (id: number) => void }) {
    return <div className="grid gap-3 p-6 stagger-children">{tasks.map((task, index) => <button key={task.id} onClick={() => onOpen(task.id)} className="grid grid-cols-[180px_1fr] items-center gap-4 text-left"><span className="truncate text-sm">{task.title}</span><span className="relative h-8 rounded bg-[#f1f0ef] dark:bg-[#292a2c]"><span className="absolute top-1 h-6 rounded bg-[#4573d2]" style={{ left: `${(index * 9) % 55}%`, width: `${20 + (index % 3) * 8}%` }} /></span></button>)}</div>;
}

function TaskCalendar({ tasks, onOpen }: { tasks: Task[]; onOpen: (id: number) => void }) {
    return <div className="grid gap-3 p-6 stagger-children sm:grid-cols-2 xl:grid-cols-3">{tasks.map((task) => <button key={task.id} onClick={() => onOpen(task.id)} className="rounded-xl border border-[#edeae9] p-4 text-left dark:border-[#3d3e40]"><CalendarDays size={17} className="mb-3 text-[#4573d2]" /><strong className="block text-sm">{task.title}</strong><span className="mt-1 block text-xs text-[#6d6e6f]">{task.due_date ?? 'No due date'}</span></button>)}</div>;
}

function ProjectDashboard({ tasks }: { tasks: Task[] }) {
    const complete = tasks.filter((task) => task.status === 'complete').length;
    return <div className="grid gap-4 p-6 stagger-children sm:grid-cols-3"><Stat label="Total tasks" value={tasks.length} /><Stat label="Completed" value={complete} /><Stat label="In progress" value={tasks.filter((task) => task.status === 'in_progress').length} /><div className="sm:col-span-3 rounded-xl border border-[#edeae9] p-5 dark:border-[#3d3e40]"><h2 className="font-semibold">Progress</h2><div className="mt-4 h-3 overflow-hidden rounded-full bg-[#edeae9] dark:bg-[#3d3e40]"><div className="h-full bg-[#00a88b]" style={{ width: `${tasks.length ? (complete / tasks.length) * 100 : 0}%` }} /></div></div></div>;
}

function Stat({ label, value }: { label: string; value: number }) {
    return <div className="rounded-xl border border-[#edeae9] p-5 dark:border-[#3d3e40]"><span className="text-sm text-[#6d6e6f]">{label}</span><strong className="mt-2 block text-3xl">{value}</strong></div>;
}

function ProjectMessages({ project }: { project: Project }) {
    const [messages, setMessages] = useState<ProjectMessage[]>([]);
    const [body, setBody] = useState('');
    const [posting, setPosting] = useState(false);
    const [loaded, setLoaded] = useState(false);

    useEffect(() => {
        let active = true;
        setLoaded(false);
        request<{ data: ProjectMessage[] }>(`/api/v1/projects/${project.id}/messages`).then(({ data }) => {
            if (active) {
                setMessages(data);
                setLoaded(true);
            }
        });

        return () => { active = false; };
    }, [project.id]);

    async function post(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();

        if (!body.trim() || posting) {
            return;
        }

        setPosting(true);

        try {
            const { data } = await request<{ data: ProjectMessage }>(`/api/v1/projects/${project.id}/messages`, { method: 'POST', body: JSON.stringify({ body }) });
            setMessages((current) => [data, ...current]);
            setBody('');
        } finally {
            setPosting(false);
        }
    }

    async function remove(id: number) {
        await request(`/api/v1/projects/${project.id}/messages/${id}`, { method: 'DELETE' });
        setMessages((current) => current.filter((message) => message.id !== id));
    }

    return (
        <div className="mx-auto grid max-w-3xl gap-4 p-6">
            <form onSubmit={post} className="rounded-xl border border-[#edeae9] bg-white p-4 dark:border-[#3d3e40] dark:bg-[#1e1f21]">
                <textarea value={body} onChange={(event) => setBody(event.target.value)} rows={3} className="w-full resize-y rounded-lg border border-[#cfcbca] bg-transparent p-3 text-sm outline-none focus:border-[#4573d2]" placeholder={`Share an update with the ${project.name} team`} />
                <div className="mt-2 flex justify-end"><Button type="submit" disabled={posting || !body.trim()}>Post update</Button></div>
            </form>
            {loaded && messages.length === 0 && <p className="py-6 text-center text-sm text-[#8b8c8d]">No updates yet. Post the first one.</p>}
            <div className="grid gap-3 stagger-children">
                {messages.map((message) => (
                    <article key={message.id} className="rounded-xl border border-[#edeae9] bg-white p-4 dark:border-[#3d3e40] dark:bg-[#1e1f21]">
                        <header className="flex items-center justify-between gap-2">
                            <div className="flex items-center gap-2"><span className="grid h-8 w-8 place-items-center rounded-full bg-[#4573d2] text-xs font-semibold text-white">{(message.author?.name ?? 'U').slice(0, 1).toUpperCase()}</span><div><strong className="block text-sm">{message.author?.name ?? 'Unknown'}</strong><time className="text-xs text-[#8b8c8d]">{new Date(message.created_at).toLocaleString()}</time></div></div>
                            {message.can_delete && <button aria-label="Delete update" className="rounded-md p-1 text-[#8b8c8d] hover:bg-[#f1f1ef] hover:text-[#c53b3b] dark:hover:bg-[#2c2d2f]" onClick={() => void remove(message.id)}><Trash2 size={14} /></button>}
                        </header>
                        <p className="mt-3 whitespace-pre-wrap text-sm text-[#1e1f21] dark:text-[#e8e8e8]">{message.body}</p>
                    </article>
                ))}
            </div>
        </div>
    );
}

function taskGroups(tasks: Task[], groupBy: GroupBy, sections: Section[]): { title: string; tasks: Task[]; sectionId: number | null }[] {
    if (groupBy === 'section') {
        if (sections.length === 0) {
            return [{ title: 'Tasks', tasks, sectionId: null }];
        }

        const known = new Set(sections.map((section) => section.id));
        const groups: { title: string; tasks: Task[]; sectionId: number | null }[] = sections.map((section) => ({
            title: section.name,
            sectionId: section.id,
            tasks: tasks.filter((task) => task.section_id === section.id),
        }));
        const unsectioned = tasks.filter((task) => !task.section_id || !known.has(task.section_id));

        if (unsectioned.length > 0) {
            groups.push({ title: 'No section', sectionId: null, tasks: unsectioned });
        }

        return groups;
    }

    const labels: Record<string, string> = {
        not_started: 'Not started', in_progress: 'In progress', blocked: 'Blocked', complete: 'Completed',
        low: 'Low priority', medium: 'Medium priority', high: 'High priority', urgent: 'Urgent',
    };
    const grouped = new Map<string, Task[]>();

    tasks.forEach((task) => {
        const key = groupBy === 'assignee' ? task.assignee?.name ?? 'Unassigned' : task[groupBy];
        grouped.set(key, [...(grouped.get(key) ?? []), task]);
    });

    return [...grouped.entries()].map(([key, groupedTasks]) => ({ title: labels[key] ?? key, tasks: groupedTasks, sectionId: null }));
}

function ToolbarMenu({ open, button, children }: { open: boolean; button: ReactNode; children: ReactNode }) {
    return <div className="relative">{button}{open && <div className="absolute right-0 top-full z-30 mt-1 grid min-w-56 gap-3 rounded-xl border border-[#cfcbca] bg-white p-3 text-[#1e1f21] shadow-xl dark:border-[#4b4c4f] dark:bg-[#292a2c] dark:text-[#f5f4f3]">{children}</div>}</div>;
}

function ToolbarButton({ icon, label, active = false, onClick }: { icon: ReactNode; label: string; active?: boolean; onClick: () => void }) {
    return <button onClick={onClick} className={`flex items-center gap-1 rounded-md px-2 py-1.5 ${active ? 'bg-[#e9f2ff] font-semibold text-[#2f6fce] dark:bg-[#263a55]' : 'hover:bg-[#f1f0ef] dark:hover:bg-[#292a2c]'}`}>{icon}{label}</button>;
}

function MenuSelect({ label, value, options, onChange }: { label: string; value: string; options: [string, string][]; onChange: (value: string) => void }) {
    return <label className="grid gap-1 text-xs font-semibold"><span>{label}</span><select value={value} onChange={(event) => onChange(event.target.value)} className="h-9 rounded-lg border border-[#cfcbca] bg-white px-2 text-sm font-normal outline-none focus:border-[#4573d2] dark:border-[#4b4c4f] dark:bg-[#1e1f21]">{options.map(([optionValue, optionLabel]) => <option key={optionValue} value={optionValue}>{optionLabel}</option>)}</select></label>;
}

function MenuToggle({ label, checked, onChange }: { label: string; checked: boolean; onChange: (checked: boolean) => void }) {
    return <label className="flex items-center justify-between gap-4 text-sm"><span>{label}</span><input type="checkbox" checked={checked} onChange={(event) => onChange(event.target.checked)} className="size-4 accent-[#4573d2]" /></label>;
}

function priorityClass(priority: string): string {
    return priority === 'urgent' || priority === 'high' ? 'bg-[#ff7361] text-[#501c17]' : priority === 'medium' ? 'bg-[#f8c458] text-[#4f3700]' : 'bg-[#e8e5e4] text-[#494a4b]';
}

function statusClass(status: string): string {
    return status === 'complete' ? 'bg-[#67d7c4] text-[#173f38]' : status === 'in_progress' ? 'bg-[#9ec5ff] text-[#153d75]' : status === 'blocked' ? 'bg-[#ffb4a8] text-[#5d1f17]' : 'bg-[#e8e5e4] text-[#494a4b]';
}
