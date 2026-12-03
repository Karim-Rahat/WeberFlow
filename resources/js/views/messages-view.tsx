import { useEffect, useState, type FormEvent } from 'react';
import { useEcho } from '@laravel/echo-react';
import { LoaderCircle, MessageSquareText, Send, Trash2 } from 'lucide-react';
import { Button } from '../components/ui/button';
import { Card } from '../components/ui/card';
import { Input } from '../components/ui/input';
import { request, type Workspace } from './planning-view';
import { Avatar, EmptyState, Notice, PageHeader, errorMessage, formValues, selectClass, textareaClass } from './scale-ui';

export type Message = { id: number; title: string; body: string; author: { id: number; name: string }; team: { id: number; name: string } | null; project: { id: number; name: string } | null; created_at: string };
type Option = { id: number; name: string };

/**
 * Workspace, team and project announcements. With a projectId it shows and posts
 * only that project's messages, for the project's Messages tab.
 */
export function MessagesView({ workspace, currentUserId, projectId = null, embedded = false }: { workspace: Workspace; currentUserId: number; projectId?: number | null; embedded?: boolean }) {
    const [messages, setMessages] = useState<Message[] | null>(null);
    const [teams, setTeams] = useState<Option[]>([]);
    const [projects, setProjects] = useState<Option[]>([]);
    const [teamFilter, setTeamFilter] = useState('');
    const [error, setError] = useState('');
    const canManage = workspace.role === 'owner' || workspace.role === 'admin';

    async function load() {
        const query = new URLSearchParams(projectId ? { project_id: String(projectId) } : teamFilter ? { team_id: teamFilter } : {});
        const { data } = await request<{ data: Message[] }>(`/api/v1/workspaces/${workspace.id}/messages?${query}`);
        setMessages(data);
    }

    useEffect(() => {
        void load();
    }, [workspace.id, projectId, teamFilter]);

    useEffect(() => {
        if (projectId) return;
        request<{ data: Option[] }>(`/api/v1/workspaces/${workspace.id}/teams`).then(({ data }) => setTeams(data));
        request<{ data: Option[] }>(`/api/v1/workspaces/${workspace.id}/projects`).then(({ data }) => setProjects(data));
    }, [workspace.id, projectId]);

    useEcho<{ subject: string }>(`workspace.${workspace.id}`, '.workspace.updated', (event) => {
        if (event.subject === 'messages') void load();
    }, [workspace.id, projectId, teamFilter]);

    async function post(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        setError('');
        const form = event.currentTarget;
        try {
            await request(`/api/v1/workspaces/${workspace.id}/messages`, { method: 'POST', body: JSON.stringify({ ...formValues(form), ...(projectId ? { project_id: projectId } : {}) }) });
            form.reset();
            await load();
        } catch (caught) {
            setError(errorMessage(caught, 'Unable to post this message.'));
        }
    }

    async function remove(message: Message) {
        if (!window.confirm(`Delete “${message.title}”?`)) return;
        await request(`/api/v1/messages/${message.id}`, { method: 'DELETE' });
        await load();
    }

    const content = <div className="grid gap-5">
        <Notice message={error} error />
        <Card className="p-5"><form className="grid gap-3" onSubmit={post}>
            <Input name="title" required placeholder="Subject" />
            <textarea name="body" required rows={4} className={textareaClass} placeholder={projectId ? 'Share an update with everyone on this project' : 'Write an announcement for your workspace or a team'} />
            <div className="flex flex-wrap items-center justify-between gap-2">{!projectId ? <div className="flex flex-wrap gap-2"><select name="team_id" className={`${selectClass} w-auto`} defaultValue=""><option value="">Everyone in {workspace.name}</option>{teams.map((team) => <option key={team.id} value={team.id}>Team: {team.name}</option>)}</select><select name="project_id" className={`${selectClass} w-auto`} defaultValue=""><option value="">No project</option>{projects.map((project) => <option key={project.id} value={project.id}>{project.name}</option>)}</select></div> : <span />}<Button type="submit"><Send size={15} />Post message</Button></div>
        </form></Card>
        {!projectId && teams.length > 0 && <div className="flex flex-wrap gap-2"><FilterChip active={teamFilter === ''} label="All messages" onClick={() => setTeamFilter('')} />{teams.map((team) => <FilterChip key={team.id} active={teamFilter === String(team.id)} label={team.name} onClick={() => setTeamFilter(String(team.id))} />)}</div>}
        {messages === null ? <div className="grid min-h-40 place-items-center"><LoaderCircle className="animate-spin text-brand-600" /></div> : messages.length === 0 ? <EmptyState icon={<MessageSquareText size={28} />} title="No messages yet" description="Messages keep announcements and decisions in one place instead of scattered chats." /> : <div className="grid gap-3">{messages.map((message) => <Card key={message.id} className="p-5"><div className="flex items-start gap-3"><Avatar name={message.author.name} /><div className="min-w-0 flex-1"><div className="flex flex-wrap items-center justify-between gap-2"><h3 className="font-bold">{message.title}</h3>{(message.author.id === currentUserId || canManage) && <button aria-label={`Delete ${message.title}`} onClick={() => remove(message)} className="text-[#8a958d] hover:text-[#b64545]"><Trash2 size={15} /></button>}</div><p className="text-xs text-[#78827b]">{message.author.name} · {new Date(message.created_at).toLocaleString()}{message.team && ` · ${message.team.name}`}{message.project && !projectId && ` · ${message.project.name}`}</p><p className="mt-3 whitespace-pre-wrap text-sm leading-6">{message.body}</p></div></div></Card>)}</div>}
    </div>;

    if (embedded) {
        return <div className="mx-auto max-w-3xl p-6">{content}</div>;
    }

    return <main className="min-h-[calc(100vh-4.25rem)] bg-[#f7f8f4] p-5 dark:bg-[#111512] sm:p-8"><div className="mx-auto grid max-w-4xl gap-6"><PageHeader eyebrow="Communicate" title="Messages" description="Post announcements to the whole workspace, a team or a project." />{content}</div></main>;
}

function FilterChip({ active, label, onClick }: { active: boolean; label: string; onClick: () => void }) {
    return <button onClick={onClick} className={`rounded-full px-3 py-1.5 text-sm font-semibold ${active ? 'bg-brand-600 text-white dark:bg-brand-300 dark:text-brand-900' : 'bg-white text-[#536058] dark:bg-[#181d1a] dark:text-[#b4bdb7]'}`}>{label}</button>;
}
