import { router } from '@inertiajs/react';
import { NativeSelect } from '@/components/native-select';
import { eventsPath } from '@/lib/events';
import type { WorkspaceSummary } from '@/lib/events';

export function WorkspaceSwitcher({
    workspaces,
    currentId,
}: {
    workspaces: WorkspaceSummary[];
    currentId: number;
}) {
    if (workspaces.length < 2) {
        return (
            <span className="text-sm text-muted-foreground">
                {workspaces.find((workspace) => workspace.id === currentId)
                    ?.name ?? ''}
            </span>
        );
    }

    return (
        <NativeSelect
            aria-label="Workspace"
            value={currentId}
            onChange={(event) =>
                router.visit(eventsPath(Number(event.target.value)))
            }
        >
            {workspaces.map((workspace) => (
                <option key={workspace.id} value={workspace.id}>
                    {workspace.name}
                </option>
            ))}
        </NativeSelect>
    );
}
