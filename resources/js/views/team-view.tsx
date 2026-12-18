import { useEffect, useState } from 'react';
import { FolderKanban, LoaderCircle, Pencil, UsersRound } from 'lucide-react';
import { Button } from '../components/ui/button';
import { Card } from '../components/ui/card';
import { appPath, goTo, useRouteSegment } from '../lib/routes';
import { request, type Workspace } from './planning-view';
import { Avatar, EmptyState } from './scale-ui';

export type TeamSummary = { id: number; name: string; description: string | null; projects_count: number; members: TeamMember[] };
type TeamMember = { id: number; name: string; email: string; role: string; avatar_url: string | null };
type TeamDetail = TeamSummary & { projects: { id: number; name: string; status: string }[] };

const muted = 'text-[#68736c] dark:text-[#9aa8b2]';
const plural = (count: number, word: string) => `${count} ${word}${count === 1 ? '' : 's'}`;
const statusLabel: Record<string, string> = { on_track: 'On track', at_risk: 'At risk', off_track: 'Off track', complete: 'Complete', on_hold: 'On hold' };

/**
 * The workspace's teams, for the sidebar. Reloads when the workspace changes or a team is edited.
 */
export function useTeams(workspaceId: number): [TeamSummary[], () => void] {
    const [teams, setTeams] = useState<TeamSummary[]>([]);
    const [version, setVersion] = useState(0);

    useEffect(() => {
        request<{ data: TeamSummary[] }>(`/api/v1/workspaces/${workspaceId}/teams`).then(({ data }) => setTeams(data)).catch(() => setTeams([]));
    }, [workspaceId, version]);

    return [teams, () => setVersion((current) => current + 1)];
}

export function TeamLetter({ name, size = 'md' }: { name: string; size?: 'sm' | 'md' | 'lg' }) {
    const sizing = size === 'lg' ? 'size-24 text-4xl' : size === 'sm' ? 'size-[18px] text-[10px]' : 'size-8 text-sm';
    return <span aria-hidden className={`grid shrink-0 place-items-center rounded-full bg-[#e4e9e1] font-semibold text-[#2f3a33] dark:bg-[#2c3641] dark:text-[#dbe3e8] ${sizing}`}>{name.trim().charAt(0).toUpperCase() || '?'}</span>;
}

export function TeamView({ workspace, teams, onTeamsChanged, onOpenProject }: { workspace: Workspace; teams: TeamSummary[]; onTeamsChanged: () => void; onOpenProject: (projectId: number) => void }) {
    const [teamSegment] = useRouteSegment(0);
    const teamId = Number(teamSegment) || null;

    if (teamId === null) {
        return <main className="mx-auto max-w-5xl p-4 sm:p-6 lg:p-8">
            <p className="text-sm text-brand-600 dark:text-brand-300">{workspace.name}</p>
            <h1 className="mb-6 text-3xl font-semibold tracking-[-.045em]">Teams</h1>
            {teams.length === 0 ? <EmptyState icon={<UsersRound />} title="No teams yet" description="Create teams on the People page, or bring them over from Asana in Settings." /> : <div className="grid gap-3 sm:grid-cols-2">{teams.map((team) => <button key={team.id} onClick={() => goTo(appPath(workspace.slug, 'teams', team.id))} className="flex items-center gap-3 rounded-2xl border border-[#dce3dc] bg-white p-4 text-left transition hover:border-brand-300 dark:border-[#313d48] dark:bg-[#1a2027]"><TeamLetter name={team.name} /><span className="min-w-0"><strong className="block truncate">{team.name}</strong><small className={muted}>{plural(team.members.length, 'member')} · {plural(team.projects_count, 'project')}</small></span></button>)}</div>}
        </main>;
    }

    return <TeamPage key={teamId} teamId={teamId} workspace={workspace} onTeamsChanged={onTeamsChanged} onOpenProject={onOpenProject} />;
}

function TeamPage({ teamId, workspace, onTeamsChanged, onOpenProject }: { teamId: number; workspace: Workspace; onTeamsChanged: () => void; onOpenProject: (projectId: number) => void }) {
    const [team, setTeam] = useState<TeamDetail | null>(null);
    const [error, setError] = useState('');
    const [editing, setEditing] = useState(false);
    const [description, setDescription] = useState('');
    const canManage = workspace.role === 'owner' || workspace.role === 'admin';

    useEffect(() => {
        request<{ data: TeamDetail }>(`/api/v1/teams/${teamId}`).then(({ data }) => setTeam(data)).catch(() => setError('This team was not found, or you cannot see it.'));
    }, [teamId]);

    async function saveDescription() {
        const { data } = await request<{ data: TeamSummary }>(`/api/v1/teams/${teamId}`, { method: 'PATCH', body: JSON.stringify({ description: description.trim() || null }) });
        setTeam((current) => current ? { ...current, description: data.description } : current);
        setEditing(false);
        onTeamsChanged();
    }

    if (error) {
        return <main className="mx-auto max-w-5xl p-4 sm:p-6 lg:p-8"><EmptyState icon={<UsersRound />} title="Team not found" description={error} /></main>;
    }

    if (!team) {
        return <div className="grid min-h-64 place-items-center"><LoaderCircle className="animate-spin text-brand-600" /></div>;
    }

    const leads = team.members.filter((member) => member.role === 'lead');

    return <main>
        <div className="h-28 bg-gradient-to-r from-[#e4e9e1] to-[#f3f5f0] dark:from-[#232b34] dark:to-[#1a2027]" />
        <div className="mx-auto max-w-5xl px-4 pb-10 sm:px-6 lg:px-8">
            <div className="-mt-12 flex flex-wrap items-end justify-between gap-4">
                <div className="flex items-end gap-4"><span className="rounded-full border-4 border-[#f7f8f4] dark:border-[#15191f]"><TeamLetter name={team.name} size="lg" /></span><div className="pb-1"><h1 className="text-3xl font-semibold tracking-[-.045em]">{team.name}</h1><p className={`text-sm ${muted}`}>{plural(team.members.length, 'member')} · {plural(team.projects.length, 'project')}</p></div></div>
            </div>
            <div className="mt-4 max-w-3xl">
                {editing
                    ? <div className="grid gap-2"><textarea autoFocus value={description} onChange={(event) => setDescription(event.target.value)} rows={3} maxLength={2000} className="w-full rounded-xl border border-[#dce3dc] bg-white p-3 text-sm dark:border-[#313d48] dark:bg-[#1a2027]" placeholder="What does this team work on?" /><div className="flex gap-2"><Button size="sm" onClick={saveDescription}>Save</Button><Button size="sm" variant="ghost" onClick={() => setEditing(false)}>Cancel</Button></div></div>
                    : team.description
                        ? <p className="whitespace-pre-line text-sm">{team.description}{canManage && <button aria-label="Edit description" onClick={() => { setDescription(team.description ?? ''); setEditing(true); }} className={`ml-2 inline-flex align-middle ${muted} hover:text-brand-600`}><Pencil size={13} /></button>}</p>
                        : canManage ? <button onClick={() => { setDescription(''); setEditing(true); }} className={`text-sm ${muted} hover:text-brand-600`}>Add team description</button> : null}
            </div>
            <div className="mt-8 grid gap-5 lg:grid-cols-[minmax(0,1fr)_320px]">
                <Card className="p-5">
                    <div className="mb-3 flex items-center justify-between"><h2 className="font-bold">Projects</h2><span className={`text-xs ${muted}`}>{team.projects.length}</span></div>
                    {team.projects.length === 0 ? <p className={`text-sm ${muted}`}>No projects belong to this team yet.</p> : <ul className="grid gap-1">{team.projects.map((project) => <li key={project.id}><button onClick={() => onOpenProject(project.id)} className="flex w-full items-center gap-3 rounded-lg px-2 py-2 text-left text-sm hover:bg-[#f4f6f1] dark:hover:bg-[#232b34]"><FolderKanban size={15} className="shrink-0 text-brand-600" /><span className="min-w-0 flex-1 truncate font-medium">{project.name}</span><span className={`shrink-0 text-xs ${muted}`}>{statusLabel[project.status] ?? project.status}</span></button></li>)}</ul>}
                </Card>
                <Card className="h-fit p-5">
                    <div className="mb-3 flex items-center justify-between"><h2 className="font-bold">Members</h2><span className={`text-xs ${muted}`}>{team.members.length}</span></div>
                    <ul className="grid gap-2.5">{team.members.map((member) => <li key={member.id} className="flex items-center gap-3"><Avatar name={member.name} src={member.avatar_url} /><span className="min-w-0 flex-1"><strong className="block truncate text-sm">{member.name}</strong><small className={`block truncate ${muted}`}>{member.email}</small></span>{member.role === 'lead' && <span className="rounded-full bg-brand-50 px-2 py-0.5 text-[11px] font-semibold text-brand-700 dark:bg-brand-900 dark:text-brand-300">Lead</span>}</li>)}</ul>
                    {leads.length === 0 && <p className={`mt-3 text-xs ${muted}`}>No team lead yet.</p>}
                    <button onClick={() => goTo(appPath(workspace.slug, 'people'))} className="mt-4 text-xs font-semibold text-brand-600 hover:underline dark:text-brand-300">Manage people and teams</button>
                </Card>
            </div>
        </div>
    </main>;
}
