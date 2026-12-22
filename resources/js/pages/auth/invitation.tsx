import { Head, Link, router } from '@inertiajs/react';
import { ActionButton, linkButtonClass } from '@/components/form-controls';
import { eventsPath } from '@/lib/events';
import { acceptInvitationPath, roleLabel } from '@/lib/workspaces';

type Props = {
    status: 'invalid' | 'valid' | 'member';
    workspace?: string;
    workspace_id?: number | null;
    role?: string;
    token?: string;
    authenticated?: boolean;
    can_register?: boolean;
};

export default function Invitation({
    status,
    workspace,
    workspace_id,
    role,
    token,
    authenticated,
    can_register,
}: Props) {
    return (
        <>
            <Head title="Invitation" />
            <div className="flex flex-col gap-5 text-center">
                {status === 'invalid' && (
                    <>
                        <h1 className="text-xl font-semibold">
                            This invitation is not valid
                        </h1>
                        <p className="text-sm text-muted-foreground">
                            The link may have expired, been revoked, or already
                            been used. Ask the person who invited you for a new
                            one.
                        </p>
                        <div className="flex justify-center">
                            <Link href="/" className={linkButtonClass()}>
                                Go to the home page
                            </Link>
                        </div>
                    </>
                )}

                {status === 'member' && workspace_id && (
                    <>
                        <h1 className="text-xl font-semibold">
                            You already belong to {workspace}
                        </h1>
                        <p className="text-sm text-muted-foreground">
                            This invitation is not needed for your account.
                        </p>
                        <div className="flex justify-center">
                            <Link
                                href={eventsPath(workspace_id)}
                                className={linkButtonClass('primary')}
                            >
                                Open {workspace}
                            </Link>
                        </div>
                    </>
                )}

                {status === 'valid' && (
                    <>
                        <h1 className="text-xl font-semibold">
                            Join {workspace}
                        </h1>
                        <p className="text-sm text-muted-foreground">
                            You have been invited to join this workspace as{' '}
                            {role === 'admin' ? 'an' : 'a'}{' '}
                            <strong>{roleLabel(role ?? 'member')}</strong>.
                        </p>

                        {authenticated && token ? (
                            <div className="flex justify-center">
                                <ActionButton
                                    variant="primary"
                                    onClick={() =>
                                        router.post(acceptInvitationPath(token))
                                    }
                                >
                                    Accept invitation
                                </ActionButton>
                            </div>
                        ) : (
                            <>
                                <p className="text-sm text-muted-foreground">
                                    Log in or create an account to continue.
                                    You will join automatically afterwards.
                                </p>
                                <div className="flex flex-wrap justify-center gap-2">
                                    <Link
                                        href="/login"
                                        className={linkButtonClass('primary')}
                                    >
                                        Log in
                                    </Link>
                                    {can_register && (
                                        <Link
                                            href="/register"
                                            className={linkButtonClass()}
                                        >
                                            Create account
                                        </Link>
                                    )}
                                </div>
                            </>
                        )}
                    </>
                )}
            </div>
        </>
    );
}
