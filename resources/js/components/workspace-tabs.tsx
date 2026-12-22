import { Link } from '@inertiajs/react';
import { eventsPath } from '@/lib/events';
import { sourcesPath } from '@/lib/sources';
import { cn } from '@/lib/utils';
import { settingsPath } from '@/lib/workspaces';

export function WorkspaceTabs({
    workspaceId,
    active,
}: {
    workspaceId: number;
    active: 'events' | 'sources' | 'members';
}) {
    const tabs = [
        { key: 'events', label: 'Events', href: eventsPath(workspaceId) },
        { key: 'sources', label: 'Sources', href: sourcesPath(workspaceId) },
        { key: 'members', label: 'Members', href: settingsPath(workspaceId) },
    ] as const;

    return (
        <nav className="flex gap-1 border-b">
            {tabs.map((tab) => (
                <Link
                    key={tab.key}
                    href={tab.href}
                    className={cn(
                        '-mb-px border-b-2 px-3 py-2 text-sm font-medium',
                        tab.key === active
                            ? 'border-primary text-foreground'
                            : 'border-transparent text-muted-foreground hover:text-foreground',
                    )}
                >
                    {tab.label}
                </Link>
            ))}
        </nav>
    );
}
