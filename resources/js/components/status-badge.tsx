import { Badge } from '@/components/ui/badge';
import type { EventStatus } from '@/lib/events';
import { cn } from '@/lib/utils';

const styles: Record<EventStatus, string> = {
    pending:
        'border-transparent bg-neutral-100 text-neutral-700 dark:bg-neutral-800 dark:text-neutral-300',
    delivered:
        'border-transparent bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300',
    retrying:
        'border-transparent bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300',
    failed: 'border-transparent bg-red-100 text-red-800 dark:bg-red-900/40 dark:text-red-300',
};

export function StatusBadge({ status }: { status: EventStatus }) {
    return (
        <Badge variant="outline" className={cn('capitalize', styles[status])}>
            {status}
        </Badge>
    );
}
