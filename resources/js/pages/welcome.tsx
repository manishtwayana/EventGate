import { Head, Link, usePage } from '@inertiajs/react';

const features = [
    {
        title: 'Verified ingestion',
        text: 'Every source gets an unguessable URL. Requests are checked against an HMAC-SHA256 signature, deduplicated by idempotency key and stored before the sender gets its 202.',
    },
    {
        title: 'Reliable delivery',
        text: 'Fan out to as many destinations as you like with exponential backoff, per-destination rate limits and a full record of every attempt.',
    },
    {
        title: 'Live inspector',
        text: 'Watch events arrive and change status in real time. Open any event to see headers, payload and its delivery timeline.',
    },
    {
        title: 'Payload search',
        text: 'Find events by field, nested path or JSON fragment, backed by a JSONB index that stays fast on large tables.',
    },
    {
        title: 'Replay failures',
        text: 'Fix the receiving server, then re-send failed events to the destinations that never got them, with one click.',
    },
    {
        title: 'Teams and roles',
        text: 'Separate workspaces for projects or environments, with owners, admins and members, and invitation links instead of open sign-ups.',
    },
];

export default function Welcome() {
    const { auth } = usePage().props as unknown as {
        auth?: { user?: unknown };
    };
    const signedIn = Boolean(auth?.user);

    return (
        <>
            <Head title="EventGate: webhook gateway" />
            <div className="min-h-screen bg-background text-foreground">
                <header className="mx-auto flex max-w-5xl items-center justify-between px-6 py-5">
                    <span className="text-lg font-semibold tracking-tight">
                        EventGate
                    </span>
                    <nav className="flex items-center gap-2 text-sm">
                        {signedIn ? (
                            <Link
                                href="/dashboard"
                                className="rounded-md bg-primary px-3 py-1.5 font-medium text-primary-foreground hover:bg-primary/90"
                            >
                                Open dashboard
                            </Link>
                        ) : (
                            <>
                                <Link
                                    href="/login"
                                    className="rounded-md px-3 py-1.5 font-medium hover:bg-muted"
                                >
                                    Log in
                                </Link>
                                <Link
                                    href="/register"
                                    className="rounded-md bg-primary px-3 py-1.5 font-medium text-primary-foreground hover:bg-primary/90"
                                >
                                    Create account
                                </Link>
                            </>
                        )}
                    </nav>
                </header>

                <main className="mx-auto max-w-5xl px-6 pb-16">
                    <section className="py-14 text-center sm:py-20">
                        <h1 className="mx-auto max-w-3xl text-4xl font-semibold tracking-tight sm:text-5xl">
                            Receive, verify and reliably deliver webhooks
                        </h1>
                        <p className="mx-auto mt-5 max-w-2xl text-lg text-muted-foreground">
                            A gateway between the services that send you events
                            and the servers that need them: signed requests in,
                            retried and audited deliveries out, and a live view
                            of everything in between.
                        </p>
                        <div className="mt-8 flex flex-wrap justify-center gap-3">
                            <Link
                                href={signedIn ? '/dashboard' : '/register'}
                                className="rounded-md bg-primary px-5 py-2.5 text-sm font-medium text-primary-foreground hover:bg-primary/90"
                            >
                                {signedIn ? 'Open dashboard' : 'Get started'}
                            </Link>
                            <a
                                href="https://github.com/manishmonster/EventGate"
                                className="rounded-md border px-5 py-2.5 text-sm font-medium hover:bg-muted"
                            >
                                View on GitHub
                            </a>
                        </div>
                    </section>

                    <section className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                        {features.map((feature) => (
                            <div
                                key={feature.title}
                                className="rounded-xl border p-5"
                            >
                                <h2 className="font-semibold">
                                    {feature.title}
                                </h2>
                                <p className="mt-2 text-sm text-muted-foreground">
                                    {feature.text}
                                </p>
                            </div>
                        ))}
                    </section>

                    <section className="mt-12 rounded-xl border bg-muted/40 p-6">
                        <h2 className="font-semibold">How it looks to a sender</h2>
                        <pre className="mt-3 overflow-auto font-mono text-xs leading-relaxed whitespace-pre-wrap">
                            {`POST /api/v1/ingest/{source-id}
X-Hub-Signature-256: sha256=...
Idempotency-Key: evt_123

{"type":"invoice.paid","id":"evt_123"}

HTTP/1.1 202 Accepted`}
                        </pre>
                    </section>
                </main>

                <footer className="border-t py-6 text-center text-sm text-muted-foreground">
                    Built with Laravel, PostgreSQL, Redis, Horizon, Reverb and
                    React.
                </footer>
            </div>
        </>
    );
}
