export type EventStatus = 'pending' | 'delivered' | 'retrying' | 'failed';

export const EVENT_STATUSES: EventStatus[] = [
    'pending',
    'delivered',
    'retrying',
    'failed',
];

export type WorkspaceSummary = { id: number; name: string };
export type SourceSummary = { id: string; name: string };

/** One row of the event list (no payload, headers or raw body). */
export type EventRow = {
    id: string;
    status: EventStatus;
    type: string | null;
    source_id: string;
    source_name: string;
    idempotency_key: string | null;
    received_at: string;
    attempts: number;
};

export type AttemptRow = {
    id: string;
    attempt_number: number;
    destination_name: string | null;
    destination_url: string | null;
    status_code: number | null;
    latency_ms: number;
    error: string | null;
    response_body: string | null;
    attempted_at: string;
};

export type EventDetail = {
    id: string;
    status: EventStatus;
    type: string | null;
    source: SourceSummary;
    idempotency_key: string | null;
    received_at: string;
    headers: Record<string, string[] | string>;
    payload: unknown;
    raw_body: string;
    attempts: AttemptRow[];
};

/** Broadcast when a webhook arrives (metadata only, never the payload). */
export type ReceivedPayload = {
    id: string;
    source_id: string;
    source_name: string;
    type: string | null;
    idempotency_key: string | null;
    status: EventStatus;
    received_at: string;
};

/** Broadcast after each delivery attempt changes an event. */
export type StatusPayload = {
    id: string;
    status: EventStatus;
    attempts: number;
};

export function rowFromReceived(payload: ReceivedPayload): EventRow {
    return {
        id: payload.id,
        status: payload.status,
        type: payload.type,
        source_id: payload.source_id,
        source_name: payload.source_name,
        idempotency_key: payload.idempotency_key,
        received_at: payload.received_at,
        attempts: 0,
    };
}

type Query = Record<string, string | undefined>;

export function eventsPath(workspaceId: number, query: Query = {}): string {
    const params = new URLSearchParams();

    Object.entries(query).forEach(([key, value]) => {
        if (value) {
            params.set(key, value);
        }
    });

    const queryString = params.toString();

    return `/workspaces/${workspaceId}/events${queryString ? `?${queryString}` : ''}`;
}

export function eventPath(workspaceId: number, eventId: string): string {
    return `/workspaces/${workspaceId}/events/${eventId}`;
}

export function replayPath(workspaceId: number, eventId: string): string {
    return `/workspaces/${workspaceId}/events/${eventId}/replay`;
}

export function formatDateTime(iso: string): string {
    return new Date(iso).toLocaleString();
}

export function timeAgo(iso: string): string {
    const seconds = Math.max(
        0,
        Math.round((Date.now() - new Date(iso).getTime()) / 1000),
    );

    if (seconds < 60) {
        return 'just now';
    }

    const minutes = Math.floor(seconds / 60);

    if (minutes < 60) {
        return `${minutes}m ago`;
    }

    const hours = Math.floor(minutes / 60);

    if (hours < 24) {
        return `${hours}h ago`;
    }

    return `${Math.floor(hours / 24)}d ago`;
}
