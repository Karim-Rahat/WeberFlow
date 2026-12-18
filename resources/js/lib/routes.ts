import { useCallback, useSyncExternalStore } from 'react';

/**
 * Every screen has its own address, so any page can be shared or bookmarked:
 *
 *   /app/{workspace}/home
 *   /app/{workspace}/inbox[/notifications | /messages/{userId}]
 *   /app/{workspace}/projects                  project list
 *   /app/{workspace}/{projectId}[/{tab}]?task={taskId}
 *   /app/{workspace}/portfolios[/{portfolioId}]
 *   /app/{workspace}/goals[/{goalId}]
 *   /app/{workspace}/reporting
 *   /app/{workspace}/people
 *   /app/{workspace}/teams[/{teamId}]
 *   /app/{workspace}/admin[/{tab}]
 *   /app/{workspace}/settings[/{section}]
 */
export const pages = ['home', 'inbox', 'projects', 'portfolios', 'goals', 'reporting', 'people', 'teams', 'admin', 'settings'] as const;
export type Page = (typeof pages)[number];

export type AppLocation = {
    workspaceSlug: string | null;
    page: Page | null;
    projectId: number | null;
    /** Path parts after the page (or after the project id). */
    segments: string[];
    search: URLSearchParams;
};

const navigationEvent = 'weberflow:navigate';

function subscribe(onChange: () => void) {
    window.addEventListener('popstate', onChange);
    window.addEventListener(navigationEvent, onChange);

    return () => {
        window.removeEventListener('popstate', onChange);
        window.removeEventListener(navigationEvent, onChange);
    };
}

const currentHref = () => window.location.pathname + window.location.search;

export function parseLocation(pathname = window.location.pathname, search = window.location.search): AppLocation {
    const [first, second, ...rest] = pathname.replace(/^\/app\/?/, '').split('/').filter(Boolean).map(decodeURIComponent);
    const params = new URLSearchParams(search);

    if (!first || first === 'reset-password') {
        return { workspaceSlug: null, page: null, projectId: null, segments: [], search: params };
    }

    if (second && /^\d+$/.test(second)) {
        return { workspaceSlug: first, page: 'projects', projectId: Number(second), segments: rest, search: params };
    }

    const page = pages.find((candidate) => candidate === second) ?? null;

    return { workspaceSlug: first, page: page ?? (second ? null : 'home'), projectId: null, segments: page ? rest : [], search: params };
}

export function appPath(workspaceSlug: string, ...parts: (string | number | null | undefined)[]): string {
    const path = parts.filter((part) => part !== null && part !== undefined && part !== '').map((part) => encodeURIComponent(String(part)));

    return `/app/${encodeURIComponent(workspaceSlug)}${path.length ? `/${path.join('/')}` : ''}`;
}

/**
 * Change the address and tell every screen that reads it. Replace instead of push for corrections
 * that should not add a step to the back button.
 */
export function goTo(href: string, mode: 'push' | 'replace' = 'push') {
    if (href === currentHref()) {
        return;
    }

    window.history[mode === 'push' ? 'pushState' : 'replaceState']({}, '', href);
    window.dispatchEvent(new Event(navigationEvent));
}

/**
 * The current address, re-read whenever it changes (links, the back button, or {@see goTo}).
 */
export function useAppLocation(): AppLocation {
    const href = useSyncExternalStore(subscribe, currentHref);
    const [pathname, search = ''] = href.split('?');

    return parseLocation(pathname, search ? `?${search}` : '');
}

/**
 * One part of the address after the current page, kept in step with a screen's own state:
 * reading gives the value in the address, setting it moves the address (and the back button) with it.
 */
export function useRouteSegment(index: number): [string | null, (value: string | number | null, mode?: 'push' | 'replace') => void] {
    const location = useAppLocation();
    const value = location.segments[index] ?? null;

    const setValue = useCallback((next: string | number | null, mode: 'push' | 'replace' = 'push') => {
        const now = parseLocation();

        if (!now.workspaceSlug) {
            return;
        }

        const base = now.projectId !== null ? [now.projectId] : [now.page ?? 'home'];
        const kept = now.segments.slice(0, index);
        goTo(appPath(now.workspaceSlug, ...base, ...kept, next === null ? null : String(next)), mode);
    }, [index]);

    return [value, setValue];
}
