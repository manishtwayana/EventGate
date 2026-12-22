import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { CopyButton } from '@/components/copy-button';
import { DestinationForm } from '@/components/destination-form';
import { ActionButton, Field, inputClass } from '@/components/form-controls';
import { WorkspaceTabs } from '@/components/workspace-tabs';
import type { WorkspaceSummary } from '@/lib/events';
import {
    destinationPath,
    destinationsPath,
    randomSecret,
    sourcePath,
    sourcesPath,
} from '@/lib/sources';
import type { DestinationRow, SourceDetail } from '@/lib/sources';

type Props = {
    workspace: WorkspaceSummary;
    source: SourceDetail;
    destinations: DestinationRow[];
    can_manage: boolean;
};

export default function SourceShow({
    workspace,
    source,
    destinations,
    can_manage,
}: Props) {
    const [adding, setAdding] = useState(false);
    const [editingId, setEditingId] = useState<string | null>(null);
    const [confirm, setConfirm] = useState('');
    const { errors } = usePage().props as unknown as {
        errors: Record<string, string>;
    };

    const settings = useForm({
        name: source.name,
        signature_header: source.signature_header ?? '',
        signing_secret: '',
        clear_secret: false,
        is_active: source.is_active,
    });

    const saveSettings = (e: React.FormEvent) => {
        e.preventDefault();
        settings.put(sourcePath(workspace.id, source.id), {
            preserveScroll: true,
            onSuccess: () => settings.reset('signing_secret', 'clear_secret'),
        });
    };

    const removeDestination = (destination: DestinationRow) => {
        if (
            !window.confirm(
                `Delete the destination “${destination.name}”? Deliveries to it stop, but its history is kept.`,
            )
        ) {
            return;
        }

        router.delete(
            destinationPath(workspace.id, source.id, destination.id),
            { preserveScroll: true },
        );
    };

    return (
        <>
            <Head title={source.name} />
            <div className="flex flex-1 flex-col gap-6 p-4">
                <WorkspaceTabs workspaceId={workspace.id} active="sources" />

                <div className="flex flex-col gap-1">
                    <Link
                        href={sourcesPath(workspace.id)}
                        className="w-fit text-sm text-muted-foreground hover:underline"
                    >
                        ← Back to sources
                    </Link>
                    <div className="flex flex-wrap items-center gap-3">
                        <h1 className="text-xl font-semibold">{source.name}</h1>
                        <span className="text-sm text-muted-foreground">
                            {source.is_active ? 'Active' : 'Paused'} ·{' '}
                            {source.events_count}{' '}
                            {source.events_count === 1 ? 'event' : 'events'}{' '}
                            received
                        </span>
                    </div>
                </div>

                <section className="flex flex-col gap-3 rounded-xl border p-4">
                    <h2 className="text-base font-semibold">Ingest URL</h2>
                    <div className="flex flex-wrap items-center gap-2">
                        <code className="min-w-0 flex-1 rounded-md bg-muted px-3 py-2 font-mono text-xs break-all">
                            {source.ingest_url}
                        </code>
                        <CopyButton value={source.ingest_url} />
                    </div>
                    <p className="text-sm text-muted-foreground">
                        Give this URL to the sender. Anyone who has it can send
                        events to this source
                        {source.has_secret
                            ? ', but requests without a valid signature are rejected.'
                            : ', so add a signing secret if the sender supports signatures.'}
                    </p>
                    <details>
                        <summary className="cursor-pointer text-sm text-muted-foreground">
                            Send a test request
                        </summary>
                        {source.has_secret ? (
                            <p className="mt-2 text-sm text-muted-foreground">
                                This source verifies signatures, so unsigned
                                requests get a 401. From the repository, run{' '}
                                <code>
                                    bash scripts/send-webhook.sh {source.id}{' '}
                                    &lt;secret&gt;
                                </code>
                                .
                            </p>
                        ) : (
                            <pre className="mt-2 overflow-auto rounded-md bg-muted p-3 font-mono text-xs whitespace-pre-wrap">
                                {`curl -X POST "${source.ingest_url}" \\
  -H "Content-Type: application/json" \\
  -d '{"type":"test.event"}'`}
                            </pre>
                        )}
                    </details>
                </section>

                {can_manage && (
                <section className="flex flex-col gap-3 rounded-xl border p-4">
                    <h2 className="text-base font-semibold">Settings</h2>
                    <form
                        onSubmit={saveSettings}
                        className="flex max-w-xl flex-col gap-4"
                    >
                        <Field
                            label="Name"
                            htmlFor="source-name"
                            error={settings.errors.name}
                        >
                            <input
                                id="source-name"
                                className={inputClass}
                                value={settings.data.name}
                                onChange={(e) =>
                                    settings.setData('name', e.target.value)
                                }
                                required
                            />
                        </Field>

                        <Field
                            label="Signature header"
                            htmlFor="source-header"
                            error={settings.errors.signature_header}
                            hint="The request header that carries the HMAC-SHA256 signature."
                        >
                            <input
                                id="source-header"
                                className={inputClass}
                                value={settings.data.signature_header}
                                onChange={(e) =>
                                    settings.setData(
                                        'signature_header',
                                        e.target.value,
                                    )
                                }
                            />
                        </Field>

                        <Field
                            label={
                                source.has_secret
                                    ? 'Replace signing secret'
                                    : 'Signing secret'
                            }
                            htmlFor="source-secret"
                            error={settings.errors.signing_secret}
                            hint={
                                source.has_secret
                                    ? 'A secret is set and is never shown again. Leave this blank to keep it.'
                                    : 'No secret is set, so requests are not verified.'
                            }
                        >
                            <div className="flex gap-2">
                                <input
                                    id="source-secret"
                                    autoComplete="off"
                                    className={inputClass}
                                    value={settings.data.signing_secret}
                                    onChange={(e) =>
                                        settings.setData(
                                            'signing_secret',
                                            e.target.value,
                                        )
                                    }
                                />
                                <ActionButton
                                    onClick={() =>
                                        settings.setData(
                                            'signing_secret',
                                            randomSecret(),
                                        )
                                    }
                                >
                                    Generate
                                </ActionButton>
                            </div>
                        </Field>

                        {source.has_secret && (
                            <label className="flex items-center gap-2 text-sm">
                                <input
                                    type="checkbox"
                                    className="size-4"
                                    checked={settings.data.clear_secret}
                                    onChange={(e) =>
                                        settings.setData(
                                            'clear_secret',
                                            e.target.checked,
                                        )
                                    }
                                />
                                Remove the signing secret (stop verifying
                                requests)
                            </label>
                        )}

                        <label className="flex items-center gap-2 text-sm">
                            <input
                                type="checkbox"
                                className="size-4"
                                checked={settings.data.is_active}
                                onChange={(e) =>
                                    settings.setData(
                                        'is_active',
                                        e.target.checked,
                                    )
                                }
                            />
                            Accept webhooks (untick to pause this source)
                        </label>

                        <div>
                            <ActionButton
                                type="submit"
                                variant="primary"
                                disabled={settings.processing}
                            >
                                Save settings
                            </ActionButton>
                        </div>
                    </form>
                </section>
                )}

                <section className="flex flex-col gap-3">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <h2 className="text-base font-semibold">
                                Destinations
                            </h2>
                            <p className="text-sm text-muted-foreground">
                                Every event received by this source is delivered
                                to each destination.
                            </p>
                        </div>
                        {can_manage && !adding && (
                            <ActionButton
                                variant="primary"
                                onClick={() => {
                                    setEditingId(null);
                                    setAdding(true);
                                }}
                            >
                                Add destination
                            </ActionButton>
                        )}
                    </div>

                    {adding && (
                        <div className="rounded-xl border p-4">
                            <DestinationForm
                                action={destinationsPath(
                                    workspace.id,
                                    source.id,
                                )}
                                method="post"
                                submitLabel="Add destination"
                                onDone={() => setAdding(false)}
                                onCancel={() => setAdding(false)}
                            />
                        </div>
                    )}

                    {destinations.length === 0 && !adding && (
                        <p className="rounded-xl border border-dashed p-6 text-sm text-muted-foreground">
                            No destinations yet. Events are stored, but not
                            delivered anywhere.
                        </p>
                    )}

                    <ul className="flex flex-col gap-3">
                        {destinations.map((destination) => (
                            <li
                                key={destination.id}
                                className="rounded-xl border p-4"
                            >
                                {editingId === destination.id ? (
                                    <DestinationForm
                                        key={destination.id}
                                        action={destinationPath(
                                            workspace.id,
                                            source.id,
                                            destination.id,
                                        )}
                                        method="put"
                                        initial={destination}
                                        submitLabel="Save destination"
                                        onDone={() => setEditingId(null)}
                                        onCancel={() => setEditingId(null)}
                                    />
                                ) : (
                                    <div className="flex flex-wrap items-start justify-between gap-3">
                                        <div className="min-w-0">
                                            <p className="font-medium">
                                                {destination.name}
                                            </p>
                                            <p className="font-mono text-xs break-all text-muted-foreground">
                                                {destination.target_url}
                                            </p>
                                            <p className="mt-1 text-xs text-muted-foreground">
                                                Up to {destination.max_retries}{' '}
                                                {destination.max_retries === 1
                                                    ? 'retry'
                                                    : 'retries'}
                                                {destination.rate_limit_per_minute
                                                    ? ` · ${destination.rate_limit_per_minute} requests/min`
                                                    : ''}
                                                {destination.header_names
                                                    .length > 0
                                                    ? ` · ${destination.header_names.length} custom ${destination.header_names.length === 1 ? 'header' : 'headers'}`
                                                    : ''}
                                            </p>
                                        </div>
                                        {can_manage && (
                                        <div className="flex gap-2">
                                            <ActionButton
                                                onClick={() => {
                                                    setAdding(false);
                                                    setEditingId(
                                                        destination.id,
                                                    );
                                                }}
                                            >
                                                Edit
                                            </ActionButton>
                                            <ActionButton
                                                onClick={() =>
                                                    removeDestination(
                                                        destination,
                                                    )
                                                }
                                            >
                                                Delete
                                            </ActionButton>
                                        </div>
                                        )}
                                    </div>
                                )}
                            </li>
                        ))}
                    </ul>
                </section>

                {can_manage && (
                <section className="flex flex-col gap-3 rounded-xl border border-red-300 p-4 dark:border-red-900">
                    <h2 className="text-base font-semibold">Delete source</h2>
                    <p className="text-sm text-muted-foreground">
                        This permanently deletes the source together with its{' '}
                        {source.events_count} stored{' '}
                        {source.events_count === 1 ? 'event' : 'events'},
                        destinations and delivery history. Senders using the
                        ingest URL will get a 404.
                    </p>
                    <div className="flex max-w-xl flex-wrap items-start gap-2">
                        <div className="flex min-w-0 flex-1 flex-col gap-1">
                            <input
                                aria-label="Type the source name to confirm"
                                className={inputClass}
                                value={confirm}
                                onChange={(e) => setConfirm(e.target.value)}
                                placeholder={`Type “${source.name}” to confirm`}
                            />
                            {errors.confirm && (
                                <p className="text-sm text-red-700 dark:text-red-400">
                                    {errors.confirm}
                                </p>
                            )}
                        </div>
                        <ActionButton
                            variant="danger"
                            disabled={confirm !== source.name}
                            onClick={() =>
                                router.delete(
                                    sourcePath(workspace.id, source.id),
                                    { data: { confirm } },
                                )
                            }
                        >
                            Delete source
                        </ActionButton>
                    </div>
                </section>
                )}
            </div>
        </>
    );
}

SourceShow.layout = {
    breadcrumbs: [
        {
            title: 'Sources',
            href: '/sources',
        },
    ],
};
