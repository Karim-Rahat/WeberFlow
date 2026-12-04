import { useEffect, useState, type FormEvent } from 'react';
import { LoaderCircle, Mail, Plus, Trash2, UserPlus, Users, UsersRound, X } from 'lucide-react';
import { Button } from '../components/ui/button';
import { Card } from '../components/ui/card';
import { Input } from '../components/ui/input';
import { Label } from '../components/ui/label';
import { request, type Workspace } from './planning-view';

type Member = { id: number; name: string; email: string; role: 'owner' | 'admin' | 'member' | 'guest' };
type ApiError = { message?: string; errors?: Record<string, string[]> };
type Invitation = { id: number; email: string; role: string; invited_by: string | null; created_at: string };

export function PeopleView({ workspace }: { workspace: Workspace & { role: string } }) {
    const [members, setMembers] = useState<Member[]>([]);
    const [loading, setLoading] = useState(true);
    const [busy, setBusy] = useState(false);
    const [message, setMessage] = useState('');
    const [error, setError] = useState('');
    const canManage = workspace.role === 'owner' || workspace.role === 'admin';

    const [invitations, setInvitations] = useState<Invitation[]>([]);

    async function loadMembers() {
        const { data } = await request<{ data: Member[] }>(`/api/v1/workspaces/${workspace.id}/members`);
        setMembers(data);
        setLoading(false);
        if (canManage) {
            const pending = await request<{ data: Invitation[] }>(`/api/v1/workspaces/${workspace.id}/invitations`);
            setInvitations(pending.data);
        }
    }

    async function cancelInvitation(invitation: Invitation) {
        await request(`/api/v1/workspaces/${workspace.id}/invitations/${invitation.id}`, { method: 'DELETE' });
        await loadMembers();
        setMessage(`Invitation to ${invitation.email} cancelled`);
    }

    useEffect(() => {
        void loadMembers();
    }, [workspace.id]);

    async function addMember(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        setBusy(true);
        setError('');
        setMessage('');
        const form = event.currentTarget;
        const payload = Object.fromEntries(new FormData(form).entries());

        try {
            await fetch('/sanctum/csrf-cookie', { credentials: 'include' });
            const response = await request<{ data: { invited?: boolean; email?: string; emailed?: boolean }; message?: string }>(`/api/v1/workspaces/${workspace.id}/members`, { method: 'POST', body: JSON.stringify(payload) });
            await loadMembers();
            form.reset();
            if (response.data.invited && response.data.emailed === false) {
                setError(response.message ?? 'The invitation was saved, but the email could not be sent.');
            } else {
                setMessage(response.data.invited ? `Invitation emailed to ${response.data.email}. They join as soon as they sign up with that address.` : 'Person added to the workspace');
            }
        } catch (caught) {
            const apiError = caught as ApiError;
            setError(apiError.errors?.email?.[0] ?? apiError.message ?? 'Unable to add this person.');
        } finally {
            setBusy(false);
        }
    }

    async function changeRole(member: Member, role: string) {
        setError('');
        await request(`/api/v1/workspaces/${workspace.id}/members/${member.id}`, { method: 'PATCH', body: JSON.stringify({ role }) });
        await loadMembers();
        setMessage(`${member.name}'s role was updated`);
    }

    async function removeMember(member: Member) {
        if (!window.confirm(`Remove ${member.name} from ${workspace.name}?`)) {
            return;
        }

        await request(`/api/v1/workspaces/${workspace.id}/members/${member.id}`, { method: 'DELETE' });
        await loadMembers();
        setMessage(`${member.name} was removed`);
    }

    return <main className="min-h-[calc(100vh-4.25rem)] bg-[#f7f8f4] p-5 dark:bg-[#111512] sm:p-8">
        <div className="mx-auto grid max-w-6xl gap-6 stagger-children">
            <div><p className="text-sm font-bold text-brand-600 dark:text-brand-300">Workspace administration</p><h1 className="mt-1 text-3xl font-semibold tracking-[-.04em]">People</h1><p className="mt-2 text-sm text-[#68736c] dark:text-[#a8b1ab]">Manage who can collaborate and be assigned work in {workspace.name}.</p></div>
            {message && <div className="rounded-xl bg-brand-50 px-4 py-3 text-sm font-semibold text-brand-700 dark:bg-brand-900 dark:text-brand-300">{message}</div>}
            {error && <div className="rounded-xl bg-red-50 px-4 py-3 text-sm font-semibold text-red-700 dark:bg-red-950 dark:text-red-300">{error}</div>}
            {canManage && <Card className="p-5"><h2 className="flex items-center gap-2 font-bold"><UserPlus size={18} />Add a person</h2><p className="mt-1 text-sm text-[#68736c] dark:text-[#a8b1ab]">Enter their email address. People with a WeberFlow account are added right away; anyone else gets an email invitation and joins when they sign up.</p><form className="mt-4 grid gap-3 md:grid-cols-[minmax(240px,1fr)_160px_auto]" onSubmit={addMember}><div className="grid gap-1.5"><Label htmlFor="member-email">Email address</Label><Input id="member-email" name="email" type="email" required placeholder="colleague@company.com" /></div><label className="grid gap-1.5 text-sm font-medium"><span>Role</span><select name="role" defaultValue="member" className="h-11 rounded-xl border border-[#dce3dc] bg-white px-3 dark:border-[#303a33] dark:bg-[#181d1a]"><option value="member">Member</option><option value="admin">Admin</option><option value="guest">Guest</option></select></label><Button type="submit" className="self-end" disabled={busy}>{busy ? <LoaderCircle className="animate-spin" size={16} /> : <UserPlus size={16} />}Add or invite</Button></form>
                {invitations.length > 0 && <div className="mt-5 border-t border-[#dce3dc] pt-4 dark:border-[#303a33]"><h3 className="text-xs font-bold uppercase tracking-[.12em] text-[#78827b]">Pending invitations</h3><ul className="mt-2 divide-y divide-[#dce3dc] dark:divide-[#303a33]">{invitations.map((invitation) => <li key={invitation.id} className="flex items-center gap-3 py-2.5 text-sm"><Mail size={15} className="shrink-0 text-[#78827b]" /><span className="min-w-0 flex-1 truncate">{invitation.email}</span><span className="shrink-0 rounded-full bg-[#eef1ea] px-2 py-0.5 text-xs capitalize text-[#536058] dark:bg-[#222a25] dark:text-[#b4bdb7]">{invitation.role}</span><span className="shrink-0 text-xs text-[#78827b] max-sm:hidden">Invited {new Date(invitation.created_at).toLocaleDateString()}</span><Button size="icon" variant="ghost" aria-label={`Cancel invitation to ${invitation.email}`} onClick={() => cancelInvitation(invitation)}><X size={16} /></Button></li>)}</ul></div>}
            </Card>}
            <TeamsCard workspaceId={workspace.id} members={members} canManage={canManage} />
            <Card className="overflow-hidden"><div className="flex items-center justify-between border-b border-[#dce3dc] p-5 dark:border-[#303a33]"><h2 className="flex items-center gap-2 font-bold"><Users size={18} />Workspace members</h2><span className="text-sm text-[#68736c]">{members.length} people</span></div>{loading ? <div className="grid min-h-48 place-items-center"><LoaderCircle className="animate-spin text-brand-600" /></div> : <div className="divide-y divide-[#dce3dc] stagger-children dark:divide-[#303a33]">{members.map((member) => <div key={member.id} className="grid items-center gap-4 p-4 sm:grid-cols-[1fr_170px_44px]"><div className="flex min-w-0 items-center gap-3"><span className="grid size-10 shrink-0 place-items-center rounded-full bg-brand-100 text-xs font-bold text-brand-700 dark:bg-brand-900 dark:text-brand-300">{member.name.split(' ').map((part) => part[0]).join('').slice(0, 2).toUpperCase()}</span><div className="min-w-0"><strong className="block truncate text-sm">{member.name}</strong><span className="flex items-center gap-1 truncate text-xs text-[#68736c]"><Mail size={12} />{member.email}</span></div></div><select aria-label={`Role for ${member.name}`} value={member.role} disabled={!canManage || member.role === 'owner'} onChange={(event) => changeRole(member, event.target.value)} className="h-9 rounded-lg border border-[#dce3dc] bg-transparent px-3 text-sm capitalize disabled:opacity-60 dark:border-[#303a33]"><option value="owner">Owner</option><option value="admin">Admin</option><option value="member">Member</option><option value="guest">Guest</option></select><Button size="icon" variant="ghost" aria-label={`Remove ${member.name}`} disabled={!canManage || member.role === 'owner'} onClick={() => removeMember(member)}><Trash2 size={16} /></Button></div>)}</div>}</Card>
        </div>
    </main>;
}

type Team = { id: number; name: string; description: string | null; projects_count: number; members: { id: number; name: string; email: string; role: 'lead' | 'member' }[] };

function TeamsCard({ workspaceId, members, canManage }: { workspaceId: number; members: Member[]; canManage: boolean }) {
    const [teams, setTeams] = useState<Team[]>([]);
    const [error, setError] = useState('');

    async function load() {
        const { data } = await request<{ data: Team[] }>(`/api/v1/workspaces/${workspaceId}/teams`);
        setTeams(data);
    }

    useEffect(() => {
        void load();
    }, [workspaceId]);

    async function run(action: () => Promise<unknown>) {
        setError('');
        try {
            await action();
            await load();
        } catch (caught) {
            const apiError = caught as ApiError;
            setError(apiError.errors ? Object.values(apiError.errors)[0][0] : apiError.message ?? 'Something went wrong.');
        }
    }

    async function createTeam(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const form = event.currentTarget;
        const payload = Object.fromEntries(new FormData(form).entries());
        await run(() => request(`/api/v1/workspaces/${workspaceId}/teams`, { method: 'POST', body: JSON.stringify(payload) }));
        form.reset();
    }

    return <Card className="overflow-hidden">
        <div className="flex flex-wrap items-center justify-between gap-3 border-b border-[#dce3dc] p-5 dark:border-[#303a33]"><div><h2 className="flex items-center gap-2 font-bold"><UsersRound size={18} />Teams</h2><p className="mt-1 text-sm text-[#68736c] dark:text-[#a8b1ab]">Group people by department so projects, goals and messages can be shared with a whole team.</p></div>{canManage && <form className="flex gap-2" onSubmit={createTeam}><Input name="name" required placeholder="New team name" className="h-9 w-48" /><Button type="submit" size="sm"><Plus size={14} />Create</Button></form>}</div>
        {error && <p className="px-5 pt-4 text-sm font-semibold text-red-700 dark:text-red-300">{error}</p>}
        {teams.length === 0 ? <p className="p-5 text-sm text-[#68736c]">No teams yet.{canManage ? ' Create one to organize people by department.' : ''}</p> : <div className="grid gap-4 p-5 md:grid-cols-2">{teams.map((team) => {
            const memberIds = new Set(team.members.map((member) => member.id));

            return <div key={team.id} className="rounded-xl border border-[#dce3dc] p-4 dark:border-[#303a33]">
                <div className="flex items-center justify-between gap-2"><div><strong>{team.name}</strong><p className="text-xs text-[#68736c]">{team.members.length} people · {team.projects_count} projects</p></div>{canManage && <Button size="icon" variant="ghost" aria-label={`Delete ${team.name}`} onClick={() => { if (window.confirm(`Delete the ${team.name} team? Its projects are kept.`)) void run(() => request(`/api/v1/teams/${team.id}`, { method: 'DELETE' })); }}><Trash2 size={15} /></Button>}</div>
                <div className="mt-3 flex flex-wrap gap-2">{team.members.map((member) => <span key={member.id} className="flex items-center gap-1.5 rounded-full bg-[#f1f3ee] py-1 pl-1 pr-2.5 text-xs dark:bg-[#222a25]"><span className="grid size-5 place-items-center rounded-full bg-brand-100 text-[9px] font-bold text-brand-700 dark:bg-brand-900 dark:text-brand-300">{member.name.split(' ').map((part) => part[0]).join('').slice(0, 2).toUpperCase()}</span>{member.name}{member.role === 'lead' && <strong className="text-brand-600 dark:text-brand-300">Lead</strong>}{canManage && <button aria-label={`Remove ${member.name} from ${team.name}`} onClick={() => run(() => request(`/api/v1/teams/${team.id}/members/${member.id}`, { method: 'DELETE' }))} className="text-[#8a958d] hover:text-[#b64545]">×</button>}</span>)}</div>
                {canManage && <select aria-label={`Add someone to ${team.name}`} value="" onChange={(event) => { if (event.target.value) void run(() => request(`/api/v1/teams/${team.id}/members`, { method: 'POST', body: JSON.stringify({ user_id: Number(event.target.value) }) })); }} className="mt-3 h-9 w-full rounded-lg border border-[#dce3dc] bg-transparent px-2 text-sm dark:border-[#303a33]"><option value="">Add a person…</option>{members.filter((member) => !memberIds.has(member.id)).map((member) => <option key={member.id} value={member.id}>{member.name}</option>)}</select>}
            </div>;
        })}</div>}
    </Card>;
}
