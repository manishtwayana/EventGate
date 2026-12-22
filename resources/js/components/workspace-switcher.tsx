import { router } from '@inertiajs/react';
import { NativeSelect } from '@/components/native-select';
import { eventsPath } from '@/lib/events';
import type { WorkspaceSummary } from '@/lib/events';
import { newWorkspacePath } from '@/lib/workspaces';

const NEW_WORKSPACE = 'new';

export function WorkspaceSwitcher({
    workspaces,
    currentId,
}: {
    workspaces: WorkspaceSummary[];
    currentId: number;
}) {
    return (
        <NativeSelect
            aria-label="Workspace"
            value={currentId}
            onChange={(event) => {
                const value = event.target.value;

                router.visit(
                    value === NEW_WORKSPACE
                        ? newWorkspacePath
                        : eventsPath(Number(value)),
                );
            }}
        >
            {workspaces.map((workspace) => (
                <option key={workspace.id} value={workspace.id}>
                    {workspace.name}
                </option>
            ))}
            <option value={NEW_WORKSPACE}>+ New workspace…</option>
        </NativeSelect>
    );
}
