export type Role = 'owner' | 'admin' | 'member';

export const roleLabel = (role: string): string =>
    role.charAt(0).toUpperCase() + role.slice(1);

export const newWorkspacePath = '/workspaces/create';

export const workspacePath = (workspaceId: number): string =>
    `/workspaces/${workspaceId}`;

export const settingsPath = (workspaceId: number): string =>
    `${workspacePath(workspaceId)}/settings`;

export const leavePath = (workspaceId: number): string =>
    `${workspacePath(workspaceId)}/leave`;

export const memberPath = (workspaceId: number, userId: number): string =>
    `${workspacePath(workspaceId)}/members/${userId}`;

export const invitationsPath = (workspaceId: number): string =>
    `${workspacePath(workspaceId)}/invitations`;

export const invitationPath = (
    workspaceId: number,
    invitationId: string,
): string => `${invitationsPath(workspaceId)}/${invitationId}`;

export const acceptInvitationPath = (token: string): string =>
    `/invitations/${token}/accept`;
