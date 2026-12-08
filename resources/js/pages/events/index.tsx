import { Head, Link, router } from '@inertiajs/react';
import { NativeSelect } from '@/components/native-select';
import { StatusBadge } from '@/components/status-badge';
import { WorkspaceSwitcher } from '@/components/workspace-switcher';
import {
    EVENT_STATUSES,
    eventPath,
    eventsPath,
    formatDateTime,
    timeAgo,
} from '@/lib/events';
import type {
    EventRow,
    EventStatus,
    SourceSummary,
    WorkspaceSummary,
} from '@/lib/events';

type Props = {
    workspace: WorkspaceSummary;
    workspaces: WorkspaceSummary[];
    sources: SourceSummary[];
    filters: { source: string | null; status: EventStatus | null };
    events: EventRow[];
    nextCursor: string | null;
    prevCursor: string | null;
};

export default function EventsIndex({
    workspace,
    workspaces,
    sources,
    filters,
    events,
    nextCursor,
    prevCursor,
}: Props) {
    const filterQuery = {
        source: filters.source ?? undefined,
        status: filters.status ?? undefined,
    };
    const hasFilters = Boolean(filters.source || filters.status);

    const setFilter = (key: 'source' | 'status', value: string) => {
        router.get(
            eventsPath(workspace.id, {
                ...filterQuery,
                [key]: value || undefined,
            }),
            {},
            { preserveState: true, replace: true },
        );
    };

    return (
        <>
            <Head title="Events" />
            <div className="flex flex-1 flex-col gap-4 p-4">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div className="flex items-center gap-3">
                        <h1 className="text-xl font-semibold">Events</h1>
                        <WorkspaceSwitcher
                            workspaces={workspaces}
                            currentId={workspace.id}
                        />
                    </div>

                    <div className="flex flex-wrap items-center gap-2">
                        <NativeSelect
                            aria-label="Filter by source"
                            value={filters.source ?? ''}
                            onChange={(event) =>
                                setFilter('source', event.target.value)
                            }
                        >
                            <option value="">All sources</option>
                            {sources.map((source) => (
                                <option key={source.id} value={source.id}>
                                    {source.name}
                                </option>
                            ))}
                        </NativeSelect>

                        <NativeSelect
                            aria-label="Filter by status"
                            value={filters.status ?? ''}
                            onChange={(event) =>
                                setFilter('status', event.target.value)
                            }
                        >
                            <option value="">All statuses</option>
                            {EVENT_STATUSES.map((status) => (
                                <option key={status} value={status}>
                                    {status}
                                </option>
                            ))}
                        </NativeSelect>

                        {hasFilters && (
                            <Link
                                href={eventsPath(workspace.id)}
                                className="text-sm text-muted-foreground underline-offset-4 hover:underline"
                            >
                                Clear filters
                            </Link>
                        )}
                    </div>
                </div>

                {events.length === 0 ? (
                    <div className="flex flex-1 flex-col items-center justify-center gap-1 rounded-xl border border-dashed p-12 text-center">
                        <p className="font-medium">
                            {hasFilters
                                ? 'No events match these filters'
                                : 'No events yet'}
                        </p>
                        <p className="max-w-md text-sm text-muted-foreground">
                            {hasFilters
                                ? 'Try clearing a filter.'
                                : 'Events appear here as soon as a webhook reaches one of this workspace’s ingest URLs.'}
                        </p>
                    </div>
                ) : (
                    <div className="overflow-x-auto rounded-xl border">
                        <table className="w-full text-left text-sm">
                            <thead className="border-b bg-muted/40 text-xs text-muted-foreground uppercase">
                                <tr>
                                    <th className="px-4 py-2 font-medium">
                                        Status
                                    </th>
                                    <th className="px-4 py-2 font-medium">
                                        Event
                                    </th>
                                    <th className="px-4 py-2 font-medium">
                                        Source
                                    </th>
                                    <th className="px-4 py-2 font-medium">
                                        Received
                                    </th>
                                    <th className="px-4 py-2 text-right font-medium">
                                        Attempts
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {events.map((event) => (
                                    <tr
                                        key={event.id}
                                        onClick={() =>
                                            router.visit(
                                                eventPath(
                                                    workspace.id,
                                                    event.id,
                                                ),
                                            )
                                        }
                                        className="cursor-pointer border-b last:border-0 hover:bg-muted/50"
                                    >
                                        <td className="px-4 py-3">
                                            <StatusBadge status={event.status} />
                                        </td>
                                        <td className="px-4 py-3">
                                            <Link
                                                href={eventPath(
                                                    workspace.id,
                                                    event.id,
                                                )}
                                                onClick={(e) =>
                                                    e.stopPropagation()
                                                }
                                                className="font-medium hover:underline"
                                            >
                                                {event.type ?? 'Event'}
                                            </Link>
                                            <div className="font-mono text-xs text-muted-foreground">
                                                {event.id}
                                            </div>
                                        </td>
                                        <td className="px-4 py-3">
                                            {event.source_name}
                                        </td>
                                        <td className="px-4 py-3 whitespace-nowrap">
                                            <span
                                                title={formatDateTime(
                                                    event.received_at,
                                                )}
                                            >
                                                {timeAgo(event.received_at)}
                                            </span>
                                        </td>
                                        <td className="px-4 py-3 text-right tabular-nums">
                                            {event.attempts}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}

                {(prevCursor || nextCursor) && (
                    <div className="flex items-center justify-between text-sm">
                        {prevCursor ? (
                            <Link
                                href={eventsPath(workspace.id, {
                                    ...filterQuery,
                                    cursor: prevCursor,
                                })}
                                className="rounded-md border px-3 py-1.5 hover:bg-muted"
                            >
                                ← Newer
                            </Link>
                        ) : (
                            <span />
                        )}
                        {nextCursor ? (
                            <Link
                                href={eventsPath(workspace.id, {
                                    ...filterQuery,
                                    cursor: nextCursor,
                                })}
                                className="rounded-md border px-3 py-1.5 hover:bg-muted"
                            >
                                Older →
                            </Link>
                        ) : (
                            <span />
                        )}
                    </div>
                )}
            </div>
        </>
    );
}

EventsIndex.layout = {
    breadcrumbs: [
        {
            title: 'Events',
            href: '/dashboard',
        },
    ],
};
