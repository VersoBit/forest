import { type ForestEnvironment, type ForestProject, type ForestShared } from '@/types';

/** URL helpers for the Projects routes (§3). Kept in one place so the Projects module can adjust them. */
export function projectUrl(project: Pick<ForestProject, 'id'>, environment?: Pick<ForestEnvironment, 'slug'> | null): string {
    return environment ? `/projects/${project.id}/${environment.slug}` : `/projects/${project.id}`;
}

export function defaultEnvironment(project: ForestProject): ForestEnvironment | null {
    return project.environments.find((env) => env.is_production) ?? project.environments[0] ?? null;
}

/** Handle of a service name as `${{ service.KEY }}` references use it (matches Projects' Service::handle). */
export function serviceHandle(name: string): string {
    return name
        .trim()
        .replace(/[_.]/g, '-')
        .toLowerCase()
        .replace(/[^a-z0-9-]+/g, '-')
        .replace(/-+/g, '-')
        .replace(/^-|-$/g, '');
}

export function currentProject(forest: ForestShared | null | undefined): { project: ForestProject | null; environment: ForestEnvironment | null } {
    if (!forest) return { project: null, environment: null };
    const project = forest.projects.find((item) => item.id === forest.current.project_id) ?? null;
    const environment =
        project?.environments.find((env) => env.id === forest.current.environment_id) ?? (project ? defaultEnvironment(project) : null);

    return { project, environment };
}
