import { type Canvas, type CanvasService } from '@/types';

export interface ProjectEnvironment {
    id: string;
    project_id?: string;
    name: string;
    slug: string;
    is_production: boolean;
    forked_from_id?: string | null;
    services_count?: number;
    created_at?: string;
}

export interface ProjectSummary {
    id: string;
    name: string;
    description: string | null;
    icon: string | null;
    is_default: boolean;
    environments: ProjectEnvironment[];
    services_count: number;
    /** Services of the production environment (icons for the card preview). */
    services: { kind: 'site' | 'database'; name: string; icon: string }[];
    /** Health of the production environment ("4/4 services online"). */
    production: {
        name: string;
        slug: string;
        services: number;
        online: number;
        health: 'online' | 'partial' | 'pending' | 'failing' | 'empty';
    } | null;
    /** Starred by the signed-in user (pinned first). */
    favorite: boolean;
    last_activity_at: string;
    last_deployment: { id: string; site_id: string; status: string; finished_at: string | null; created_at: string } | null;
    status: 'active' | 'deploying' | 'failed' | 'inactive';
    created_at: string;
}

export interface ProjectDetail {
    id: string;
    name: string;
    description: string | null;
    icon: string | null;
    is_default: boolean;
    created_at: string;
    environments: ProjectEnvironment[];
}

export interface ProjectAbilities {
    view: boolean;
    manage: boolean;
    create_sites: boolean;
    create_databases: boolean;
}

export interface PanelRoute {
    kind: 'site' | 'database';
    id: string;
    tab: string | null;
    item: string | null;
}

export interface CanvasPageProps {
    project: { id: string; name: string; description: string | null; icon: string | null; is_default: boolean };
    environment: ProjectEnvironment;
    canvas: Canvas;
    panel: PanelRoute | null;
    can: ProjectAbilities;
}

export interface ActivityItem {
    id: string;
    type: 'deployment' | 'service';
    service_id: string;
    service_name: string;
    kind: 'site' | 'database';
    ref_id: string;
    status: string;
    title: string;
    detail: string | null;
    deployment_id: string | null;
    at: string;
}

export type { Canvas, CanvasService };

export { CREATE_SERVICE_EVENT } from '@/lib/registry';

export function canvasUrl(projectId: string, environmentSlug: string): string {
    return `/projects/${projectId}/${environmentSlug}`;
}
