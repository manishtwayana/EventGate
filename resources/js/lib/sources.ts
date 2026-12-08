export type SourceRow = {
    id: string;
    name: string;
    is_active: boolean;
    has_secret: boolean;
    ingest_url: string;
    destinations_count: number;
};

export type SourceDetail = {
    id: string;
    name: string;
    is_active: boolean;
    signature_header: string | null;
    has_secret: boolean;
    ingest_url: string;
    events_count: number;
};

export type DestinationRow = {
    id: string;
    name: string;
    target_url: string;
    rate_limit_per_minute: number | null;
    max_retries: number;
    /** Header values are write-only: only the names ever reach the browser. */
    header_names: string[];
};

export const sourcesPath = (workspaceId: number): string =>
    `/workspaces/${workspaceId}/sources`;

export const newSourcePath = (workspaceId: number): string =>
    `${sourcesPath(workspaceId)}/create`;

export const sourcePath = (workspaceId: number, sourceId: string): string =>
    `${sourcesPath(workspaceId)}/${sourceId}`;

export const destinationsPath = (
    workspaceId: number,
    sourceId: string,
): string => `${sourcePath(workspaceId, sourceId)}/destinations`;

export const destinationPath = (
    workspaceId: number,
    sourceId: string,
    destinationId: string,
): string => `${destinationsPath(workspaceId, sourceId)}/${destinationId}`;

/** 64 random hex characters, generated in the browser. */
export function randomSecret(): string {
    const bytes = new Uint8Array(32);
    crypto.getRandomValues(bytes);

    return Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join(
        '',
    );
}
