import { Head, Link } from '@inertiajs/react';
import { CopyButton } from '@/components/copy-button';
import { linkButtonClass } from '@/components/form-controls';
import { WorkspaceTabs } from '@/components/workspace-tabs';
import type { WorkspaceSummary } from '@/lib/events';
import { newSourcePath, sourcePath } from '@/lib/sources';
import type { SourceRow } from '@/lib/sources';

type Props = {
    workspace: WorkspaceSummary;
    sources: SourceRow[];
    can_manage: boolean;
};

export default function SourcesIndex({
    workspace,
    sources,
    can_manage,
}: Props) {
    return (
        <>
            <Head title="Sources" />
            <div className="flex flex-1 flex-col gap-4 p-4">
                <WorkspaceTabs workspaceId={workspace.id} active="sources" />

                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h1 className="text-xl font-semibold">Sources</h1>
                        <p className="text-sm text-muted-foreground">
                            A source is a unique URL that a service (Stripe,
                            GitHub, your own app) sends webhooks to.
                        </p>
                    </div>
                    {can_manage && (
                        <Link
                            href={newSourcePath(workspace.id)}
                            className={linkButtonClass('primary')}
                        >
                            New source
                        </Link>
                    )}
                </div>

                {sources.length === 0 ? (
                    <div className="flex flex-1 flex-col items-center justify-center gap-1 rounded-xl border border-dashed p-12 text-center">
                        <p className="font-medium">No sources yet</p>
                        <p className="max-w-md text-sm text-muted-foreground">
                            {can_manage
                                ? 'Create a source to get an ingest URL, then add the destinations that should receive its events.'
                                : 'Ask a workspace owner or admin to create one.'}
                        </p>
                    </div>
                ) : (
                    <ul className="flex flex-col gap-3">
                        {sources.map((source) => (
                            <li
                                key={source.id}
                                className="flex flex-col gap-3 rounded-xl border p-4"
                            >
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <Link
                                            href={sourcePath(
                                                workspace.id,
                                                source.id,
                                            )}
                                            className="font-medium hover:underline"
                                        >
                                            {source.name}
                                        </Link>
                                        <span
                                            className={`rounded-md px-2 py-0.5 text-xs font-medium ${
                                                source.is_active
                                                    ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300'
                                                    : 'bg-neutral-100 text-neutral-700 dark:bg-neutral-800 dark:text-neutral-300'
                                            }`}
                                        >
                                            {source.is_active
                                                ? 'Active'
                                                : 'Paused'}
                                        </span>
                                        {source.has_secret && (
                                            <span className="rounded-md bg-neutral-100 px-2 py-0.5 text-xs font-medium text-neutral-700 dark:bg-neutral-800 dark:text-neutral-300">
                                                Signed
                                            </span>
                                        )}
                                    </div>
                                    <span className="text-sm text-muted-foreground">
                                        {source.destinations_count}{' '}
                                        {source.destinations_count === 1
                                            ? 'destination'
                                            : 'destinations'}
                                    </span>
                                </div>

                                <div className="flex flex-wrap items-center gap-2">
                                    <code className="min-w-0 flex-1 rounded-md bg-muted px-3 py-2 font-mono text-xs break-all">
                                        {source.ingest_url}
                                    </code>
                                    <CopyButton value={source.ingest_url} />
                                    <Link
                                        href={sourcePath(
                                            workspace.id,
                                            source.id,
                                        )}
                                        className={linkButtonClass()}
                                    >
                                        Manage
                                    </Link>
                                </div>
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </>
    );
}

SourcesIndex.layout = {
    breadcrumbs: [
        {
            title: 'Sources',
            href: '/sources',
        },
    ],
};
