import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { LiveIndicator } from '@/components/live-indicator';
import { NativeSelect } from '@/components/native-select';
import { StatusBadge } from '@/components/status-badge';
import { WorkspaceSwitcher } from '@/components/workspace-switcher';
import { WorkspaceTabs } from '@/components/workspace-tabs';
import { useWorkspaceChannel } from '@/hooks/use-realtime';
import {
    EVENT_STATUSES,
    eventPath,
    eventsPath,
    formatDateTime,
    rowFromReceived,
    timeAgo,
} from '@/lib/events';
import { sourcesPath } from '@/lib/sources';
import type {
    EventRow,
    EventStatus,
    SourceSummary,
    WorkspaceSummary,
} from '@/lib/events';

const MAX_LIVE_ROWS = 100;
const HIGHLIGHT_MS = 4000;

type Props = {
    workspace: WorkspaceSummary;
    workspaces: WorkspaceSummary[];
    sources: SourceSummary[];
    filters: {
        source: string | null;
        status: EventStatus | null;
        q: string | null;
    };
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
    const { errors } = usePage().props as unknown as {
        errors: Record<string, string>;
    };

    // The search box follows the URL (back button, clear filters, ...)
    const [term, setTerm] = useState(filters.q ?? '');
    const [syncedTerm, setSyncedTerm] = useState(filters.q);

    if (filters.q !== syncedTerm) {
        setSyncedTerm(filters.q);
        setTerm(filters.q ?? '');
    }

    // Rows start from the server-rendered page and are then updated live.
    const [syncedEvents, setSyncedEvents] = useState(events);
    const [rows, setRows] = useState(events);
    const [newCount, setNewCount] = useState(0);
    const [fresh, setFresh] = useState<string[]>([]);

    // A new page of data (navigation, filters) replaces the live rows.
    if (events !== syncedEvents) {
        setSyncedEvents(events);
        setRows(events);
        setNewCount(0);
    }

    const isFirstPage = prevCursor === null;

    useWorkspaceChannel(workspace.id, {
        onReceived: (incoming) => {
            // Payloads are not broadcast, so search results cannot be matched in the browser
            if (filters.q) {
                return;
            }

            const matches =
                (!filters.source || filters.source === incoming.source_id) &&
                (!filters.status || filters.status === incoming.status);

            if (!matches) {
                return;
            }

            // Newer events only belong at the top of the first page
            if (!isFirstPage) {
                setNewCount((count) => count + 1);

                return;
            }

            setRows((current) =>
                current.some((row) => row.id === incoming.id)
                    ? current
                    : [rowFromReceived(incoming), ...current].slice(
                          0,
                          MAX_LIVE_ROWS,
                      ),
            );
            setFresh((ids) => [...ids, incoming.id]);
            window.setTimeout(
                () =>
                    setFresh((ids) => ids.filter((id) => id !== incoming.id)),
                HIGHLIGHT_MS,
            );
        },
        onStatusChanged: (change) => {
            setRows((current) =>
                current.flatMap((row) => {
                    if (row.id !== change.id) {
                        return [row];
                    }

                    // With a status filter active, rows that no longer match disappear
                    if (filters.status && filters.status !== change.status) {
                        return [];
                    }

                    return [
                        {
                            ...row,
                            status: change.status,
                            attempts: change.attempts,
                        },
                    ];
                }),
            );
        },
    });

    const filterQuery = {
        source: filters.source ?? undefined,
        status: filters.status ?? undefined,
        q: filters.q ?? undefined,
    };
    const hasFilters = Boolean(filters.source || filters.status || filters.q);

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
                <WorkspaceTabs workspaceId={workspace.id} active="events" />

                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div className="flex items-center gap-3">
                        <h1 className="text-xl font-semibold">Events</h1>
                        <LiveIndicator />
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
                            className="capitalize"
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

                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        router.get(
                            eventsPath(workspace.id, {
                                ...filterQuery,
                                q: term.trim() || undefined,
                            }),
                            {},
                            { preserveState: true, replace: true },
                        );
                    }}
                    className="flex flex-col gap-1"
                >
                    <div className="flex gap-2">
                        <input
                            type="search"
                            value={term}
                            onChange={(e) => setTerm(e.target.value)}
                            placeholder="Search payloads, e.g. type=invoice.paid"
                            aria-label="Search payloads"
                            className="h-9 w-full max-w-xl rounded-md border border-input bg-transparent px-3 text-sm shadow-xs outline-none focus-visible:ring-2 focus-visible:ring-ring/50 dark:bg-input/30"
                        />
                        <button
                            type="submit"
                            className="h-9 rounded-md border px-3 text-sm font-medium hover:bg-muted"
                        >
                            Search
                        </button>
                    </div>
                    {errors.q ? (
                        <p className="text-sm text-red-700 dark:text-red-400">
                            {errors.q}
                        </p>
                    ) : (
                        <p className="text-xs text-muted-foreground">
                            Match fields with <code>key=value</code> (nested:{' '}
                            <code>data.object.id=cus_1</code>), or paste a JSON
                            fragment. Plain text matches an idempotency key or
                            event ID.
                            {filters.q
                                ? ' New events are not added live while a search is active.'
                                : ''}
                        </p>
                    )}
                </form>

                {newCount > 0 && (
                    <Link
                        href={eventsPath(workspace.id, filterQuery)}
                        className="rounded-md border border-emerald-300 bg-emerald-50 px-3 py-2 text-sm text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-300"
                    >
                        {newCount} new {newCount === 1 ? 'event' : 'events'} ·
                        Show latest
                    </Link>
                )}

                {rows.length === 0 ? (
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
                        {!hasFilters && sources.length === 0 && (
                            <Link
                                href={sourcesPath(workspace.id)}
                                className="mt-2 text-sm font-medium underline-offset-4 hover:underline"
                            >
                                Create your first source →
                            </Link>
                        )}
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
                                {rows.map((event) => (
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
                                        className={`cursor-pointer border-b transition-colors duration-1000 last:border-0 hover:bg-muted/50 ${fresh.includes(event.id) ? 'bg-emerald-50 dark:bg-emerald-950/30' : ''}`}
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
