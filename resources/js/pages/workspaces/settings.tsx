import { Head, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { CopyButton } from '@/components/copy-button';
import { ActionButton, Field, inputClass } from '@/components/form-controls';
import { NativeSelect } from '@/components/native-select';
import { WorkspaceTabs } from '@/components/workspace-tabs';
import { formatDateTime } from '@/lib/events';
import {
    invitationPath,
    invitationsPath,
    leavePath,
    memberPath,
    roleLabel,
    workspacePath,
} from '@/lib/workspaces';
import type { Role } from '@/lib/workspaces';

type Member = {
    id: number;
    name: string;
    email: string;
    role: Role;
    is_you: boolean;
    can_change_role: boolean;
    can_remove: boolean;
};

type PendingInvitation = {
    id: string;
    email: string;
    role: Role;
    expires_at: string;
    invited_by: string | null;
};

type Props = {
    workspace: { id: number; name: string; role: Role };
    members: Member[];
    invitations: PendingInvitation[];
    permissions: {
        manage_members: boolean;
        owner: boolean;
        leave: boolean;
        invitable_roles: Role[];
    };
    new_invitation_url: string | null;
};

export default function WorkspaceSettings({
    workspace,
    members,
    invitations,
    permissions,
    new_invitation_url,
}: Props) {
    const { errors } = usePage().props as unknown as {
        errors: Record<string, string>;
    };
    const [confirm, setConfirm] = useState('');

    const rename = useForm({ name: workspace.name });
    const invite = useForm({
        email: '',
        role: permissions.invitable_roles[0] ?? 'member',
    });

    const removeMember = (member: Member) => {
        if (
            !window.confirm(
                `Remove ${member.name} from ${workspace.name}? They lose access to its sources and events.`,
            )
        ) {
            return;
        }

        router.delete(memberPath(workspace.id, member.id), {
            preserveScroll: true,
        });
    };

    const leave = () => {
        if (
            !window.confirm(
                `Leave ${workspace.name}? You will lose access to its sources and events.`,
            )
        ) {
            return;
        }

        router.post(leavePath(workspace.id));
    };

    return (
        <>
            <Head title="Members" />
            <div className="flex flex-1 flex-col gap-6 p-4">
                <WorkspaceTabs workspaceId={workspace.id} active="members" />

                <div>
                    <h1 className="text-xl font-semibold">{workspace.name}</h1>
                    <p className="text-sm text-muted-foreground">
                        You are {workspace.role === 'admin' ? 'an' : 'a'}{' '}
                        {roleLabel(workspace.role).toLowerCase()} of this
                        workspace.
                    </p>
                </div>

                {permissions.owner && (
                    <section className="flex flex-col gap-3 rounded-xl border p-4">
                        <h2 className="text-base font-semibold">Name</h2>
                        <form
                            onSubmit={(e) => {
                                e.preventDefault();
                                rename.put(workspacePath(workspace.id), {
                                    preserveScroll: true,
                                });
                            }}
                            className="flex max-w-xl flex-col gap-3"
                        >
                            <Field
                                label="Workspace name"
                                htmlFor="rename"
                                error={rename.errors.name}
                            >
                                <input
                                    id="rename"
                                    className={inputClass}
                                    value={rename.data.name}
                                    onChange={(e) =>
                                        rename.setData('name', e.target.value)
                                    }
                                    required
                                />
                            </Field>
                            <div>
                                <ActionButton
                                    type="submit"
                                    variant="primary"
                                    disabled={
                                        rename.processing ||
                                        rename.data.name === workspace.name
                                    }
                                >
                                    Save name
                                </ActionButton>
                            </div>
                        </form>
                    </section>
                )}

                <section className="flex flex-col gap-3">
                    <h2 className="text-base font-semibold">
                        Members ({members.length})
                    </h2>
                    <div className="overflow-x-auto rounded-xl border">
                        <table className="w-full text-left text-sm">
                            <thead className="border-b bg-muted/40 text-xs text-muted-foreground uppercase">
                                <tr>
                                    <th className="px-4 py-2 font-medium">
                                        Person
                                    </th>
                                    <th className="px-4 py-2 font-medium">
                                        Role
                                    </th>
                                    <th className="px-4 py-2" />
                                </tr>
                            </thead>
                            <tbody>
                                {members.map((member) => (
                                    <tr
                                        key={member.id}
                                        className="border-b last:border-0"
                                    >
                                        <td className="px-4 py-3">
                                            <div className="font-medium">
                                                {member.name}
                                                {member.is_you && (
                                                    <span className="ml-2 text-xs font-normal text-muted-foreground">
                                                        (you)
                                                    </span>
                                                )}
                                            </div>
                                            <div className="text-xs text-muted-foreground">
                                                {member.email}
                                            </div>
                                        </td>
                                        <td className="px-4 py-3">
                                            {member.can_change_role ? (
                                                <NativeSelect
                                                    aria-label={`Role of ${member.name}`}
                                                    value={member.role}
                                                    onChange={(e) =>
                                                        router.put(
                                                            memberPath(
                                                                workspace.id,
                                                                member.id,
                                                            ),
                                                            {
                                                                role: e.target
                                                                    .value,
                                                            },
                                                            {
                                                                preserveScroll: true,
                                                            },
                                                        )
                                                    }
                                                >
                                                    <option value="admin">
                                                        Admin
                                                    </option>
                                                    <option value="member">
                                                        Member
                                                    </option>
                                                </NativeSelect>
                                            ) : (
                                                <span className="rounded-md bg-neutral-100 px-2 py-0.5 text-xs font-medium dark:bg-neutral-800">
                                                    {roleLabel(member.role)}
                                                </span>
                                            )}
                                        </td>
                                        <td className="px-4 py-3 text-right">
                                            {member.can_remove && (
                                                <ActionButton
                                                    onClick={() =>
                                                        removeMember(member)
                                                    }
                                                >
                                                    Remove
                                                </ActionButton>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                    <p className="text-xs text-muted-foreground">
                        Owners and admins manage sources, destinations and
                        people. Members can view events, search and replay
                        failed deliveries.
                    </p>
                </section>

                {permissions.manage_members && (
                    <section className="flex flex-col gap-3">
                        <h2 className="text-base font-semibold">Invitations</h2>

                        {new_invitation_url && (
                            <div className="flex flex-col gap-2 rounded-xl border border-emerald-300 bg-emerald-50 p-4 dark:border-emerald-800 dark:bg-emerald-950/40">
                                <p className="text-sm font-medium text-emerald-900 dark:text-emerald-200">
                                    Invitation link created. Copy it now: it is
                                    shown only once.
                                </p>
                                <div className="flex flex-wrap items-center gap-2">
                                    <code className="min-w-0 flex-1 rounded-md bg-background px-3 py-2 font-mono text-xs break-all">
                                        {new_invitation_url}
                                    </code>
                                    <CopyButton value={new_invitation_url} />
                                </div>
                                <p className="text-xs text-emerald-900/80 dark:text-emerald-200/80">
                                    Share it privately. It works once and
                                    expires in 7 days.
                                </p>
                            </div>
                        )}

                        <form
                            onSubmit={(e) => {
                                e.preventDefault();
                                invite.post(invitationsPath(workspace.id), {
                                    preserveScroll: true,
                                    onSuccess: () => invite.reset('email'),
                                });
                            }}
                            className="flex max-w-2xl flex-col gap-2"
                        >
                            <div className="flex flex-wrap items-start gap-2">
                                <div className="flex min-w-56 flex-1 flex-col gap-1">
                                    <input
                                        type="email"
                                        aria-label="Email address to invite"
                                        placeholder="colleague@example.com"
                                        className={inputClass}
                                        value={invite.data.email}
                                        onChange={(e) =>
                                            invite.setData(
                                                'email',
                                                e.target.value,
                                            )
                                        }
                                        required
                                    />
                                    {invite.errors.email && (
                                        <p className="text-sm text-red-700 dark:text-red-400">
                                            {invite.errors.email}
                                        </p>
                                    )}
                                </div>
                                {permissions.invitable_roles.length > 1 ? (
                                    <NativeSelect
                                        aria-label="Role"
                                        value={invite.data.role}
                                        onChange={(e) =>
                                            invite.setData(
                                                'role',
                                                e.target.value as Role,
                                            )
                                        }
                                    >
                                        {permissions.invitable_roles.map(
                                            (role) => (
                                                <option key={role} value={role}>
                                                    {roleLabel(role)}
                                                </option>
                                            ),
                                        )}
                                    </NativeSelect>
                                ) : (
                                    <span className="inline-flex h-9 items-center text-sm text-muted-foreground">
                                        as member
                                    </span>
                                )}
                                <ActionButton
                                    type="submit"
                                    variant="primary"
                                    disabled={invite.processing}
                                >
                                    Create invitation link
                                </ActionButton>
                            </div>
                            {invite.errors.role && (
                                <p className="text-sm text-red-700 dark:text-red-400">
                                    {invite.errors.role}
                                </p>
                            )}
                        </form>

                        {invitations.length > 0 && (
                            <ul className="flex flex-col divide-y rounded-xl border">
                                {invitations.map((invitation) => (
                                    <li
                                        key={invitation.id}
                                        className="flex flex-wrap items-center justify-between gap-2 px-4 py-3 text-sm"
                                    >
                                        <div>
                                            <span className="font-medium">
                                                {invitation.email}
                                            </span>{' '}
                                            <span className="text-muted-foreground">
                                                as{' '}
                                                {roleLabel(
                                                    invitation.role,
                                                ).toLowerCase()}{' '}
                                                · expires{' '}
                                                {formatDateTime(
                                                    invitation.expires_at,
                                                )}
                                                {invitation.invited_by
                                                    ? ` · invited by ${invitation.invited_by}`
                                                    : ''}
                                            </span>
                                        </div>
                                        <ActionButton
                                            onClick={() =>
                                                router.delete(
                                                    invitationPath(
                                                        workspace.id,
                                                        invitation.id,
                                                    ),
                                                    { preserveScroll: true },
                                                )
                                            }
                                        >
                                            Revoke
                                        </ActionButton>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </section>
                )}

                {permissions.leave && (
                    <section className="flex flex-col gap-3 rounded-xl border p-4">
                        <h2 className="text-base font-semibold">
                            Leave workspace
                        </h2>
                        <p className="text-sm text-muted-foreground">
                            You will lose access to this workspace’s sources and
                            events. An owner or admin can invite you again.
                        </p>
                        <div>
                            <ActionButton onClick={leave}>
                                Leave workspace
                            </ActionButton>
                        </div>
                    </section>
                )}

                {permissions.owner && (
                    <section className="flex flex-col gap-3 rounded-xl border border-red-300 p-4 dark:border-red-900">
                        <h2 className="text-base font-semibold">
                            Delete workspace
                        </h2>
                        <p className="text-sm text-muted-foreground">
                            This permanently deletes the workspace with all its
                            sources, events, destinations, delivery history and
                            pending invitations.
                        </p>
                        <div className="flex max-w-xl flex-wrap items-start gap-2">
                            <div className="flex min-w-0 flex-1 flex-col gap-1">
                                <input
                                    aria-label="Type the workspace name to confirm"
                                    className={inputClass}
                                    value={confirm}
                                    onChange={(e) => setConfirm(e.target.value)}
                                    placeholder={`Type “${workspace.name}” to confirm`}
                                />
                                {errors.confirm && (
                                    <p className="text-sm text-red-700 dark:text-red-400">
                                        {errors.confirm}
                                    </p>
                                )}
                            </div>
                            <ActionButton
                                variant="danger"
                                disabled={confirm !== workspace.name}
                                onClick={() =>
                                    router.delete(workspacePath(workspace.id), {
                                        data: { confirm },
                                    })
                                }
                            >
                                Delete workspace
                            </ActionButton>
                        </div>
                    </section>
                )}
            </div>
        </>
    );
}

WorkspaceSettings.layout = {
    breadcrumbs: [
        {
            title: 'Members',
            href: '/dashboard',
        },
    ],
};
