import { useEffect, useRef, useState } from 'react';
import type { ReceivedPayload, StatusPayload } from '@/lib/events';

type Handlers = {
    onReceived?: (payload: ReceivedPayload) => void;
    onStatusChanged?: (payload: StatusPayload) => void;
};

/**
 * Subscribe to a workspace's private channel for as long as the component is mounted.
 * Handlers may change on every render without resubscribing.
 */
export function useWorkspaceChannel(
    workspaceId: number,
    handlers: Handlers,
): void {
    const latest = useRef(handlers);

    useEffect(() => {
        latest.current = handlers;
    });

    useEffect(() => {
        const name = `workspace.${workspaceId}`;
        const channel = window.Echo.private(name);

        // A leading dot means "use this exact event name" (it comes from broadcastAs()).
        channel.listen('.event.received', (payload: ReceivedPayload) =>
            latest.current.onReceived?.(payload),
        );
        channel.listen('.event.status-changed', (payload: StatusPayload) =>
            latest.current.onStatusChanged?.(payload),
        );

        return () => {
            window.Echo.leave(name);
        };
    }, [workspaceId]);
}

/** The WebSocket connection state: connecting, connected, unavailable, ... */
export function useRealtimeStatus(): string {
    const connection = window.Echo.connector.pusher.connection;
    const [state, setState] = useState<string>(connection.state);

    useEffect(() => {
        const onChange = (states: { current: string }) =>
            setState(states.current);

        connection.bind('state_change', onChange);

        return () => {
            connection.unbind('state_change', onChange);
        };
    }, [connection]);

    return state;
}
