import { StrictMode, useEffect, useRef, useState, type FormEvent, type ReactNode } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { configureEcho, useEchoNotification } from '@laravel/echo-react';
import {
    BarChart3,
    Bell,
    Briefcase,
    CheckCircle2,
    ChevronDown,
    FolderKanban,
    Home,
    Inbox,
    LoaderCircle,
    LogOut,
    Menu,
    Moon,
    PanelLeftClose,
    PanelLeftOpen,
    Settings,
    ShieldCheck,
    Sun,
    Target,
    UserRound,
    Users,
    X,
    Download,
} from 'lucide-react';
import { Button } from './components/ui/button';
import { Card } from './components/ui/card';
import { Input } from './components/ui/input';
import { Label } from './components/ui/label';
import { AsanaPlanningView } from './views/asana-planning-view';
import { GlobalSearch } from './views/global-search';
import { InboxView } from './views/inbox-view';
import { AdminView } from './views/admin-view';
import { PeopleView } from './views/people-view';
import { GoalsView } from './views/goals-view';
import { HomeDashboard } from './views/home-dashboard';
import { PortfoliosView } from './views/portfolios-view';
import { appPath, goTo, parseLocation, useAppLocation, useRouteSegment } from './lib/routes';
import { AsanaImportSettings } from './views/asana-import-settings';
import { TeamLetter, TeamView, useTeams } from './views/team-view';
import { ReportingView } from './views/reporting-view';
import { RunningTimer } from './views/running-timer';
import { PushSettings } from './views/push-settings';
import { forgetDeviceOnSignOut, resumePush } from './lib/push';
import '../css/app.css';

configureEcho({ broadcaster: 'reverb' });

type Workspace = { id: number; name: string; slug: string; timezone: string; locale: string; role: string };
type Preferences = {
    assignments_email: boolean;
    mentions_email: boolean;
    comments_email: boolean;
    deadlines_email: boolean;
    daily_digest_email: boolean;
    in_app_notifications: boolean;
    push_notifications: boolean;
};
/** A notification as it arrives over the websocket: the inbox entry plus what a push would show. */
type LiveNotification = { id: string; type: string; title?: string; body?: string; message?: string; url?: string };
type User = {
    id: number;
    name: string;
    email: string;
    email_verified: boolean;
    timezone: string;
    locale: string;
    current_workspace: Workspace;
    workspaces: Workspace[];
    notification_preferences: Preferences;
    is_platform_admin: boolean;
    status: string;
};
type ApiError = { message?: string; errors?: Record<string, string[]> };
type AuthMode = 'login' | 'register' | 'forgot' | 'reset';
type AppView = 'home' | 'planning' | 'people' | 'teams' | 'inbox' | 'portfolios' | 'goals' | 'reporting' | 'admin' | 'settings';

const initialPreferences: Preferences = {
    assignments_email: true,
    mentions_email: true,
    comments_email: true,
    deadlines_email: true,
    daily_digest_email: false,
    in_app_notifications: true,
    push_notifications: true,
};

/** The notification settings people can change, in the order Settings shows them. */
const preferenceLabels: [keyof Preferences, string][] = [
    ['in_app_notifications', 'Inbox notifications'],
    ['push_notifications', 'Push notifications'],
    ['assignments_email', 'Email when assigned'],
    ['mentions_email', 'Email when mentioned'],
    ['comments_email', 'Email for comments'],
    ['deadlines_email', 'Email before deadlines'],
    ['daily_digest_email', 'Daily digest email'],
];

async function csrf(): Promise<void> {
    await fetch('/sanctum/csrf-cookie', { credentials: 'include' });
}

async function api<T>(url: string, options: RequestInit = {}): Promise<T> {
    const method = options.method?.toUpperCase() ?? 'GET';
    const csrfCookie = document.cookie
        .split('; ')
        .find((cookie) => cookie.startsWith('XSRF-TOKEN='))
        ?.split('=')[1];

    const response = await fetch(url, {
        credentials: 'include',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            ...(csrfCookie && method !== 'GET' ? { 'X-XSRF-TOKEN': decodeURIComponent(csrfCookie) } : {}),
            ...options.headers,
        },
        ...options,
    });

    if (!response.ok) {
        const error = (await response.json().catch(() => ({}))) as ApiError;
        throw error;
    }

    return response.json() as Promise<T>;
}

function App() {
    const [user, setUser] = useState<User | null>(null);
    const [loading, setLoading] = useState(true);

    useEffect(() => {
        api<{ data: User }>('/api/v1/me')
            .then(({ data }) => setUser(data))
            .catch(() => setUser(null))
            .finally(() => setLoading(false));
    }, []);

    if (loading) {
        return <div className="grid min-h-screen place-items-center"><LoaderCircle className="animate-spin text-brand-600" /></div>;
    }

    return user ? <WorkspaceApp user={user} onUserChange={setUser} /> : <AuthScreen onAuthenticated={setUser} />;
}

function AuthScreen({ onAuthenticated }: { onAuthenticated: (user: User) => void }) {
    const resetMatch = window.location.pathname.match(/^\/app\/reset-password\/([^/]+)$/);
    const inviteEmail = new URLSearchParams(window.location.search).get('invite') ?? '';
    const [mode, setMode] = useState<AuthMode>(resetMatch ? 'reset' : inviteEmail ? 'register' : 'login');
    const [busy, setBusy] = useState(false);
    const [message, setMessage] = useState(() => new URLSearchParams(window.location.search).get('verified') === '1' ? 'Your email is verified. Sign in to continue.' : '');
    const [errors, setErrors] = useState<Record<string, string[]>>({});

    async function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        setBusy(true);
        setErrors({});
        setMessage('');
        const form = new FormData(event.currentTarget);
        const payload = Object.fromEntries(form.entries());

        try {
            await csrf();
            if (mode === 'forgot') {
                const response = await api<{ message: string }>('/api/v1/auth/forgot-password', { method: 'POST', body: JSON.stringify(payload) });
                setMessage(response.message);
                return;
            }
            if (mode === 'reset') {
                const response = await api<{ message: string }>('/api/v1/auth/reset-password', {
                    method: 'POST',
                    body: JSON.stringify({ ...payload, token: resetMatch?.[1], email: new URLSearchParams(window.location.search).get('email') }),
                });
                setMessage(response.message);
                setMode('login');
                return;
            }

            const endpoint = mode === 'register' ? '/api/v1/auth/register' : '/api/v1/auth/login';
            const response = await api<{ data: User }>(endpoint, { method: 'POST', body: JSON.stringify(payload) });
            // A task or project link opened while signed out should still open after signing in.
            const openedLink = new URLSearchParams(window.location.search).has('task') || parseLocation().workspaceSlug !== null;
            if (openedLink) {
                window.location.reload();
                return;
            }
            onAuthenticated(response.data);

        } catch (error) {
            const apiError = error as ApiError;
            setErrors(apiError.errors ?? { form: [apiError.message ?? 'Something went wrong.'] });
        } finally {
            setBusy(false);
        }
    }

    // Invited people join the inviting workspace, unless the server says this email has no invitation.
    const joiningByInvite = mode === 'register' && inviteEmail !== '' && !errors.workspace_name;
    const title = joiningByInvite ? 'Join your team' : mode === 'register' ? 'Create your workspace' : mode === 'forgot' ? 'Reset your password' : mode === 'reset' ? 'Choose a new password' : 'Welcome back';

    return (
        <main className="grid min-h-screen bg-[#f5f6f1] dark:bg-[#13171c] lg:grid-cols-[1.05fr_.95fr]">
            <section className="hidden animate-fade-in overflow-hidden bg-brand-900 p-12 text-white lg:flex lg:flex-col lg:justify-between">
                <Brand inverse />
                <div className="max-w-xl">
                    <p className="mb-4 text-sm font-bold uppercase tracking-[.18em] text-brand-300">Work moves better together</p>
                    <h1 className="text-6xl font-semibold leading-[1.02] tracking-[-.06em]">Plan clearly.<br />Deliver calmly.</h1>
                    <p className="mt-7 max-w-lg text-lg text-white/70">WeberFlow gives your office one focused place for projects, ownership, collaboration, and delivery.</p>
                </div>
                <p className="text-sm text-white/50">Laravel · React · Secure workspace isolation</p>
            </section>

            <section className="flex min-h-screen items-center justify-center p-5 sm:p-10">
                <div className="w-full max-w-md animate-rise-in">
                    <div className="mb-10 lg:hidden"><Brand /></div>
                    <p className="mb-2 text-sm font-bold text-brand-600 dark:text-brand-300">{joiningByInvite ? 'You have been invited' : mode === 'register' ? 'Start your team' : 'WeberFlow account'}</p>
                    <h2 className="text-3xl font-semibold tracking-[-.045em]">{title}</h2>
                    <p className="mt-2 text-sm text-[#68736c] dark:text-[#9aa8b2]">{mode === 'forgot' ? 'We will email a secure reset link if the account exists.' : joiningByInvite ? 'Create your account to join the workspace that invited you.' : 'Use your company account to continue.'}</p>

                    <form className="mt-8 grid gap-5" onSubmit={submit}>
                        {mode === 'register' && <><Field label="Full name" name="name" placeholder="Karim Rahat" errors={errors} />{!joiningByInvite && <Field label="Workspace name" name="workspace_name" placeholder="Acme Company" errors={errors} />}<input type="hidden" name="timezone" value={Intl.DateTimeFormat().resolvedOptions().timeZone} /></>}
                        {mode !== 'reset' && <Field label="Work email" name="email" type="email" placeholder="you@company.com" defaultValue={inviteEmail} errors={errors} />}
                        {(mode === 'login' || mode === 'register' || mode === 'reset') && <Field label="Password" name="password" type="password" placeholder="At least 8 characters" errors={errors} />}
                        {(mode === 'register' || mode === 'reset') && <Field label="Confirm password" name="password_confirmation" type="password" placeholder="Repeat password" errors={errors} />}
                        {errors.form && <p className="text-sm text-[#b64545]">{errors.form[0]}</p>}
                        {message && <p className="rounded-xl bg-brand-50 p-3 text-sm text-brand-700 dark:bg-brand-900 dark:text-brand-300">{message}</p>}
                        <Button type="submit" className="mt-1" disabled={busy}>{busy && <LoaderCircle className="animate-spin" size={16} />}{joiningByInvite ? 'Create account' : mode === 'register' ? 'Create workspace' : mode === 'forgot' ? 'Send reset link' : mode === 'reset' ? 'Save new password' : 'Sign in'}</Button>
                    </form>

                    <div className="mt-6 flex flex-wrap gap-x-4 gap-y-2 text-sm">
                        {mode === 'login' && <><button className="font-semibold text-brand-600 dark:text-brand-300" onClick={() => setMode('register')}>Create an account</button><button className="text-[#68736c] dark:text-[#9aa8b2]" onClick={() => setMode('forgot')}>Forgot password?</button></>}
                        {mode !== 'login' && <button className="font-semibold text-brand-600 dark:text-brand-300" onClick={() => setMode('login')}>Back to sign in</button>}
                    </div>
                </div>
            </section>
        </main>
    );
}

function Field({ label, errors, ...props }: { label: string; errors: Record<string, string[]> } & React.ComponentProps<typeof Input>) {
    const name = String(props.name);
    return <div className="grid gap-2"><Label htmlFor={name}>{label}</Label><Input id={name} required {...props} />{errors[name] && <p className="text-xs text-[#b64545]">{errors[name][0]}</p>}</div>;
}

function WorkspaceApp({ user, onUserChange }: { user: User; onUserChange: (user: User | null) => void }) {
    const location = useAppLocation();
    const projectRoute = location.projectId !== null && location.workspaceSlug ? { workspaceSlug: location.workspaceSlug, projectId: location.projectId, taskId: Number(location.search.get('task')) || null } : null;
    const [sidebarOpen, setSidebarOpen] = useState(false);
    const view: AppView = location.page === 'projects' ? 'planning' : location.page ?? 'home';
    const workspaceSlug = user.current_workspace.slug;
    const [teams, reloadTeams] = useTeams(user.current_workspace.id);
    const [unreadCount, setUnreadCount] = useState(0);
    const [liveNotice, setLiveNotice] = useState<LiveNotification | null>(null);

    useEffect(() => {
        const countUnread = () => api<{ unread_count: number }>('/api/v1/notifications').then(({ unread_count }) => setUnreadCount(unread_count)).catch(() => undefined);
        void countUnread();
        void resumePush();
        window.addEventListener('weberflow:notifications-changed', countUnread);

        return () => window.removeEventListener('weberflow:notifications-changed', countUnread);
    }, [user.id]);

    useEffect(() => {
        if (!liveNotice) {
            return;
        }
        const timer = window.setTimeout(() => setLiveNotice(null), 6000);

        return () => window.clearTimeout(timer);
    }, [liveNotice]);

    useEchoNotification<LiveNotification>(`App.Models.User.${user.id}`, (notification) => {
        setUnreadCount((count) => count + 1);
        setLiveNotice(notification);
        window.dispatchEvent(new CustomEvent('weberflow:notification', { detail: notification }));
    });
    const openTeamId = view === 'teams' ? Number(location.segments[0]) || null : null;

    // Bare /app, an unknown page, or a workspace this person is not in: settle on a real address.
    useEffect(() => {
        const legacySettings = location.search.get('settings');

        if (!location.workspaceSlug || !location.page || !user.workspaces.some((workspace) => workspace.slug === location.workspaceSlug)) {
            goTo(legacySettings ? appPath(workspaceSlug, 'settings', legacySettings) : appPath(workspaceSlug, 'home'), 'replace');
        }
    }, [location.workspaceSlug, location.page, workspaceSlug]);
    const [projectTarget, setProjectTarget] = useState<{ projectId: number; taskId: number | null; key: number } | null>(null);
    const [theme, setTheme] = useState<'light' | 'dark'>(() => localStorage.getItem('weberflow-theme') === 'dark' ? 'dark' : 'light');
    const [workspaceMenu, setWorkspaceMenu] = useState(false);
    const [navCollapsed, setNavCollapsed] = useState(() => localStorage.getItem('weberflow-nav-collapsed') === '1');

    useEffect(() => {
        localStorage.setItem('weberflow-nav-collapsed', navCollapsed ? '1' : '0');
    }, [navCollapsed]);

    useEffect(() => {
        document.documentElement.classList.toggle('dark', theme === 'dark');
        localStorage.setItem('weberflow-theme', theme);
    }, [theme]);

    async function logout() {
        await csrf();
        await forgetDeviceOnSignOut();
        await api('/api/v1/auth/session', { method: 'DELETE' });
        onUserChange(null);
    }

    async function switchWorkspace(workspaceId: number) {
        await csrf();
        await api('/api/v1/current-workspace', { method: 'PUT', body: JSON.stringify({ workspace_id: workspaceId }) });
        const response = await api<{ data: User }>('/api/v1/me');
        onUserChange(response.data);
        setWorkspaceMenu(false);
        return response.data;
    }

    async function chooseWorkspace(workspaceId: number) {
        const updated = await switchWorkspace(workspaceId);
        goTo(appPath(updated.current_workspace.slug, 'home'));
    }

    // A shared link to another of this person's workspaces switches to it.
    useEffect(() => {
        if (!location.workspaceSlug || location.workspaceSlug === workspaceSlug) {
            return;
        }

        const targetWorkspace = user.workspaces.find((workspace) => workspace.slug === location.workspaceSlug);

        if (targetWorkspace) {
            void switchWorkspace(targetWorkspace.id);
        }
    }, [location.workspaceSlug, workspaceSlug]);

    const initials = user.name.split(' ').map((part) => part[0]).join('').slice(0, 2).toUpperCase();

    function openProject(projectId: number, taskId: number | null = null) {
        setProjectTarget({ projectId, taskId, key: Date.now() });
        goTo(appPath(workspaceSlug, projectId) + (taskId ? `?task=${taskId}` : ''));
        setSidebarOpen(false);
    }

    function navigate(next: AppView) {
        setSidebarOpen(false);
        // The project list keeps the project that is open, so going back to Projects lands where you were.
        if (next === 'planning' && view === 'planning') {
            return;
        }
        goTo(appPath(workspaceSlug, next === 'planning' ? 'projects' : next));
    }

    const planningProjectId = projectTarget?.projectId ?? (projectRoute?.workspaceSlug === user.current_workspace.slug ? projectRoute.projectId : null);
    const planningTaskId = projectTarget ? projectTarget.taskId : projectRoute?.taskId ?? null;

    return (
        <div className={`min-h-screen lg:grid lg:transition-[grid-template-columns] lg:duration-200 ${navCollapsed ? 'lg:grid-cols-[68px_minmax(0,1fr)]' : 'lg:grid-cols-[252px_minmax(0,1fr)]'}`}>
            {sidebarOpen && <button aria-label="Close navigation" className="fixed inset-0 z-30 bg-black/35 lg:hidden" onClick={() => setSidebarOpen(false)} />}
            <aside aria-label="Main navigation" className={`fixed inset-y-0 left-0 z-40 flex w-[252px] flex-col border-r border-[#dce3dc] bg-white transition-transform dark:border-[#313d48] dark:bg-[#1a2027] lg:sticky lg:top-0 lg:h-screen lg:w-auto lg:min-w-0 ${sidebarOpen ? 'translate-x-0' : '-translate-x-full lg:translate-x-0'}`}>
                <div className={`flex h-17 items-center justify-between gap-2 border-b border-[#dce3dc] px-5 dark:border-[#313d48] ${navCollapsed ? 'lg:justify-center lg:px-0' : ''}`}>
                    <span className={navCollapsed ? 'lg:hidden' : ''}><Brand compact /></span>
                    <button className="rounded-lg p-1.5 lg:hidden" aria-label="Close navigation" onClick={() => setSidebarOpen(false)}><X size={18} /></button>
                    <button className="hidden rounded-lg p-1.5 text-[#68736c] hover:bg-[#eef1ea] hover:text-[#17221b] dark:text-[#9aa8b2] dark:hover:bg-[#232b34] dark:hover:text-white lg:grid" aria-label={navCollapsed ? 'Expand sidebar' : 'Collapse sidebar'} aria-expanded={!navCollapsed} title={navCollapsed ? 'Expand sidebar' : 'Collapse sidebar'} onClick={() => { setNavCollapsed(!navCollapsed); setWorkspaceMenu(false); }}>{navCollapsed ? <PanelLeftOpen size={19} /> : <PanelLeftClose size={19} />}</button>
                </div>
                <div className={`relative px-3 pt-4 ${navCollapsed ? 'lg:px-2.5' : ''}`}>
                    <button title={navCollapsed ? user.current_workspace.name : undefined} className={`flex w-full items-center gap-3 rounded-xl border border-[#dce3dc] bg-[#f7f8f4] p-2.5 text-left dark:border-[#313d48] dark:bg-[#232b34] ${navCollapsed ? 'lg:justify-center lg:border-0 lg:bg-transparent lg:p-1 lg:dark:bg-transparent' : ''}`} onClick={() => setWorkspaceMenu(!workspaceMenu)}>
                        <span className="grid size-8 shrink-0 place-items-center rounded-lg bg-brand-100 text-xs font-bold text-brand-700 dark:bg-brand-900 dark:text-brand-300">{user.current_workspace.name.slice(0, 2).toUpperCase()}</span>
                        <span className={`min-w-0 flex-1 ${navCollapsed ? 'lg:hidden' : ''}`}><strong className="block truncate text-sm">{user.current_workspace.name}</strong><small className="text-[#68736c] dark:text-[#9aa8b2]">{user.current_workspace.role}</small></span><ChevronDown size={15} className={navCollapsed ? 'lg:hidden' : ''} />
                    </button>
                    {workspaceMenu && <Card className={`absolute right-3 left-3 top-[70px] z-50 animate-pop-in overflow-hidden p-1 ${navCollapsed ? 'lg:right-auto lg:left-full lg:top-4 lg:ml-1 lg:w-60' : ''}`}>{user.workspaces.map((workspace) => <button key={workspace.id} className="flex w-full items-center justify-between rounded-lg px-3 py-2 text-left text-sm hover:bg-[#eef1ea] dark:hover:bg-[#232b34]" onClick={() => void chooseWorkspace(workspace.id)}>{workspace.name}{workspace.id === user.current_workspace.id && <CheckCircle2 size={15} className="text-brand-600" />}</button>)}</Card>}
                </div>
                <nav className={`mt-5 grid flex-1 content-start gap-1 overflow-y-auto px-3 stagger-children ${navCollapsed ? 'lg:px-2.5' : ''}`}>
                    <NavButton collapsed={navCollapsed} active={view === 'home'} icon={<Home size={17} />} label="Home" onClick={() => navigate('home')} />
                    <NavButton collapsed={navCollapsed} active={view === 'inbox'} icon={<Inbox size={17} />} label="Inbox" onClick={() => navigate('inbox')} />
                    <NavHeading collapsed={navCollapsed}>Work</NavHeading>
                    <NavButton collapsed={navCollapsed} active={view === 'planning'} icon={<FolderKanban size={17} />} label="Projects" onClick={() => navigate('planning')} />
                    <NavButton collapsed={navCollapsed} active={view === 'portfolios'} icon={<Briefcase size={17} />} label="Portfolios" onClick={() => navigate('portfolios')} />
                    <NavButton collapsed={navCollapsed} active={view === 'goals'} icon={<Target size={17} />} label="Goals" onClick={() => navigate('goals')} />
                    <NavButton collapsed={navCollapsed} active={view === 'reporting'} icon={<BarChart3 size={17} />} label="Reporting" onClick={() => navigate('reporting')} />
                    <NavHeading collapsed={navCollapsed}>Workspace</NavHeading>
                    <NavButton collapsed={navCollapsed} active={view === 'people'} icon={<Users size={17} />} label="People & teams" onClick={() => navigate('people')} />
                    {teams.length > 0 && <><NavHeading collapsed={navCollapsed}>Teams</NavHeading>{teams.map((team) => <NavButton key={team.id} collapsed={navCollapsed} active={openTeamId === team.id} icon={<TeamLetter name={team.name} size="sm" />} label={team.name} onClick={() => { setSidebarOpen(false); goTo(appPath(workspaceSlug, 'teams', team.id)); }} />)}</>}
                    {user.is_platform_admin && <><NavHeading collapsed={navCollapsed}>Platform</NavHeading><NavButton collapsed={navCollapsed} active={view === 'admin'} icon={<ShieldCheck size={17} />} label="Admin" onClick={() => navigate('admin')} /></>}
                </nav>
                <div className={`grid gap-1 border-t border-[#dce3dc] p-3 dark:border-[#313d48] ${navCollapsed ? 'lg:p-2.5' : ''}`}><NavButton collapsed={navCollapsed} active={view === 'settings'} icon={<Settings size={17} />} label="Settings" onClick={() => navigate('settings')} /><NavButton collapsed={navCollapsed} icon={<LogOut size={17} />} label="Sign out" onClick={logout} /></div>
            </aside>

            <div className="min-w-0">
                <header className="sticky top-0 z-20 flex h-17 items-center gap-3 border-b border-[#dce3dc] bg-white/90 px-4 backdrop-blur-xl dark:border-[#313d48] dark:bg-[#1a2027]/90 sm:px-6">
                    <button className="rounded-lg p-2 lg:hidden" onClick={() => setSidebarOpen(true)}><Menu size={20} /></button>
                    <GlobalSearch workspace={user.current_workspace} onOpenProject={(projectId) => openProject(projectId)} onOpenTask={(projectId, taskId) => openProject(projectId, taskId)} onOpenPerson={() => navigate('people')} />
                    <div className="ml-auto flex shrink-0 items-center gap-2">
                        <RunningTimer />
                        <Button variant="ghost" size="icon" aria-label="Toggle theme" onClick={() => setTheme(theme === 'light' ? 'dark' : 'light')}>{theme === 'light' ? <Moon size={18} /> : <Sun size={18} />}</Button>
                        <Button variant="ghost" size="icon" aria-label={unreadCount ? `Notifications, ${unreadCount} unread` : 'Notifications'} className="relative" onClick={() => goTo(appPath(workspaceSlug, 'inbox', 'notifications'))}><Bell size={18} />{unreadCount > 0 && <span className="absolute right-1 top-1 grid h-4 min-w-4 place-items-center rounded-full bg-[#d1453b] px-1 text-[10px] font-bold leading-none text-white">{unreadCount > 99 ? '99+' : unreadCount}</span>}</Button>
                        <ProfileMenu name={user.name} email={user.email} initials={initials} onOpenProfile={() => goTo(appPath(workspaceSlug, 'settings', 'profile'))} onOpenSettings={() => navigate('settings')} onSignOut={() => void logout()} />
                    </div>
                </header>
                {!user.email_verified && <VerificationBanner />}
                {liveNotice && <div role="status" className="fixed bottom-5 right-5 z-50 w-[min(360px,calc(100vw-2.5rem))] rounded-2xl border border-[#dce3dc] bg-white p-4 shadow-xl dark:border-[#313d48] dark:bg-[#1a2027]"><button className="flex w-full items-start gap-3 text-left" onClick={() => { const target = liveNotice.url ? new URL(liveNotice.url, window.location.origin) : null; setLiveNotice(null); goTo(target ? target.pathname + target.search : appPath(workspaceSlug, 'inbox', 'notifications')); }}><span className="mt-0.5 grid size-8 shrink-0 place-items-center rounded-full bg-brand-50 text-brand-700 dark:bg-brand-900 dark:text-brand-300"><Bell size={15} /></span><span className="min-w-0 flex-1"><strong className="block truncate text-sm">{liveNotice.title ?? 'New notification'}</strong><span className="line-clamp-2 text-sm text-[#68736c] dark:text-[#9aa8b2]">{liveNotice.body ?? liveNotice.message}</span></span></button><button aria-label="Dismiss" onClick={() => setLiveNotice(null)} className="absolute right-2 top-2 rounded p-1 text-xs text-[#8a958d] hover:text-[#2f3a33]">✕</button></div>}
                <div key={view} className="view-enter">{view === 'settings' ? <SettingsViewV2 user={user} onUserChange={onUserChange} />
                    : view === 'planning' ? <AsanaPlanningView key={`${user.current_workspace.id}-${projectTarget?.key ?? 'route'}`} workspace={user.current_workspace} currentUserId={user.id} initialProjectId={planningProjectId} initialTaskId={planningTaskId} />
                    : view === 'people' ? <PeopleView workspace={user.current_workspace} />
                    : view === 'teams' ? <TeamView workspace={user.current_workspace} teams={teams} onTeamsChanged={reloadTeams} onOpenProject={(projectId) => openProject(projectId)} />
                    : view === 'inbox' ? <InboxView user={user} workspace={user.current_workspace} />
                    : view === 'portfolios' ? <PortfoliosView workspace={user.current_workspace} onOpenProject={(projectId) => openProject(projectId)} />
                    : view === 'goals' ? <GoalsView workspace={user.current_workspace} />
                    : view === 'reporting' ? <ReportingView workspace={user.current_workspace} />
                    : view === 'admin' ? <AdminView />
                    : <HomeDashboard userName={user.name} workspace={user.current_workspace} onCreateTask={() => navigate('planning')} onOpenProject={(projectId, taskId) => openProject(projectId, taskId ?? null)} onNavigate={navigate} />}</div>
            </div>
        </div>
    );
}

function ProfileMenu({ name, email, initials, onOpenProfile, onOpenSettings, onSignOut }: { name: string; email: string; initials: string; onOpenProfile: () => void; onOpenSettings: () => void; onSignOut: () => void }) {
    const [open, setOpen] = useState(false);
    const containerRef = useRef<HTMLDivElement>(null);

    useEffect(() => {
        if (!open) {
            return;
        }

        function closeOnOutsideClick(event: MouseEvent) {
            if (containerRef.current && !containerRef.current.contains(event.target as Node)) {
                setOpen(false);
            }
        }

        function closeOnEscape(event: KeyboardEvent) {
            if (event.key === 'Escape') {
                setOpen(false);
            }
        }

        document.addEventListener('mousedown', closeOnOutsideClick);
        document.addEventListener('keydown', closeOnEscape);

        return () => {
            document.removeEventListener('mousedown', closeOnOutsideClick);
            document.removeEventListener('keydown', closeOnEscape);
        };
    }, [open]);

    const choose = (action: () => void) => () => { setOpen(false); action(); };
    const itemClass = 'flex w-full items-center gap-2.5 rounded-lg px-3 py-2 text-left text-sm hover:bg-[#eef1ea] dark:hover:bg-[#232b34]';

    return (
        <div ref={containerRef} className="relative">
            <button type="button" aria-label="Account menu" aria-haspopup="menu" aria-expanded={open} onClick={() => setOpen((value) => !value)} className="grid size-9 place-items-center rounded-full bg-brand-100 text-xs font-bold text-brand-700 transition hover:ring-2 hover:ring-brand-200 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-400 dark:bg-brand-900 dark:text-brand-300 dark:hover:ring-brand-800">{initials}</button>
            {open && (
                <Card role="menu" className="absolute right-0 top-12 z-50 w-64 animate-pop-in overflow-hidden p-1">
                    <div className="border-b border-[#dce3dc] px-3 py-2.5 dark:border-[#313d48]"><strong className="block truncate text-sm">{name}</strong><span className="block truncate text-xs text-[#68736c] dark:text-[#9aa8b2]">{email}</span></div>
                    <div className="grid gap-0.5 pt-1">
                        <button type="button" role="menuitem" className={itemClass} onClick={choose(onOpenProfile)}><UserRound size={15} />Profile</button>
                        <button type="button" role="menuitem" className={itemClass} onClick={choose(onOpenSettings)}><Settings size={15} />Settings</button>
                        <button type="button" role="menuitem" className={itemClass} onClick={choose(onSignOut)}><LogOut size={15} />Sign out</button>
                    </div>
                </Card>
            )}
        </div>
    );
}

function VerificationBanner() {
    const [message, setMessage] = useState('Verify your email to secure your account and enable all workspace features.');
    async function resend() { await csrf(); const response = await api<{ message: string }>('/api/v1/email/verification-notification', { method: 'POST' }); setMessage(response.message); }
    return <div className="flex flex-wrap items-center justify-between gap-3 bg-[#f4ecd9] px-5 py-3 text-sm text-[#76511f] dark:bg-[#342c1e] dark:text-[#e4b976]"><span>{message}</span><button className="font-bold underline" onClick={resend}>Resend verification</button></div>;
}

function SettingsView({ user, onUserChange }: { user: User; onUserChange: (user: User) => void }) {
    const [message, setMessage] = useState('');
    const [preferences, setPreferences] = useState<Preferences>(user.notification_preferences ?? initialPreferences);
    async function saveProfile(event: FormEvent<HTMLFormElement>) { event.preventDefault(); const data = Object.fromEntries(new FormData(event.currentTarget).entries()); await csrf(); const response = await api<{ data: User }>('/api/v1/me', { method: 'PATCH', body: JSON.stringify(data) }); onUserChange(response.data); setMessage('Profile saved.'); }
    async function savePreferences() { await csrf(); await api('/api/v1/notification-preferences', { method: 'PUT', body: JSON.stringify(preferences) }); setMessage('Notification preferences saved.'); }
    async function createWorkspace(event: FormEvent<HTMLFormElement>) { event.preventDefault(); const data = Object.fromEntries(new FormData(event.currentTarget).entries()); await csrf(); await api('/api/v1/workspaces', { method: 'POST', body: JSON.stringify(data) }); const response = await api<{ data: User }>('/api/v1/me'); onUserChange(response.data); setMessage('Workspace created.'); event.currentTarget.reset(); }
    return <main className="mx-auto max-w-5xl p-4 sm:p-6 lg:p-8"><div className="mb-7"><p className="text-sm text-brand-600 dark:text-brand-300">Account and workspace</p><h1 className="text-3xl font-semibold tracking-[-.045em]">Settings</h1></div>{message && <p className="mb-5 rounded-xl bg-brand-50 p-3 text-sm text-brand-700 dark:bg-brand-900 dark:text-brand-300">{message}</p>}<div className="grid gap-6 lg:grid-cols-2"><Card className="p-5"><h2 className="mb-5 font-bold">Profile</h2><form className="grid gap-4" onSubmit={saveProfile}><Field label="Name" name="name" defaultValue={user.name} errors={{}} /><Field label="Email" name="email" type="email" defaultValue={user.email} errors={{}} /><Field label="Timezone" name="timezone" defaultValue={user.timezone} errors={{}} /><div className="grid gap-2"><Label htmlFor="locale">Language</Label><select id="locale" name="locale" defaultValue={user.locale} className="h-11 rounded-xl border border-[#dce3dc] bg-white px-3 dark:border-[#313d48] dark:bg-[#1a2027]"><option value="en">English</option><option value="bn">বাংলা</option></select></div><Button type="submit">Save profile</Button></form></Card><Card className="p-5"><h2 className="mb-5 font-bold">Create workspace</h2><form className="grid gap-4" onSubmit={createWorkspace}><Field label="Workspace name" name="name" placeholder="Design Team" errors={{}} /><input type="hidden" name="timezone" value={user.timezone} /><Button type="submit">Create workspace</Button></form></Card><Card className="p-5 lg:col-span-2"><h2 className="mb-5 font-bold">Notifications</h2><div className="grid gap-3 sm:grid-cols-2">{preferenceLabels.map(([key, label]) => <label key={key} className="flex items-center justify-between gap-4 rounded-xl bg-[#f7f8f4] p-3 dark:bg-[#232b34]"><span className="text-sm font-semibold">{label}</span><input type="checkbox" checked={Boolean(preferences[key])} onChange={(event) => setPreferences({ ...preferences, [key]: event.target.checked })} className="size-4 accent-[#245b45]" /></label>)}</div><Button className="mt-5" onClick={savePreferences}>Save notifications</Button></Card></div></main>;
}

function SettingsViewV2({ user, onUserChange }: { user: User; onUserChange: (user: User) => void }) {
    const [message, setMessage] = useState('');
    const settingsSections = ['profile', 'workspace', 'notifications', 'preferences', 'asana'] as const;
    const [sectionSegment, setSectionSegment] = useRouteSegment(0);
    const section = settingsSections.find((candidate) => candidate === sectionSegment) ?? 'profile';
    const setSection = (next: typeof section) => setSectionSegment(next);
    const [preferences, setPreferences] = useState<Preferences>(user.notification_preferences ?? initialPreferences);
    async function saveProfile(event: FormEvent<HTMLFormElement>) { event.preventDefault(); const data = Object.fromEntries(new FormData(event.currentTarget).entries()); await csrf(); const response = await api<{ data: User }>('/api/v1/me', { method: 'PATCH', body: JSON.stringify(data) }); onUserChange(response.data); setMessage('Profile saved.'); }
    async function savePreferences() { await csrf(); await api('/api/v1/notification-preferences', { method: 'PUT', body: JSON.stringify(preferences) }); setMessage('Notification preferences saved.'); }
    async function createWorkspace(event: FormEvent<HTMLFormElement>) { event.preventDefault(); const data = Object.fromEntries(new FormData(event.currentTarget).entries()); await csrf(); await api('/api/v1/workspaces', { method: 'POST', body: JSON.stringify(data) }); const response = await api<{ data: User }>('/api/v1/me'); onUserChange(response.data); setMessage('Workspace created.'); event.currentTarget.reset(); }
    const sections = [{ id: 'profile', label: 'Profile', icon: <Users size={16} />, description: 'Personal details' }, { id: 'workspace', label: 'Workspace', icon: <FolderKanban size={16} />, description: 'Create and manage spaces' }, { id: 'notifications', label: 'Notifications', icon: <Bell size={16} />, description: 'Email and inbox alerts' }, { id: 'preferences', label: 'Preferences', icon: <Settings size={16} />, description: 'Language and appearance' }, { id: 'asana', label: 'Asana import', icon: <Download size={16} />, description: 'Bring work over from Asana' }] as const;
    return <main className="mx-auto max-w-6xl p-4 sm:p-6 lg:p-8"><div className="mb-7"><p className="text-sm text-brand-600 dark:text-brand-300">Account and workspace</p><h1 className="text-3xl font-semibold tracking-[-.045em]">Settings</h1></div><div className="grid gap-6 lg:grid-cols-[220px_minmax(0,1fr)]"><aside className="h-fit rounded-2xl border border-[#dce3dc] bg-white p-2 dark:border-[#313d48] dark:bg-[#1a2027]"><p className="px-3 pb-2 pt-2 text-[11px] font-bold uppercase tracking-[.12em] text-[#78827b]">Settings</p>{sections.map((item) => <button key={item.id} onClick={() => setSection(item.id)} className={`flex w-full items-start gap-3 rounded-xl px-3 py-3 text-left transition ${section === item.id ? 'bg-brand-50 text-brand-700 dark:bg-brand-900 dark:text-brand-300' : 'text-[#536058] hover:bg-[#f4f6f1] dark:text-[#a9b5bd] dark:hover:bg-[#232b34]'}`}>{item.icon}<span><strong className="block text-sm">{item.label}</strong><small className="text-[11px] opacity-70">{item.description}</small></span></button>)}</aside><div className="min-w-0">{message && <p className="mb-5 rounded-xl bg-brand-50 p-3 text-sm text-brand-700 dark:bg-brand-900 dark:text-brand-300">{message}</p>}{section === 'profile' && <Card className="p-5 sm:p-6"><h2 className="mb-1 text-lg font-bold">Profile</h2><p className="mb-5 text-sm text-[#68736c] dark:text-[#9aa8b2]">Manage your personal information and locale.</p><form className="grid max-w-2xl gap-4" onSubmit={saveProfile}><Field label="Name" name="name" defaultValue={user.name} errors={{}} /><Field label="Email" name="email" type="email" defaultValue={user.email} errors={{}} /><Field label="Timezone" name="timezone" defaultValue={user.timezone} errors={{}} /><div className="grid gap-2"><Label htmlFor="locale-v2">Language</Label><select id="locale-v2" name="locale" defaultValue={user.locale} className="h-11 rounded-xl border border-[#dce3dc] bg-white px-3 dark:border-[#313d48] dark:bg-[#1a2027]"><option value="en">English</option><option value="bn">বাংলা</option></select></div><Button type="submit">Save profile</Button></form></Card>}{section === 'workspace' && <Card className="p-5 sm:p-6"><h2 className="mb-1 text-lg font-bold">Workspace</h2><p className="mb-5 text-sm text-[#68736c] dark:text-[#9aa8b2]">Create a new workspace for another team or initiative.</p><form className="grid max-w-xl gap-4" onSubmit={createWorkspace}><Field label="Workspace name" name="name" placeholder="Design Team" errors={{}} /><input type="hidden" name="timezone" value={user.timezone} /><Button type="submit">Create workspace</Button></form><div className="mt-8 border-t border-[#dce3dc] pt-5 dark:border-[#313d48]"><h3 className="font-bold">Your workspaces</h3><div className="mt-3 grid gap-2 sm:grid-cols-2">{user.workspaces.map((workspace) => <div key={workspace.id} className="rounded-xl bg-[#f7f8f4] p-3 text-sm dark:bg-[#232b34]"><strong>{workspace.name}</strong><small className="mt-1 block text-[#68736c] dark:text-[#9aa8b2]">{workspace.role}</small></div>)}</div></div></Card>}{section === 'notifications' && <Card className="p-5 sm:p-6"><h2 className="mb-1 text-lg font-bold">Notifications</h2><p className="mb-5 text-sm text-[#68736c] dark:text-[#9aa8b2]">Choose which activity reaches your inbox and email.</p><div className="grid gap-3 sm:grid-cols-2">{preferenceLabels.map(([key, label]) => <label key={key} className="flex items-center justify-between gap-4 rounded-xl bg-[#f7f8f4] p-3 dark:bg-[#232b34]"><span className="text-sm font-semibold">{label}</span><input type="checkbox" checked={Boolean(preferences[key])} onChange={(event) => setPreferences({ ...preferences, [key]: event.target.checked })} className="size-4 accent-[#245b45]" /></label>)}</div><Button className="mt-5" onClick={savePreferences}>Save notifications</Button></Card>}{section === 'notifications' && <PushSettings enabled={preferences.push_notifications} />}{section === 'asana' && <AsanaImportSettings workspace={user.current_workspace} />}{section === 'preferences' && <Card className="p-5 sm:p-6"><h2 className="mb-1 text-lg font-bold">Preferences</h2><p className="mb-5 text-sm text-[#68736c] dark:text-[#9aa8b2]">Your display and language preferences are saved with your profile.</p><div className="grid gap-3 sm:grid-cols-2"><div className="rounded-xl bg-[#f7f8f4] p-4 dark:bg-[#232b34]"><strong>Language</strong><p className="mt-1 text-sm text-[#68736c] dark:text-[#9aa8b2]">Change language from the Profile section.</p></div><div className="rounded-xl bg-[#f7f8f4] p-4 dark:bg-[#232b34]"><strong>Theme</strong><p className="mt-1 text-sm text-[#68736c] dark:text-[#9aa8b2]">Use the sun/moon control in the top bar.</p></div></div></Card>}</div></div></main>;
}

function Brand({ inverse = false }: { inverse?: boolean; compact?: boolean }) { return <a href="/app" className={`inline-flex items-center gap-2.5 font-bold tracking-tight ${inverse ? 'text-white' : ''}`}><span className={`grid size-8 grid-cols-3 items-end gap-0.5 rounded-[10px] p-2 ${inverse ? 'bg-white' : 'bg-brand-600 dark:bg-brand-300'}`}><span className={`h-1.5 rounded-sm ${inverse ? 'bg-brand-900' : 'bg-white dark:bg-brand-900'}`} /><span className={`h-4 rounded-sm ${inverse ? 'bg-brand-900' : 'bg-white dark:bg-brand-900'}`} /><span className={`h-2.5 rounded-sm ${inverse ? 'bg-brand-900' : 'bg-white dark:bg-brand-900'}`} /></span><span>WeberFlow</span></a>; }
/**
 * A sidebar link. When the sidebar is collapsed (desktop only) it shows just its icon, with the label as a tooltip.
 */
function NavButton({ icon, label, badge, active, collapsed = false, onClick }: { icon: ReactNode; label: string; badge?: string; active?: boolean; collapsed?: boolean; onClick?: () => void }) { return <button title={collapsed ? label : undefined} aria-label={label} aria-current={active ? 'page' : undefined} className={`flex min-w-0 items-center gap-3 rounded-lg px-3 py-2.5 text-left text-sm ${collapsed ? 'lg:justify-center lg:px-0' : ''} ${active ? 'bg-brand-50 font-bold text-brand-700 dark:bg-brand-900 dark:text-brand-300' : 'text-[#536058] hover:bg-[#eef1ea] dark:text-[#a9b5bd] dark:hover:bg-[#232b34]'}`} onClick={onClick}><span className="shrink-0">{icon}</span><span className={`flex-1 truncate ${collapsed ? 'lg:hidden' : ''}`}>{label}</span>{badge && <span className={`rounded-full bg-brand-100 px-1.5 text-[10px] font-bold text-brand-700 ${collapsed ? 'lg:hidden' : ''}`}>{badge}</span>}</button>; }
function NavHeading({ collapsed, children }: { collapsed: boolean; children: ReactNode }) { return collapsed ? <><p className="mt-6 px-3 text-[11px] font-bold uppercase tracking-[.12em] text-[#78827b] lg:hidden">{children}</p><hr className="mx-2 my-2 hidden border-[#dce3dc] dark:border-[#313d48] lg:block" /></> : <p className="mt-6 px-3 text-[11px] font-bold uppercase tracking-[.12em] text-[#78827b]">{children}</p>; }

const container = document.getElementById('app');
if (!container) throw new Error('WeberFlow application root was not found.');
// In development, hot reload can run this file again; reuse the existing root instead of mounting a second one.
const appWindow = window as Window & { weberflowRoot?: Root };
appWindow.weberflowRoot ??= createRoot(container);
appWindow.weberflowRoot.render(<StrictMode><App /></StrictMode>);
