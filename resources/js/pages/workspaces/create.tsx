import { Head, Link, useForm } from '@inertiajs/react';
import {
    ActionButton,
    Field,
    inputClass,
    linkButtonClass,
} from '@/components/form-controls';

export default function WorkspaceCreate() {
    const form = useForm({ name: '' });

    return (
        <>
            <Head title="New workspace" />
            <div className="flex flex-1 flex-col gap-4 p-4">
                <div className="flex flex-col gap-1">
                    <Link
                        href="/dashboard"
                        className="w-fit text-sm text-muted-foreground hover:underline"
                    >
                        ← Back
                    </Link>
                    <h1 className="text-xl font-semibold">New workspace</h1>
                    <p className="max-w-xl text-sm text-muted-foreground">
                        Workspaces keep sources, events and people apart, for
                        example one per project or environment. You will be its
                        owner.
                    </p>
                </div>

                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.post('/workspaces');
                    }}
                    className="flex max-w-xl flex-col gap-5"
                >
                    <Field
                        label="Name"
                        htmlFor="workspace-name"
                        error={form.errors.name}
                        hint="For example “Production” or “Acme staging”."
                    >
                        <input
                            id="workspace-name"
                            className={inputClass}
                            value={form.data.name}
                            onChange={(e) =>
                                form.setData('name', e.target.value)
                            }
                            required
                            autoFocus
                        />
                    </Field>

                    <div className="flex gap-2">
                        <ActionButton
                            type="submit"
                            variant="primary"
                            disabled={form.processing}
                        >
                            Create workspace
                        </ActionButton>
                        <Link href="/dashboard" className={linkButtonClass()}>
                            Cancel
                        </Link>
                    </div>
                </form>
            </div>
        </>
    );
}

WorkspaceCreate.layout = {
    breadcrumbs: [
        {
            title: 'New workspace',
            href: '/workspaces/create',
        },
    ],
};
