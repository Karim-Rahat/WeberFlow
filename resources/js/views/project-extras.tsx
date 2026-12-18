import { useEffect, useState, type FormEvent } from 'react';
import { Globe2, Lock, Plus, Trash2, UserPlus, Zap } from 'lucide-react';
import { Button } from '../components/ui/button';
import { Input } from '../components/ui/input';
import { request } from './planning-view';
import { TeamLetter } from './team-view';
import { Avatar, Notice, ProgressBar, StatusPill, errorMessage, formValues, statusOptions, textareaClass, type StatusUpdate } from './scale-ui';

export type ProjectMember = { id: number; name: string; email: string; role: 'editor' | 'commenter' | 'viewer' };
export type ProjectDetails = {
    id: number;
    name: string;
    description: string | null;
    status: string | null;
    privacy?: 'workspace' | 'private';
    team_id?: number | null;
    owner_id?: number;
    members?: ProjectMember[];
    sections?: { id: number; name: string; completes_tasks?: boolean }[];
    tasks?: { status: string }[];
};
type WorkspaceMember = { id: number; name: string; email: string };
type ProjectTeam = { id: number; name: string; members_count: number; role: ProjectMember['role'] };
type ProjectTeams = { data: ProjectTeam[]; available: Omit<ProjectTeam, 'role'>[] };
type Rule = { id: number; name: string; trigger: string; trigger_value: string | null; action: string; action_value: string | null; is_active: boolean; run_count: number; last_run_at: string | null };

const fieldClass = 'h-9 rounded-lg border border-[#cfcbca] bg-transparent px-2 text-sm outline-none focus:border-[#4573d2] dark:border-[#565557] dark:bg-[#1e1f21]';

/**
 * Project overview: description, status updates, privacy and who has access.
 */
export function ProjectOverview({ project, members, canManage, onChanged }: { project: ProjectDetails; members: WorkspaceMember[]; canManage: boolean; onChanged: () => Promise<void> }) {
    const [updates, setUpdates] = useState<StatusUpdate[]>([]);
    const [error, setError] = useState('');
    const [teams, setTeams] = useState<ProjectTeams>({ data: [], available: [] });

    useEffect(() => {
        request<ProjectTeams>(`/api/v1/projects/${project.id}/teams`).then(setTeams).catch(() => setTeams({ data: [], available: [] }));
    }, [project.id]);

    async function loadUpdates() {
        const { data } = await request<{ data: StatusUpdate[] }>(`/api/v1/projects/${project.id}/status-updates`);
        setUpdates(data);
    }

    useEffect(() => {
        void loadUpdates();
    }, [project.id]);

    async function run(action: () => Promise<unknown>, fallback: string) {
        setError('');
        try {
            await action();
            await onChanged();
        } catch (caught) {
            setError(errorMessage(caught, fallback));
        }
    }

    async function postUpdate(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const form = event.currentTarget;
        await run(() => request(`/api/v1/projects/${project.id}/status-updates`, { method: 'POST', body: JSON.stringify(formValues(form)) }), 'Unable to post the update.');
        form.reset();
        await loadUpdates();
    }

    async function addMember(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const form = event.currentTarget;
        const { who, role } = formValues(form) as { who: string; role: string };
        const [kind, id] = who.split(':');
        if (kind === 'team') {
            await changeTeams(() => request<ProjectTeams>(`/api/v1/projects/${project.id}/teams`, { method: 'POST', body: JSON.stringify({ team_id: Number(id), role }) }), 'Unable to share the project with the team.');
        } else {
            await run(() => request(`/api/v1/projects/${project.id}/members`, { method: 'POST', body: JSON.stringify({ user_id: Number(id), role }) }), 'Unable to share the project.');
        }
        form.reset();
    }

    async function changeTeams(action: () => Promise<unknown>, failure: string) {
        setError('');
        try {
            await action();
            setTeams(await request<ProjectTeams>(`/api/v1/projects/${project.id}/teams`));
            await onChanged();
        } catch (caught) {
            setError(errorMessage(caught, failure));
        }
    }

    const total = project.tasks?.length ?? 0;
    const done = project.tasks?.filter((task) => task.status === 'complete').length ?? 0;
    const shared = new Set((project.members ?? []).map((member) => member.id));
    const roleOptions = <><option value="editor">Editor</option><option value="commenter">Commenter</option><option value="viewer">Viewer</option></>;
    const nobodyAdded = (project.members ?? []).length === 0 && teams.data.length === 0;

    return <div className="@container"><div className="mx-auto grid max-w-5xl gap-6 p-6 @3xl:grid-cols-[minmax(0,1fr)_300px]">
        <div className="grid content-start gap-6">
            <Notice message={error} error />
            <section><h2 className="mb-2 text-sm font-semibold">Project description</h2><textarea key={project.description} defaultValue={project.description ?? ''} disabled={!canManage} onBlur={(event) => { if (event.target.value !== (project.description ?? '')) void run(() => request(`/api/v1/projects/${project.id}`, { method: 'PATCH', body: JSON.stringify({ description: event.target.value || null }) }), 'Unable to save the description.'); }} rows={4} placeholder="What is this project about? Add goals, scope and links." className="w-full resize-y rounded-lg border border-transparent bg-transparent p-3 text-sm leading-6 outline-none hover:border-[#cfcbca] focus:border-[#4573d2]" /></section>
            <section><div className="mb-3 flex items-center justify-between"><h2 className="text-sm font-semibold">Status updates</h2><StatusPill status={project.status} /></div>
                <form className="mb-4 grid gap-2 rounded-xl border border-[#edeae9] p-3 dark:border-[#3d3e40]" onSubmit={postUpdate}><div className="grid gap-2 sm:grid-cols-[150px_1fr]"><select name="status" defaultValue={project.status ?? 'on_track'} className={fieldClass}>{statusOptions.map(([value, label]) => <option key={value} value={value}>{label}</option>)}</select><Input name="title" required placeholder="Summary, e.g. Design review moved to Friday" className="h-9 rounded-lg" /></div><textarea name="body" rows={3} className={textareaClass} placeholder="Progress, risks and what is next" /><Button type="submit" size="sm" className="justify-self-end">Post update</Button></form>
                <div className="grid gap-3">{updates.map((update) => <article key={update.id} className="rounded-xl border border-[#edeae9] p-4 dark:border-[#3d3e40]"><div className="flex items-center justify-between gap-2"><strong className="text-sm">{update.title}</strong><StatusPill status={update.status} /></div>{update.body && <p className="mt-2 whitespace-pre-wrap text-sm leading-6">{update.body}</p>}<p className="mt-2 text-xs text-[#6d6e6f]">{update.author.name} · {new Date(update.created_at).toLocaleString()}</p></article>)}{updates.length === 0 && <p className="text-sm text-[#6d6e6f]">No status updates yet. Post one to keep stakeholders informed.</p>}</div>
            </section>
        </div>
        <aside className="grid content-start gap-5">
            <section className="rounded-xl border border-[#edeae9] p-4 dark:border-[#3d3e40]"><h3 className="mb-2 text-sm font-semibold">Progress</h3><ProgressBar value={total ? Math.round((done / total) * 100) : 0} tone="blue" /><p className="mt-2 text-xs text-[#6d6e6f]">{done} of {total} tasks complete</p></section>
            <section className="rounded-xl border border-[#edeae9] p-4 dark:border-[#3d3e40]"><h3 className="mb-3 text-sm font-semibold">Privacy</h3><div className="grid gap-2">{(['workspace', 'private'] as const).map((value) => <label key={value} className={`flex cursor-pointer items-start gap-2 rounded-lg border p-2.5 text-sm ${project.privacy === value ? 'border-[#4573d2] bg-[#eef3fc] dark:bg-[#1f2b42]' : 'border-[#edeae9] dark:border-[#3d3e40]'} ${canManage ? '' : 'cursor-default opacity-70'}`}><input type="radio" name="privacy" className="mt-0.5" checked={project.privacy === value} disabled={!canManage} onChange={() => run(() => request(`/api/v1/projects/${project.id}`, { method: 'PATCH', body: JSON.stringify({ privacy: value }) }), 'Unable to change privacy.')} />{value === 'workspace' ? <span><strong className="flex items-center gap-1"><Globe2 size={13} />Workspace</strong><small className="text-[#6d6e6f]">Every member can find and edit it</small></span> : <span><strong className="flex items-center gap-1"><Lock size={13} />Private</strong><small className="text-[#6d6e6f]">Only people added below</small></span>}</label>)}</div></section>
            <section className="rounded-xl border border-[#edeae9] p-4 dark:border-[#3d3e40]"><h3 className="mb-3 text-sm font-semibold">Project members</h3><div className="grid gap-2">{teams.data.map((team) => <div key={`team-${team.id}`} className="flex items-center gap-2"><TeamLetter name={team.name} size="sm" /><span className="min-w-0 flex-1"><span className="block truncate text-sm">{team.name}</span><small className="text-[11px] text-[#6d6e6f]">Team · {team.members_count} {team.members_count === 1 ? 'person' : 'people'}</small></span>{canManage ? <select aria-label={`Access for ${team.name}`} value={team.role} onChange={(event) => changeTeams(() => request(`/api/v1/projects/${project.id}/teams`, { method: 'POST', body: JSON.stringify({ team_id: team.id, role: event.target.value }) }), 'Unable to change access.')} className="rounded bg-transparent text-xs outline-none">{roleOptions}</select> : <span className="text-xs capitalize text-[#6d6e6f]">{team.role}</span>}{canManage && <button aria-label={`Remove ${team.name}`} onClick={() => changeTeams(() => request(`/api/v1/projects/${project.id}/teams/${team.id}`, { method: 'DELETE' }), 'Unable to remove access.')} className="text-[#8b8c8d] hover:text-[#b43232]"><Trash2 size={13} /></button>}</div>)}{(project.members ?? []).map((member) => <div key={member.id} className="flex items-center gap-2"><Avatar name={member.name} size="sm" /><span className="min-w-0 flex-1 truncate text-sm">{member.name}</span>{canManage ? <select value={member.role} onChange={(event) => run(() => request(`/api/v1/projects/${project.id}/members`, { method: 'POST', body: JSON.stringify({ user_id: member.id, role: event.target.value }) }), 'Unable to change access.')} className="rounded bg-transparent text-xs outline-none"><option value="editor">Editor</option><option value="commenter">Commenter</option><option value="viewer">Viewer</option></select> : <span className="text-xs capitalize text-[#6d6e6f]">{member.role}</span>}{canManage && <button aria-label={`Remove ${member.name}`} onClick={() => run(() => request(`/api/v1/projects/${project.id}/members/${member.id}`, { method: 'DELETE' }), 'Unable to remove access.')} className="text-[#8b8c8d] hover:text-[#b43232]"><Trash2 size={13} /></button>}</div>)}{nobodyAdded && <p className="text-xs text-[#6d6e6f]">{project.privacy === 'private' ? 'Only the owner and admins can see this project.' : 'Everyone in the workspace has access. Add people or teams to give a specific role.'}</p>}</div>
                {canManage && <form className="mt-3 grid gap-2" onSubmit={addMember}><select name="who" aria-label="Add a person or team" required className={fieldClass} defaultValue=""><option value="">Add a person or team…</option>{teams.available.length > 0 && <optgroup label="Teams">{teams.available.map((team) => <option key={team.id} value={`team:${team.id}`}>{team.name} ({team.members_count} {team.members_count === 1 ? 'person' : 'people'})</option>)}</optgroup>}<optgroup label="People">{members.filter((member) => !shared.has(member.id) && member.id !== project.owner_id).map((member) => <option key={member.id} value={`user:${member.id}`}>{member.name}</option>)}</optgroup></select><div className="flex gap-2"><select name="role" aria-label="Access" className={`${fieldClass} flex-1`} defaultValue="editor">{roleOptions}</select><Button type="submit" size="sm"><UserPlus size={14} />Add</Button></div></form>}
            </section>
        </aside>
    </div></div>;
}

const triggers: [string, string][] = [
    ['task_created', 'A task is added'],
    ['task_completed', 'A task is completed'],
    ['task_incomplete', 'A task is marked incomplete'],
    ['moved_to_section', 'A task is moved to section…'],
    ['status_changed', 'Status changes to…'],
    ['priority_changed', 'Priority changes to…'],
    ['assignee_changed', 'The assignee changes'],
    ['due_date_changed', 'The due date changes'],
    ['due_soon', 'The due date is approaching'],
    ['task_overdue', 'A task becomes overdue'],
    ['comment_added', 'A comment is added'],
    ['subtasks_completed', 'All subtasks are completed'],
    ['approval_decided', 'An approval is decided as…'],
];
const actions: [string, string][] = [
    ['mark_complete', 'Mark complete'],
    ['mark_incomplete', 'Mark incomplete'],
    ['move_to_section', 'Move to section'],
    ['move_to_project', 'Move to another project'],
    ['assign_to', 'Assign to'],
    ['unassign', 'Remove the assignee'],
    ['set_priority', 'Set priority'],
    ['set_status', 'Set status'],
    ['set_due_in_days', 'Set due date in N days'],
    ['clear_due_date', 'Clear the due date'],
    ['add_comment', 'Add a comment'],
    ['add_subtask', 'Add a subtask'],
];
const triggerValues: Record<string, [string, string][]> = {
    status_changed: [['not_started', 'Not started'], ['in_progress', 'In progress'], ['blocked', 'Blocked'], ['complete', 'Complete']],
    priority_changed: [['low', 'Low'], ['medium', 'Medium'], ['high', 'High'], ['urgent', 'Urgent']],
    approval_decided: [['approved', 'Approved'], ['changes_requested', 'Changes requested'], ['rejected', 'Rejected']],
};

/**
 * "When this happens, do that" rules for a project.
 */
export function ProjectRules({ project, members, canManage, projects }: { project: ProjectDetails; members: WorkspaceMember[]; canManage: boolean; projects: { id: number; name: string }[] }) {
    const [rules, setRules] = useState<Rule[]>([]);
    const [trigger, setTrigger] = useState('task_created');
    const [action, setAction] = useState('assign_to');
    const [error, setError] = useState('');
    const doneSection = project.sections?.find((section) => section.completes_tasks);

    async function load() {
        const { data } = await request<{ data: Rule[] }>(`/api/v1/projects/${project.id}/rules`);
        setRules(data);
    }

    useEffect(() => {
        void load();
    }, [project.id]);

    async function create(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        setError('');
        const form = event.currentTarget;
        try {
            await request(`/api/v1/projects/${project.id}/rules`, { method: 'POST', body: JSON.stringify(formValues(form)) });
            form.reset();
            setTrigger('task_created');
            setAction('assign_to');
            await load();
        } catch (caught) {
            setError(errorMessage(caught, 'Unable to create this rule.'));
        }
    }

    async function toggle(rule: Rule) {
        await request(`/api/v1/rules/${rule.id}`, { method: 'PATCH', body: JSON.stringify({ is_active: !rule.is_active }) });
        await load();
    }

    async function remove(rule: Rule) {
        await request(`/api/v1/rules/${rule.id}`, { method: 'DELETE' });
        await load();
    }

    function describeValue(kind: string, value: string | null): string {
        if (!value) return '';
        if (kind === 'assign_to') return members.find((member) => String(member.id) === value)?.name ?? 'someone';
        if (kind === 'move_to_section' || kind === 'moved_to_section') return `"${project.sections?.find((section) => String(section.id) === value)?.name ?? 'a section'}"`;
        if (kind === 'move_to_project') return `"${projects.find((item) => String(item.id) === value)?.name ?? 'another project'}"`;
        if (kind === 'set_due_in_days') return `${value} day${value === '1' ? '' : 's'} from now`;
        if (kind === 'due_soon') return `(${value} day${value === '1' ? '' : 's'} before)`;
        if (kind === 'add_comment' || kind === 'add_subtask') return `"${value}"`;
        return [...Object.values(triggerValues).flat()].find(([option]) => option === value)?.[1] ?? value;
    }

    return <div className="mx-auto grid max-w-4xl gap-6 p-4 sm:p-6">
        <div><h2 className="flex items-center gap-2 text-lg font-semibold"><Zap size={18} className="text-[#f1bd6c]" />Rules</h2><p className="mt-1 text-sm text-[#6d6e6f]">Automate routine steps: when something happens to a task in this project, WeberFlow does the follow-up for you.</p></div>
        <p className="rounded-xl bg-[#e8f7f2] px-4 py-3 text-sm text-[#147d64] dark:bg-[#163c33] dark:text-[#6ee7c5]">{doneSection ? <>Built in: completing a task moves it to <strong>{doneSection.name}</strong>, moving a task there marks it complete, and reopening it moves it back. No rule needed.</> : <>Tip: open a section's menu in the List view and choose <strong>Mark tasks complete when moved here</strong> to get an automatic Done section.</>}</p>
        <Notice message={error} error />
        {canManage && <form className="grid gap-3 rounded-xl border border-[#edeae9] p-4 dark:border-[#3d3e40]" onSubmit={create}>
            <Input name="name" required placeholder="Rule name, e.g. Route new requests to Sam" className="h-9 rounded-lg" />
            <div className="grid gap-3 md:grid-cols-2">
                <div className="grid content-start gap-2"><span className="text-xs font-bold uppercase tracking-wide text-[#6d6e6f]">When</span><select name="trigger" value={trigger} onChange={(event) => setTrigger(event.target.value)} className={fieldClass}>{triggers.map(([value, label]) => <option key={value} value={value}>{label}</option>)}</select><TriggerValueField key={trigger} trigger={trigger} sections={project.sections ?? []} /></div>
                <div className="grid content-start gap-2"><span className="text-xs font-bold uppercase tracking-wide text-[#6d6e6f]">Then</span><select name="action" value={action} onChange={(event) => setAction(event.target.value)} className={fieldClass}>{actions.map(([value, label]) => <option key={value} value={value}>{label}</option>)}</select><ActionValueField key={action} action={action} members={members} sections={project.sections ?? []} projects={projects} /></div>
            </div>
            <Button type="submit" size="sm" className="justify-self-end"><Plus size={14} />Add rule</Button>
        </form>}
        <div className="grid gap-2">{rules.map((rule) => <div key={rule.id} className={`flex flex-wrap items-center gap-3 rounded-xl border border-[#edeae9] p-4 dark:border-[#3d3e40] ${rule.is_active ? '' : 'opacity-60'}`}><Zap size={16} className="text-[#f1bd6c]" /><div className="min-w-0 flex-1"><strong className="block text-sm">{rule.name}</strong><p className="text-xs text-[#6d6e6f]">When {triggers.find(([value]) => value === rule.trigger)?.[1].replace('…', '').toLowerCase()} {describeValue(rule.trigger, rule.trigger_value)} → {actions.find(([value]) => value === rule.action)?.[1].toLowerCase()} {describeValue(rule.action, rule.action_value)}</p><p className="text-[11px] text-[#8b8c8d]">Ran {rule.run_count} time{rule.run_count === 1 ? '' : 's'}{rule.last_run_at ? `, last ${new Date(rule.last_run_at).toLocaleString()}` : ''}</p></div>{canManage && <><label className="flex items-center gap-2 text-xs"><input type="checkbox" checked={rule.is_active} onChange={() => toggle(rule)} />Active</label><button aria-label={`Delete ${rule.name}`} onClick={() => remove(rule)} className="text-[#8b8c8d] hover:text-[#b43232]"><Trash2 size={15} /></button></>}</div>)}{rules.length === 0 && <p className="rounded-xl border border-dashed border-[#cfcbca] p-8 text-center text-sm text-[#6d6e6f] dark:border-[#565557]">No rules yet.{canManage ? ' Create one above.' : ''}</p>}</div>
    </div>;
}

function TriggerValueField({ trigger, sections }: { trigger: string; sections: { id: number; name: string }[] }) {
    if (triggerValues[trigger]) return <select name="trigger_value" className={fieldClass} defaultValue=""><option value="">Any value</option>{triggerValues[trigger].map(([value, label]) => <option key={value} value={value}>{label}</option>)}</select>;
    if (trigger === 'moved_to_section') return <select name="trigger_value" className={fieldClass} defaultValue=""><option value="">Any section</option>{sections.map((section) => <option key={section.id} value={section.id}>{section.name}</option>)}</select>;
    if (trigger === 'due_soon') return <label className="flex items-center gap-2 text-sm text-[#6d6e6f]"><Input name="trigger_value" type="number" min={0} max={60} defaultValue={1} required className="h-9 w-20 rounded-lg" />days before it is due</label>;
    return null;
}

function ActionValueField({ action, members, sections, projects }: { action: string; members: WorkspaceMember[]; sections: { id: number; name: string }[]; projects: { id: number; name: string }[] }) {
    if (action === 'assign_to') return <select name="action_value" required className={fieldClass} defaultValue=""><option value="">Choose a person</option>{members.map((member) => <option key={member.id} value={member.id}>{member.name}</option>)}</select>;
    if (action === 'set_priority') return <select name="action_value" required className={fieldClass}>{triggerValues.priority_changed.map(([value, label]) => <option key={value} value={value}>{label}</option>)}</select>;
    if (action === 'set_status') return <select name="action_value" required className={fieldClass}>{triggerValues.status_changed.map(([value, label]) => <option key={value} value={value}>{label}</option>)}</select>;
    if (action === 'move_to_section') return <select name="action_value" required className={fieldClass} defaultValue=""><option value="">Choose a section</option>{sections.map((section) => <option key={section.id} value={section.id}>{section.name}</option>)}</select>;
    if (action === 'move_to_project') return <select name="action_value" required className={fieldClass} defaultValue=""><option value="">Choose a project</option>{projects.map((item) => <option key={item.id} value={item.id}>{item.name}</option>)}</select>;
    if (action === 'set_due_in_days') return <Input name="action_value" type="number" min={0} max={365} required placeholder="Days" className="h-9 rounded-lg" />;
    if (action === 'add_comment') return <Input name="action_value" required placeholder="Comment text" className="h-9 rounded-lg" />;
    if (action === 'add_subtask') return <Input name="action_value" required placeholder="Subtask name" className="h-9 rounded-lg" />;
    return <p className="text-xs text-[#8b8c8d]">No details needed.</p>;
}
