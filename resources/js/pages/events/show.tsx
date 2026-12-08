import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { LiveIndicator } from '@/components/live-indicator';
import { StatusBadge } from '@/components/status-badge';
import { useWorkspaceChannel } from '@/hooks/use-realtime';
import { eventsPath, formatDateTime, replayPath } from '@/lib/events';
import type { EventDetail, WorkspaceSummary } from '@/lib/events';
import { cn } from '@/lib/utils';

type Props = {
    workspace: WorkspaceSummary;
    event: EventDetail;
};

const codeBlock =
    'max-h-96 overflow-auto rounded-md bg-muted p-3 font-mono text-xs break-all whitespace-pre-wrap';

export default function EventShow({ workspace, event }: Props) {
    const headerEntries = Object.entries(event.headers);
    const [replaying, setReplaying] = useState(false);
    const { errors } = usePage().props as unknown as {
        errors: Record<string, string>;
    };

    const replay = () => {
        if (
            !window.confirm(
                'Send this event again to the destinations that have not received it?',
            )
        ) {
            return;
        }

        router.post(
            replayPath(workspace.id, event.id),
            {},
            {
                preserveScroll: true,
                onStart: () => setReplaying(true),
                onFinish: () => setReplaying(false),
            },
        );
    };

    // Refresh this page's data whenever a delivery attempt changes this event
    useWorkspaceChannel(workspace.id, {
        onStatusChanged: (change) => {
            if (change.id === event.id) {
                router.reload({ only: ['event'] });
            }
        },
    });

    return (
        <>
            <Head title={event.type ?? 'Event'} />
            <div className="flex flex-1 flex-col gap-6 p-4">
                <div className="flex flex-col gap-3">
                    <Link
                        href={eventsPath(workspace.id)}
                        className="w-fit text-sm text-muted-foreground hover:underline"
                    >
                        ← Back to events
                    </Link>

                    <div className="flex flex-wrap items-center gap-3">
                        <h1 className="text-xl font-semibold">
                            {event.type ?? 'Event'}
                        </h1>
                        <StatusBadge status={event.status} />
                        <LiveIndicator />
                        {event.status === 'failed' && (
                            <button
                                type="button"
                                disabled={replaying}
                                onClick={replay}
                                className="ml-auto rounded-md border px-3 py-1.5 text-sm font-medium hover:bg-muted disabled:opacity-50"
                            >
                                {replaying
                                    ? 'Replaying…'
                                    : 'Replay failed deliveries'}
                            </button>
                        )}
                    </div>
                    {errors.replay && (
                        <p className="text-sm text-red-700 dark:text-red-400">
                            {errors.replay}
                        </p>
                    )}

                    <dl className="grid gap-x-8 gap-y-2 text-sm sm:grid-cols-2 lg:grid-cols-4">
                        <div>
                            <dt className="text-muted-foreground">Event ID</dt>
                            <dd className="font-mono text-xs break-all">
                                {event.id}
                            </dd>
                        </div>
                        <div>
                            <dt className="text-muted-foreground">Source</dt>
                            <dd>{event.source.name}</dd>
                        </div>
                        <div>
                            <dt className="text-muted-foreground">Received</dt>
                            <dd>{formatDateTime(event.received_at)}</dd>
                        </div>
                        <div>
                            <dt className="text-muted-foreground">
                                Idempotency key
                            </dt>
                            <dd className="font-mono text-xs break-all">
                                {event.idempotency_key ?? '—'}
                            </dd>
                        </div>
                    </dl>
                </div>

                <section className="flex flex-col gap-3">
                    <h2 className="text-base font-semibold">
                        Delivery attempts
                    </h2>

                    {event.attempts.length === 0 ? (
                        <p className="rounded-xl border border-dashed p-6 text-sm text-muted-foreground">
                            No delivery attempts yet.
                        </p>
                    ) : (
                        <ol className="flex flex-col gap-3">
                            {event.attempts.map((attempt) => {
                                const succeeded =
                                    attempt.status_code !== null &&
                                    attempt.status_code >= 200 &&
                                    attempt.status_code < 300;

                                return (
                                    <li
                                        key={attempt.id}
                                        className="rounded-xl border p-4"
                                    >
                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                            <div className="flex flex-wrap items-center gap-2">
                                                <span className="text-sm font-medium">
                                                    Attempt{' '}
                                                    {attempt.attempt_number}
                                                </span>
                                                <span
                                                    className={cn(
                                                        'rounded-md px-2 py-0.5 text-xs font-medium',
                                                        succeeded
                                                            ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300'
                                                            : 'bg-red-100 text-red-800 dark:bg-red-900/40 dark:text-red-300',
                                                    )}
                                                >
                                                    {attempt.status_code ??
                                                        'No response'}
                                                </span>
                                            </div>
                                            <span className="text-xs text-muted-foreground">
                                                {formatDateTime(
                                                    attempt.attempted_at,
                                                )}{' '}
                                                · {attempt.latency_ms} ms
                                            </span>
                                        </div>

                                        <div className="mt-2 text-sm">
                                            <span className="text-muted-foreground">
                                                To{' '}
                                            </span>
                                            {attempt.destination_name ??
                                                'Deleted destination'}
                                            {attempt.destination_url && (
                                                <span className="ml-2 font-mono text-xs break-all text-muted-foreground">
                                                    {attempt.destination_url}
                                                </span>
                                            )}
                                        </div>

                                        {attempt.error && (
                                            <p className="mt-2 text-sm text-red-700 dark:text-red-400">
                                                {attempt.error}
                                            </p>
                                        )}

                                        {attempt.response_body && (
                                            <details className="mt-2">
                                                <summary className="cursor-pointer text-sm text-muted-foreground">
                                                    Response body
                                                </summary>
                                                <pre
                                                    className={cn(
                                                        codeBlock,
                                                        'mt-2',
                                                    )}
                                                >
                                                    {attempt.response_body}
                                                </pre>
                                            </details>
                                        )}
                                    </li>
                                );
                            })}
                        </ol>
                    )}
                </section>

                <section className="flex flex-col gap-3">
                    <h2 className="text-base font-semibold">Payload</h2>
                    <pre className={codeBlock}>
                        {JSON.stringify(event.payload, null, 2)}
                    </pre>
                </section>

                <section className="flex flex-col gap-2">
                    <details>
                        <summary className="cursor-pointer text-base font-semibold">
                            Headers ({headerEntries.length})
                        </summary>
                        <dl className="mt-3 grid gap-1 rounded-md bg-muted p-3 font-mono text-xs">
                            {headerEntries.map(([name, value]) => (
                                <div key={name} className="break-all">
                                    <dt className="inline text-muted-foreground">
                                        {name}:{' '}
                                    </dt>
                                    <dd className="inline">
                                        {Array.isArray(value)
                                            ? value.join(', ')
                                            : String(value)}
                                    </dd>
                                </div>
                            ))}
                        </dl>
                    </details>

                    <details>
                        <summary className="cursor-pointer text-base font-semibold">
                            Raw body
                        </summary>
                        <pre className={cn(codeBlock, 'mt-3')}>
                            {event.raw_body}
                        </pre>
                    </details>
                </section>
            </div>
        </>
    );
}

EventShow.layout = {
    breadcrumbs: [
        {
            title: 'Events',
            href: '/dashboard',
        },
        {
            title: 'Event',
            href: '/dashboard',
        },
    ],
};
