import { Head, Link, useForm } from '@inertiajs/react';
import {
    ActionButton,
    Field,
    inputClass,
    linkButtonClass,
} from '@/components/form-controls';
import { WorkspaceTabs } from '@/components/workspace-tabs';
import type { WorkspaceSummary } from '@/lib/events';
import { randomSecret, sourcesPath } from '@/lib/sources';

export default function SourceCreate({
    workspace,
}: {
    workspace: WorkspaceSummary;
}) {
    const form = useForm({
        name: '',
        signature_header: 'X-Hub-Signature-256',
        signing_secret: '',
        is_active: true,
    });

    return (
        <>
            <Head title="New source" />
            <div className="flex flex-1 flex-col gap-4 p-4">
                <WorkspaceTabs workspaceId={workspace.id} active="sources" />

                <div className="flex flex-col gap-1">
                    <Link
                        href={sourcesPath(workspace.id)}
                        className="w-fit text-sm text-muted-foreground hover:underline"
                    >
                        ← Back to sources
                    </Link>
                    <h1 className="text-xl font-semibold">New source</h1>
                </div>

                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.post(sourcesPath(workspace.id));
                    }}
                    className="flex max-w-xl flex-col gap-5"
                >
                    <Field
                        label="Name"
                        htmlFor="name"
                        error={form.errors.name}
                        hint="For example “Stripe production”."
                    >
                        <input
                            id="name"
                            className={inputClass}
                            value={form.data.name}
                            onChange={(e) =>
                                form.setData('name', e.target.value)
                            }
                            required
                            autoFocus
                        />
                    </Field>

                    <Field
                        label="Signing secret (optional)"
                        htmlFor="signing_secret"
                        error={form.errors.signing_secret}
                        hint="If the sender signs its requests (Stripe, GitHub, ...), paste the secret it gave you. For your own sender, click Generate and keep a copy: it cannot be shown again after saving."
                    >
                        <div className="flex gap-2">
                            <input
                                id="signing_secret"
                                autoComplete="off"
                                className={inputClass}
                                value={form.data.signing_secret}
                                onChange={(e) =>
                                    form.setData(
                                        'signing_secret',
                                        e.target.value,
                                    )
                                }
                            />
                            <ActionButton
                                onClick={() =>
                                    form.setData(
                                        'signing_secret',
                                        randomSecret(),
                                    )
                                }
                            >
                                Generate
                            </ActionButton>
                        </div>
                    </Field>

                    <Field
                        label="Signature header"
                        htmlFor="signature_header"
                        error={form.errors.signature_header}
                        hint="The request header that carries the HMAC-SHA256 signature. Only used when a secret is set."
                    >
                        <input
                            id="signature_header"
                            className={inputClass}
                            value={form.data.signature_header}
                            onChange={(e) =>
                                form.setData('signature_header', e.target.value)
                            }
                        />
                    </Field>

                    <label className="flex items-center gap-2 text-sm">
                        <input
                            type="checkbox"
                            className="size-4"
                            checked={form.data.is_active}
                            onChange={(e) =>
                                form.setData('is_active', e.target.checked)
                            }
                        />
                        Accept webhooks right away
                    </label>

                    <div className="flex gap-2">
                        <ActionButton
                            type="submit"
                            variant="primary"
                            disabled={form.processing}
                        >
                            Create source
                        </ActionButton>
                        <Link
                            href={sourcesPath(workspace.id)}
                            className={linkButtonClass()}
                        >
                            Cancel
                        </Link>
                    </div>
                </form>
            </div>
        </>
    );
}

SourceCreate.layout = {
    breadcrumbs: [
        {
            title: 'Sources',
            href: '/sources',
        },
    ],
};
