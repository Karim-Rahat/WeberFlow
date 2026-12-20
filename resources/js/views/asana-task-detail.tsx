import { useEffect, useMemo, useState, type FormEvent, type ReactNode } from 'react';
import { useEcho } from '@laravel/echo-react';
import { Activity, CalendarDays, Check, ChevronDown, Circle, ClipboardCheck, Download, Expand, Link2, LoaderCircle, MoreHorizontal, Paperclip, Play, Plus, Share2, Shrink, Square, Star, Tag as TagIcon, Timer, Trash2, UserRound, X } from 'lucide-react';
import { Button } from '../components/ui/button';
import { Input } from '../components/ui/input';
import type { JSONContent } from '@tiptap/core';
import { RichCommentEditor, RichTextView } from '../components/rich-text-editor';
import { request, type Task, type Workspace } from './planning-view';
import { TagChip, type TaskTag } from './scale-ui';

type Member = { id: number; name: string; email: string };
type Comment = { id: number; body: string; content?: JSONContent | null; author: { id: number; name: string }; created_at: string };
type Attachment = { id: number; name: string; size: number; url: string };
type ActivityItem = { id: number; event: string; actor: string | null; created_at: string };
type CustomFieldValue = { id: number; name: string; type: string; value: string | null };
type TimeEntry = { id: number; minutes: number; entry_date: string; started_at: string | null; note: string | null; user: { id: number; name: string } };
type DetailedTask = Task & {
    type: 'task' | 'approval' | 'milestone';
    approval_status: 'pending' | 'approved' | 'changes_requested' | 'rejected' | null;
    approval_decided_by: { id: number; name: string } | null;
    approval_decided_at: string | null;
    estimated_minutes: number | null;
    tracked_minutes: number;
    time_entries: TimeEntry[];
    parent_id: number | null;
    completed_at: string | null;
    project: { id: number; name: string };
    assignee: Member | null;
    subtasks: DetailedTask[];
    comments: Comment[];
    attachments: Attachment[];
    activity: ActivityItem[];
    custom_fields: CustomFieldValue[];
};

type ProjectTasks = { data: { tasks: Task[] } };

export function AsanaTaskDetail({ taskId, projectId, workspace, onClose, onChanged }: { taskId: number; projectId: number; workspace: Workspace; onClose: () => void; onChanged: () => void }) {
    const [task, setTask] = useState<DetailedTask | null>(null);
    const [members, setMembers] = useState<Member[]>([]);
    const [projectTasks, setProjectTasks] = useState<Task[]>([]);
    const [workspaceTags, setWorkspaceTags] = useState<TaskTag[]>([]);
    const [expanded, setExpanded] = useState(() => localStorage.getItem('weberflow-task-expanded') === '1');

    useEffect(() => {
        localStorage.setItem('weberflow-task-expanded', expanded ? '1' : '0');
    }, [expanded]);
    const [tab, setTab] = useState<'comments' | 'activity'>('comments');
    const [message, setMessage] = useState('');

    async function load() {
        const [{ data: taskData }, { data: memberData }, projectData, { data: tagData }] = await Promise.all([
            request<{ data: DetailedTask }>(`/api/v1/tasks/${taskId}`),
            request<{ data: Member[] }>(`/api/v1/workspaces/${workspace.id}/members`),
            request<ProjectTasks>(`/api/v1/projects/${projectId}`),
            request<{ data: TaskTag[] }>(`/api/v1/workspaces/${workspace.id}/tags`),
        ]);
        setTask(taskData);
        setMembers(memberData);
        setProjectTasks(projectData.data.tasks);
        setWorkspaceTags(tagData);
    }

    async function addTag(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const form = event.currentTarget;
        const name = String(new FormData(form).get('name') ?? '').trim();
        if (!name) return;
        await request(`/api/v1/tasks/${taskId}/tags`, { method: 'POST', body: JSON.stringify({ name }) });
        form.reset();
        await load();
        await onChanged();
        setMessage('Tag added');
    }

    async function removeTag(tagId: number) {
        await request(`/api/v1/tasks/${taskId}/tags/${tagId}`, { method: 'DELETE' });
        await load();
        await onChanged();
        setMessage('Tag removed');
    }

    useEffect(() => {
        load();
        const closeOnEscape = (event: KeyboardEvent) => {
            if (event.key === 'Escape') onClose();
        };
        document.addEventListener('keydown', closeOnEscape);
        return () => document.removeEventListener('keydown', closeOnEscape);
    }, [taskId, workspace.id]);

    useEcho<{ task_id: number }>(`workspace.${workspace.id}`, '.task.changed', (event) => {
        if (event.task_id === taskId) load();
    }, [taskId]);

    async function update(fields: Record<string, unknown>, confirmation = 'Task updated') {
        await request(`/api/v1/tasks/${taskId}`, { method: 'PATCH', body: JSON.stringify(fields) });
        await load();
        await onChanged();
        setMessage(confirmation);
    }


    async function addSubtask(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const form = event.currentTarget;
        const title = String(new FormData(form).get('title') ?? '');
        await request(`/api/v1/projects/${projectId}/tasks`, { method: 'POST', body: JSON.stringify({ title, parent_id: taskId }) });
        form.reset();
        await load();
        await onChanged();
    }

    async function upload(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const form = event.currentTarget;
        await request(`/api/v1/tasks/${taskId}/attachments`, { method: 'POST', body: new FormData(form) });
        form.reset();
        await load();
    }

    async function removeAttachment(attachmentId: number) {
        await request(`/api/v1/attachments/${attachmentId}`, { method: 'DELETE' });
        await load();
    }

    async function addDependency(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const form = event.currentTarget;
        const predecessorTaskId = Number(new FormData(form).get('predecessor_task_id'));
        await request(`/api/v1/tasks/${taskId}/dependencies`, { method: 'POST', body: JSON.stringify({ predecessor_task_id: predecessorTaskId }) });
        form.reset();
        await load();
    }

    async function removeDependency(predecessorTaskId: number) {
        await request(`/api/v1/tasks/${taskId}/dependencies`, { method: 'DELETE', body: JSON.stringify({ predecessor_task_id: predecessorTaskId }) });
        await load();
    }

    async function decide(decision: 'approved' | 'changes_requested' | 'rejected') {
        const comment = decision === 'approved' ? '' : window.prompt(decision === 'rejected' ? 'Why is this rejected? (optional)' : 'What needs to change? (optional)') ?? '';
        try {
            await request(`/api/v1/tasks/${taskId}/approval`, { method: 'POST', body: JSON.stringify({ decision, comment: comment || null }) });
            await load();
            await onChanged();
            setMessage(decision === 'approved' ? 'Approved' : decision === 'rejected' ? 'Rejected' : 'Changes requested');
        } catch (caught) {
            setMessage((caught as { message?: string }).message ?? 'Unable to record the decision');
        }
    }

    async function logTime(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const form = event.currentTarget;
        const data = new FormData(form);
        const minutes = Math.round(Number(data.get('hours') || 0) * 60) + Number(data.get('minutes') || 0);
        if (minutes <= 0) return;
        await request(`/api/v1/tasks/${taskId}/time-entries`, { method: 'POST', body: JSON.stringify({ minutes, note: data.get('note') || null }) });
        form.reset();
        await load();
        setMessage('Time logged');
    }

    async function toggleTimer(running: boolean) {
        await request(running ? '/api/v1/timer' : `/api/v1/tasks/${taskId}/timer`, { method: running ? 'DELETE' : 'POST' });
        window.dispatchEvent(new Event('weberflow:timer'));
        await load();
        setMessage(running ? 'Timer stopped and time saved' : 'Timer started');
    }

    async function removeTimeEntry(entryId: number) {
        await request(`/api/v1/time-entries/${entryId}`, { method: 'DELETE' });
        await load();
    }

    async function deleteTask() {
        if (!window.confirm('Delete this task permanently?')) return;
        await request(`/api/v1/tasks/${taskId}`, { method: 'DELETE' });
        await onChanged();
        onClose();
    }

    async function copyLink() {
        const url = new URL(window.location.href);
        url.searchParams.set('task', String(taskId));
        await navigator.clipboard.writeText(url.toString());
        setMessage('Task link copied');
    }

    async function shareTask() {
        const url = new URL(window.location.href);
        url.searchParams.set('task', String(taskId));
        if (navigator.share) {
            await navigator.share({ title: task?.title, url: url.toString() });
            return;
        }
        await copyLink();
    }

    const dependencyOptions = useMemo(() => projectTasks.filter((candidate) => candidate.id !== taskId && !task?.predecessors.some((item) => item.id === candidate.id)), [projectTasks, task?.predecessors, taskId]);

    return <div className="drawer-backdrop-enter fixed inset-0 z-50 flex justify-end bg-black/30" onMouseDown={(event) => { if (event.currentTarget === event.target) onClose(); }}>
        <aside className={`drawer-panel-enter flex h-full w-full flex-col transition-[max-width] duration-300 ${expanded ? 'max-w-full' : 'max-w-[780px]'} border-l border-[#3d3e40] bg-white shadow-2xl dark:bg-[#1e1f21]`}>
            {!task ? <div className="grid h-full place-items-center"><LoaderCircle className="animate-spin text-[#4573d2]" /></div> : <>
                <header className="flex shrink-0 items-center justify-between gap-2 border-b border-[#edeae9] px-3 py-3 sm:px-5 dark:border-[#3d3e40]">
                    <button onClick={() => update({ status: task.status === 'complete' ? 'not_started' : 'complete' }, task.status === 'complete' ? 'Task reopened' : 'Task completed')} className={`flex shrink-0 items-center gap-2 whitespace-nowrap rounded-md border px-3 py-1.5 text-sm font-semibold ${task.status === 'complete' ? 'border-[#00a88b] bg-[#e8f7f2] text-[#147d64] dark:bg-[#123c4b] dark:text-[#74c9e2]' : 'border-[#cfcbca] hover:bg-[#f7f5f4] dark:border-[#565557] dark:hover:bg-[#292a2c]'}`}><span className={`grid size-4 place-items-center rounded-full border ${task.status === 'complete' ? 'border-[#00a88b] bg-[#00a88b] text-white' : 'border-[#8b8c8d]'}`}>{task.status === 'complete' && <Check size={11} />}</span>{task.status === 'complete' ? 'Completed' : 'Mark complete'}</button>
                    <div className="flex min-w-0 items-center gap-0.5 sm:gap-1"><Button size="sm" variant="outline" aria-label="Share task" className="max-sm:size-9 max-sm:px-0" onClick={shareTask}><Share2 size={14} /><span className="max-sm:hidden">Share</span></Button><Button size="icon" variant="ghost" aria-label="Copy task link" onClick={copyLink}><Link2 size={17} /></Button><Button size="icon" variant="ghost" aria-label={expanded ? 'Collapse task' : 'Expand task'} title={expanded ? 'Collapse task' : 'Expand task'} aria-pressed={expanded} className="max-sm:hidden" onClick={() => setExpanded(!expanded)}>{expanded ? <Shrink size={17} /> : <Expand size={17} />}</Button><Button size="icon" variant="ghost" aria-label="More task actions"><MoreHorizontal size={18} /></Button><Button size="icon" variant="ghost" aria-label="Close task" onClick={onClose}><X size={19} /></Button></div>
                </header>

                <div className="min-h-0 flex-1 overflow-y-auto">
                    <div className={`drawer-content-enter mx-auto grid ${expanded ? 'max-w-[960px]' : 'max-w-[690px]'} grid-cols-[minmax(0,1fr)] gap-7 px-4 py-6 sm:px-8 sm:py-7`}>
                        {message && <div className="flex items-center gap-2 rounded-lg bg-[#e8f7f2] px-3 py-2 text-sm text-[#147d64] dark:bg-[#123c4b] dark:text-[#74c9e2]"><Check size={15} />{message}</div>}
                        {task.type === 'approval' && <ApprovalBanner task={task} onDecide={decide} />}
                        <textarea key={`${task.id}-${task.title}`} rows={1} defaultValue={task.title} onKeyDown={(event) => { if (event.key === 'Enter') { event.preventDefault(); event.currentTarget.blur(); } }} onBlur={(event) => { if (event.target.value.trim() && event.target.value !== task.title) update({ title: event.target.value.trim() }, 'Title updated'); }} className="field-sizing-content w-full resize-none bg-transparent text-xl font-semibold leading-snug outline-none placeholder:text-[#a2a0a2] sm:text-2xl" aria-label="Task title" />

                        <section className="grid gap-1 text-sm">
                            <DetailRow label="Assignee" icon={<UserRound size={17} />}><select value={task.assignee?.id ?? ''} onChange={(event) => update({ assignee_id: event.target.value ? Number(event.target.value) : null }, 'Assignee updated')} className="w-full bg-transparent py-2 outline-none"><option value="">No assignee</option>{members.map((member) => <option key={member.id} value={member.id}>{member.name}</option>)}</select></DetailRow>
                            <DetailRow label="Start date" icon={<CalendarDays size={17} />}><input type="date" value={task.start_date ?? ''} onChange={(event) => update({ start_date: event.target.value || null }, 'Start date updated')} className="w-full bg-transparent py-2 outline-none" /></DetailRow>
                            <DetailRow label="Due date" icon={<CalendarDays size={17} />}><input type="date" value={task.due_date ?? ''} onChange={(event) => update({ due_date: event.target.value || null }, 'Due date updated')} className="w-full bg-transparent py-2 outline-none" /></DetailRow>
                            <DetailRow label="Dependencies" icon={<Link2 size={17} />}><div className="flex flex-wrap gap-2 py-2">{task.predecessors.map((predecessor) => <button key={predecessor.id} onClick={() => removeDependency(predecessor.id)} className="rounded-md bg-[#f1f0ef] px-2 py-1 text-xs dark:bg-[#323234]">{predecessor.title} ×</button>)}<form className="flex min-w-48 flex-1 gap-2" onSubmit={addDependency}><select name="predecessor_task_id" required className="min-w-0 flex-1 bg-transparent outline-none"><option value="">Add dependencies</option>{dependencyOptions.map((candidate) => <option key={candidate.id} value={candidate.id}>{candidate.title}</option>)}</select><button aria-label="Add dependency" className="text-[#4573d2]"><Plus size={17} /></button></form></div></DetailRow>
                            <DetailRow label="Project" icon={<Circle size={17} />}><div className="flex items-center gap-2 py-2"><span className="size-3 rounded bg-[#a66dd4]" /><strong>{task.project.name}</strong><span className="text-[#6d6e6f]">Planning</span><ChevronDown size={14} /></div></DetailRow>
                            <DetailRow label="Priority" icon={<Star size={17} />}><select value={task.priority} onChange={(event) => update({ priority: event.target.value }, 'Priority updated')} className={`my-1 rounded px-2 py-1 text-xs font-semibold outline-none ${priorityClass(task.priority)}`}><option value="low">Low</option><option value="medium">Medium</option><option value="high">High</option><option value="urgent">Urgent</option></select></DetailRow>
                            <DetailRow label="Status" icon={<Circle size={17} />}><select value={task.status} onChange={(event) => update({ status: event.target.value }, 'Status updated')} className={`my-1 rounded px-2 py-1 text-xs font-semibold outline-none ${statusClass(task.status)}`}><option value="not_started">Not started</option><option value="in_progress">In progress</option><option value="blocked">Blocked</option><option value="complete">Done</option></select></DetailRow>
                            <DetailRow label="Tags" icon={<TagIcon size={17} />}><div className="flex flex-wrap items-center gap-1.5 py-2">{(task.tags ?? []).map((tag) => <TagChip key={tag.id} tag={tag} onRemove={() => void removeTag(tag.id)} />)}<form className="flex min-w-36 flex-1 gap-2" onSubmit={addTag}><input name="name" list={`tag-options-${task.id}`} maxLength={100} placeholder="Add tag" aria-label="Add tag" className="min-w-0 flex-1 bg-transparent py-1 outline-none" /><datalist id={`tag-options-${task.id}`}>{workspaceTags.filter((tag) => !(task.tags ?? []).some((current) => current.id === tag.id)).map((tag) => <option key={tag.id} value={tag.name} />)}</datalist><button aria-label="Add tag" className="text-[#4573d2]"><Plus size={17} /></button></form></div></DetailRow>
                            <DetailRow label="Created by" icon={<UserRound size={17} />}><div className="py-2">{task.creator?.name ?? '—'}{task.created_at && <span className="ml-2 text-xs text-[#8b8c8d]">{new Date(task.created_at).toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' })}</span>}</div></DetailRow>
                            <DetailRow label="Task type" icon={<ClipboardCheck size={17} />}><select value={task.type} onChange={(event) => update({ type: event.target.value, is_milestone: event.target.value === 'milestone' }, 'Task type updated')} className="w-full bg-transparent py-2 outline-none"><option value="task">Task</option><option value="approval">Approval</option><option value="milestone">Milestone</option></select></DetailRow>
                            <DetailRow label="Estimate" icon={<Timer size={17} />}><div className="flex items-center gap-2 py-1"><input key={`${task.id}-${task.estimated_minutes}`} type="number" min={0} step={0.25} defaultValue={task.estimated_minutes ? task.estimated_minutes / 60 : ''} placeholder="Hours" onBlur={(event) => { const minutes = event.target.value ? Math.round(Number(event.target.value) * 60) : null; if (minutes !== task.estimated_minutes) update({ estimated_minutes: minutes }, 'Estimate updated'); }} className="w-24 bg-transparent py-1 outline-none" /><span className="text-xs">hours</span></div></DetailRow>
                            <DetailRow label="Repeat" icon={<Activity size={17} />}><select value={task.recurrence ?? ''} onChange={(event) => update({ recurrence: event.target.value || null }, 'Recurrence updated')} className="w-full bg-transparent py-2 outline-none"><option value="">Does not repeat</option><option value="daily">Daily</option><option value="weekly">Weekly</option><option value="monthly">Monthly</option></select></DetailRow>
                        </section>

                        {task.custom_fields.length > 0 && <section><h3 className="mb-3 text-sm font-semibold">Custom fields</h3><div className="grid gap-2 sm:grid-cols-2">{task.custom_fields.map((field) => <label key={field.id} className="grid gap-1 text-xs text-[#6d6e6f]"><span>{field.name}</span><Input defaultValue={field.value ?? ''} type={field.type === 'number' ? 'number' : field.type === 'date' ? 'date' : 'text'} onBlur={(event) => update({ custom_fields: Object.fromEntries(task.custom_fields.map((item) => [item.id, item.id === field.id ? event.target.value : item.value])) }, `${field.name} updated`)} className="h-9 rounded-lg" /></label>)}</div></section>}

                        <section><h3 className="mb-3 text-sm font-semibold">Description</h3><textarea key={`${task.id}-${task.description}`} defaultValue={task.description ?? ''} onBlur={(event) => { if (event.target.value !== (task.description ?? '')) update({ description: event.target.value || null }, 'Description updated'); }} rows={3} placeholder="Add details, steps to reproduce, expected results, or links…" className="field-sizing-content min-h-24 w-full resize-none rounded-lg border border-transparent bg-transparent p-3 text-sm leading-6 outline-none hover:border-[#cfcbca] focus:border-[#4573d2] dark:hover:border-[#565557]" /></section>

                        <section><div className="mb-2 flex items-center justify-between"><h3 className="text-sm font-semibold">Subtasks <span className="ml-1 text-[#6d6e6f]">{task.subtasks.length}</span></h3><SlidersHorizontalIcon /></div><div className="border-y border-[#edeae9] dark:border-[#3d3e40]">{task.subtasks.map((subtask) => <div key={subtask.id} className="flex items-center gap-3 border-b border-[#edeae9] px-2 py-2 last:border-0 dark:border-[#3d3e40]"><button aria-label={`Complete ${subtask.title}`} onClick={() => request(`/api/v1/tasks/${subtask.id}`, { method: 'PATCH', body: JSON.stringify({ status: subtask.status === 'complete' ? 'not_started' : 'complete' }) }).then(load)} className={`grid size-4 place-items-center rounded-full border ${subtask.status === 'complete' ? 'border-[#00a88b] bg-[#00a88b] text-white' : 'border-[#8b8c8d]'}`}>{subtask.status === 'complete' && <Check size={11} />}</button><button onClick={() => setMessage(`Open subtask “${subtask.title}” from the project list`)} className="min-w-0 flex-1 truncate text-left text-sm">{subtask.title}</button><span className="text-xs text-[#6d6e6f]">{subtask.due_date ?? 'No date'}</span></div>)}</div><form className="mt-2 flex gap-2" onSubmit={addSubtask}><Input name="title" required placeholder="Add subtask" className="h-9 rounded-lg border-transparent bg-transparent hover:border-[#cfcbca]" /><Button type="submit" size="sm" variant="ghost"><Plus size={15} />Add</Button></form></section>

                        <TimeTracking task={task} onLog={logTime} onToggleTimer={toggleTimer} onRemove={removeTimeEntry} />

                        <section><div className="mb-3 flex items-center gap-2"><h3 className="text-sm font-semibold">Attachments</h3><label className="grid size-7 place-items-center rounded-md hover:bg-[#f1f0ef] dark:hover:bg-[#292a2c]"><Plus size={16} /><input form="task-attachment-form" name="file" type="file" className="hidden" onChange={(event) => event.currentTarget.form?.requestSubmit()} /></label></div><div className="grid gap-2 sm:grid-cols-2">{task.attachments.map((file) => <div key={file.id} className="flex items-center gap-3 rounded-lg border border-[#edeae9] p-3 dark:border-[#3d3e40]"><Paperclip size={17} className="text-[#6d6e6f]" /><a href={file.url} className="min-w-0 flex-1 truncate text-sm font-semibold">{file.name}</a><a href={file.url} aria-label={`Download ${file.name}`}><Download size={15} /></a><button aria-label={`Delete ${file.name}`} onClick={() => removeAttachment(file.id)}><X size={15} /></button></div>)}</div><form id="task-attachment-form" onSubmit={upload} className="hidden" /></section>

                        <section><div className="flex items-center justify-between border-b border-[#edeae9] dark:border-[#3d3e40]"><div className="flex gap-1"><button onClick={() => setTab('comments')} className={`px-3 py-2 text-sm font-semibold ${tab === 'comments' ? 'border-b-2 border-[#4573d2] text-[#4573d2]' : 'text-[#6d6e6f]'}`}>Comments</button><button onClick={() => setTab('activity')} className={`px-3 py-2 text-sm font-semibold ${tab === 'activity' ? 'border-b-2 border-[#4573d2] text-[#4573d2]' : 'text-[#6d6e6f]'}`}>All activity</button></div><span className="text-xs text-[#6d6e6f]">Oldest</span></div>
                            <div className="grid gap-4 py-4">{tab === 'comments' ? task.comments.map((comment) => <article key={comment.id} className="flex gap-3"><Avatar name={comment.author.name} /><div className="min-w-0 flex-1"><p className="text-sm"><strong>{comment.author.name}</strong> <span className="text-xs text-[#6d6e6f]">{new Date(comment.created_at).toLocaleString()}</span></p><div className="mt-1">{comment.content ? <RichTextView content={comment.content} /> : <p className="whitespace-pre-wrap text-sm leading-6">{comment.body}</p>}</div></div></article>) : task.activity.map((item) => <article key={item.id} className="flex gap-3"><Avatar name={item.actor ?? 'System'} /><p className="text-sm"><strong>{item.actor ?? 'System'}</strong> {activityText(item.event)} <span className="text-xs text-[#6d6e6f]">{new Date(item.created_at).toLocaleString()}</span></p></article>)}</div>
                        </section>

                        <button onClick={deleteTask} className="flex w-fit items-center gap-2 text-sm font-semibold text-[#b43232]"><Trash2 size={16} />Delete task</button>
                    </div>
                </div>

                <CommentComposer taskId={taskId} members={members} onPosted={async () => { await load(); setTab('comments'); }} onAttached={load} />
            </>}
        </aside>
    </div>;
}

function ApprovalBanner({ task, onDecide }: { task: DetailedTask; onDecide: (decision: 'approved' | 'changes_requested' | 'rejected') => void }) {
    const decided = task.approval_status && task.approval_status !== 'pending';
    const tone = task.approval_status === 'approved' ? 'border-[#00a88b] bg-[#e8f7f2] dark:bg-[#123c4b]' : task.approval_status === 'rejected' ? 'border-[#e8705f] bg-[#fdeceb] dark:bg-[#3d2220]' : task.approval_status === 'changes_requested' ? 'border-[#f1bd6c] bg-[#fdf3e1] dark:bg-[#3b2f17]' : 'border-[#cfcbca] bg-[#f7f5f4] dark:border-[#565557] dark:bg-[#292a2c]';
    const label = { pending: 'Waiting for approval', approved: 'Approved', changes_requested: 'Changes requested', rejected: 'Rejected' }[task.approval_status ?? 'pending'];

    return <div className={`flex flex-wrap items-center justify-between gap-3 rounded-xl border px-4 py-3 ${tone}`}>
        <div className="flex items-center gap-2 text-sm"><ClipboardCheck size={17} /><div><strong className="block">{label}</strong><small className="text-[#6d6e6f] dark:text-[#c7c4c2]">{decided && task.approval_decided_by ? `${task.approval_decided_by.name} · ${new Date(task.approval_decided_at ?? '').toLocaleString()}` : task.assignee ? `Approver: ${task.assignee.name}` : 'Assign an approver to request a decision'}</small></div></div>
        <div className="flex flex-wrap gap-2"><Button size="sm" onClick={() => onDecide('approved')}><Check size={14} />Approve</Button><Button size="sm" variant="outline" onClick={() => onDecide('changes_requested')}>Request changes</Button><Button size="sm" variant="ghost" onClick={() => onDecide('rejected')}>Reject</Button></div>
    </div>;
}

function TimeTracking({ task, onLog, onToggleTimer, onRemove }: { task: DetailedTask; onLog: (event: FormEvent<HTMLFormElement>) => void; onToggleTimer: (running: boolean) => void; onRemove: (entryId: number) => void }) {
    const running = task.time_entries.find((entry) => entry.started_at);
    const estimate = task.estimated_minutes ?? 0;
    const percent = estimate ? Math.min(100, Math.round((task.tracked_minutes / estimate) * 100)) : 0;

    return <section>
        <div className="mb-3 flex items-center justify-between"><h3 className="flex items-center gap-2 text-sm font-semibold"><Timer size={16} />Time tracking</h3><Button size="sm" variant={running ? 'outline' : 'ghost'} onClick={() => onToggleTimer(Boolean(running))}>{running ? <><Square size={12} fill="currentColor" />Stop timer</> : <><Play size={13} />Start timer</>}</Button></div>
        <div className="mb-3 rounded-lg bg-[#f7f5f4] p-3 text-sm dark:bg-[#292a2c]"><div className="flex justify-between"><span><strong>{formatDuration(task.tracked_minutes)}</strong> tracked</span><span className="text-[#6d6e6f]">{estimate ? `of ${formatDuration(estimate)} estimated` : 'No estimate'}</span></div>{estimate > 0 && <div className="mt-2 h-1.5 overflow-hidden rounded-full bg-[#e8e5e4] dark:bg-[#3d3e40]"><div className={`h-full ${task.tracked_minutes > estimate ? 'bg-[#e8705f]' : 'bg-[#4573d2]'}`} style={{ width: `${percent}%` }} /></div>}{running && <p className="mt-2 text-xs text-[#4573d2]">Timer running since {new Date(running.started_at ?? '').toLocaleTimeString()}</p>}</div>
        <form className="flex flex-wrap gap-2" onSubmit={onLog}><Input name="hours" type="number" min={0} step={0.25} placeholder="Hours" className="h-9 w-24 rounded-lg" /><Input name="minutes" type="number" min={0} max={59} placeholder="Min" className="h-9 w-20 rounded-lg" /><Input name="note" placeholder="What did you work on?" className="h-9 min-w-40 flex-1 rounded-lg" /><Button type="submit" size="sm" variant="outline"><Plus size={14} />Log</Button></form>
        {task.time_entries.filter((entry) => !entry.started_at).length > 0 && <div className="mt-3 divide-y divide-[#edeae9] text-sm dark:divide-[#3d3e40]">{task.time_entries.filter((entry) => !entry.started_at).map((entry) => <div key={entry.id} className="flex items-center gap-3 py-2"><span className="w-16 font-semibold tabular-nums">{formatDuration(entry.minutes)}</span><span className="min-w-0 flex-1 truncate text-[#6d6e6f]">{entry.note ?? 'No note'} · {entry.user.name}</span><span className="text-xs text-[#6d6e6f]">{entry.entry_date}</span><button aria-label="Delete time entry" onClick={() => onRemove(entry.id)} className="text-[#8b8c8d] hover:text-[#b43232]"><X size={14} /></button></div>)}</div>}
    </section>;
}

function formatDuration(minutes: number): string {
    const hours = Math.floor(minutes / 60);
    const rest = minutes % 60;
    return hours ? `${hours}h${rest ? ` ${rest}m` : ''}` : `${rest}m`;
}

/**
 * The comment box at the bottom of the task panel. Images and files picked in it are attached to the task and linked from the comment.
 */
function CommentComposer({ taskId, members, onPosted, onAttached }: { taskId: number; members: Member[]; onPosted: () => Promise<void>; onAttached: () => Promise<void> }) {
    async function upload(file: File) {
        const form = new FormData();
        form.append('file', file);
        const { data } = await request<{ data: { id: number; name: string } }>(`/api/v1/tasks/${taskId}/attachments`, { method: 'POST', body: form });
        await onAttached();
        return { url: `/api/v1/attachments/${data.id}`, name: data.name };
    }

    async function post(comment: { body: string; content: JSONContent }) {
        await request(`/api/v1/tasks/${taskId}/comments`, { method: 'POST', body: JSON.stringify(comment) });
        await onPosted();
    }

    return <div className="shrink-0 border-t border-[#edeae9] bg-white p-4 dark:border-[#3d3e40] dark:bg-[#1e1f21]">
        <div className="mx-auto max-w-[690px]"><RichCommentEditor members={members} placeholder="Add a comment or @mention a teammate" onSubmit={post} onUpload={upload} /></div>
    </div>;
}

function DetailRow({ label, icon, children }: { label: string; icon: ReactNode; children: ReactNode }) {
    return <div className="grid grid-cols-[118px_minmax(0,1fr)] items-center sm:grid-cols-[130px_minmax(0,1fr)] border-b border-transparent"><span className="flex items-center gap-2 py-2 font-semibold">{icon}{label}</span><div className="min-w-0 text-[#6d6e6f] dark:text-[#c7c4c2]">{children}</div></div>;
}

function Avatar({ name }: { name: string }) {
    return <span className="grid size-7 shrink-0 place-items-center rounded-full bg-[#e8e5e4] text-[10px] font-bold text-[#494a4b]">{name.split(' ').map((part) => part[0]).join('').slice(0, 2).toUpperCase()}</span>;
}

function SlidersHorizontalIcon() {
    return <button aria-label="Subtask options" className="text-[#6d6e6f]"><MoreHorizontal size={17} /></button>;
}

function priorityClass(priority: string): string {
    return priority === 'urgent' || priority === 'high' ? 'bg-[#ff7361] text-[#501c17]' : priority === 'medium' ? 'bg-[#f8c458] text-[#4f3700]' : 'bg-[#e8e5e4] text-[#494a4b]';
}

function statusClass(status: string): string {
    return status === 'complete' ? 'bg-[#67d7c4] text-[#173f38]' : status === 'in_progress' ? 'bg-[#9ec5ff] text-[#153d75]' : status === 'blocked' ? 'bg-[#ffb4a8] text-[#5d1f17]' : 'bg-[#e8e5e4] text-[#494a4b]';
}

function activityText(event: string | null | undefined): string {
    const labels: Record<string, string> = { 'task.created': 'created this task', 'task.updated': 'updated this task', 'comment.created': 'commented', 'attachment.created': 'added an attachment', 'dependency.created': 'added a dependency', 'dependency.deleted': 'removed a dependency', 'rule.applied': 'ran a project rule', 'approval.approved': 'approved this task', 'approval.changes_requested': 'requested changes', 'approval.rejected': 'rejected this task' };
    const normalizedEvent = event ?? 'activity.updated';
    return labels[normalizedEvent] ?? normalizedEvent.replaceAll('.', ' ');
}
