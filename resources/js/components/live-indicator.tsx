import { useRealtimeStatus } from '@/hooks/use-realtime';
import { cn } from '@/lib/utils';

export function LiveIndicator() {
    const state = useRealtimeStatus();
    const connected = state === 'connected';
    const offline = ['unavailable', 'failed', 'disconnected'].includes(state);

    return (
        <span
            className="inline-flex items-center gap-1.5 text-xs text-muted-foreground"
            title={`Realtime connection: ${state}`}
        >
            <span
                className={cn(
                    'size-2 rounded-full',
                    connected
                        ? 'bg-emerald-500'
                        : offline
                          ? 'bg-red-500'
                          : 'bg-amber-500',
                )}
            />
            {connected ? 'Live' : offline ? 'Offline' : 'Connecting…'}
        </span>
    );
}
