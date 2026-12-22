<?php

namespace Forest\Projects\Http\Controllers;

use Forest\Identity\Contracts\CurrentOrganization;
use Forest\Identity\Contracts\OrganizationAccess;
use Forest\Kernel\Http\Controller;
use Forest\Projects\Application\Actions\CreateProject;
use Forest\Projects\Application\Actions\DeleteProject;
use Forest\Projects\Application\Actions\EnsureDefaultProject;
use Forest\Projects\Application\Actions\ToggleFavorite;
use Forest\Projects\Application\Actions\UpdateProject;
use Forest\Projects\Application\Canvas\ProjectSummaries;
use Forest\Projects\Domain\Models\Project;
use Forest\Projects\Domain\Policies\ProjectPolicy;
use Forest\Projects\Http\Requests\ProjectRules;
use Forest\Servers\Contracts\ServerDirectory;
use Forest\SourceControl\Contracts\SourceControlGateway;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Projects grid, settings page and project CRUD (JSON for fetch clients, redirects for Inertia visits).
 */
final class ProjectController extends Controller
{
    use PresentsProjects;

    public function __construct(
        private readonly CurrentOrganization $organization,
        private readonly OrganizationAccess $access,
    ) {}

    public function index(Request $request, ProjectSummaries $summaries, ServerDirectory $servers, SourceControlGateway $sourceControl): Response|JsonResponse
    {
        $organizationId = $this->organization->requireId();
        $this->access->authorize($request->user(), $organizationId, ProjectPolicy::VIEW);

        $projects = $summaries->forOrganization($organizationId, $request->user()?->getAuthIdentifier());

        if ($request->wantsJson() && ! $this->isInertia($request)) {
            return response()->json(['data' => $projects]);
        }

        return Inertia::render('Projects/Index', [
            'projects' => $projects,
            // First-run checklist (SetupChecklist on the grid).
            'setup' => fn () => [
                'gitConnected' => $sourceControl->connections($organizationId) !== [],
                'hasServer' => $servers->forOrganization($organizationId) !== [],
                'hasProject' => collect($projects)->contains(fn (array $project) => ! $project['is_default'] || $project['name'] !== EnsureDefaultProject::NAME || $project['services_count'] > 0),
                'hasDeployment' => collect($projects)->contains(fn (array $project) => $project['last_deployment'] !== null),
            ],
            'can' => ['create' => $this->access->can($request->user(), $organizationId, ProjectPolicy::MANAGE)],
        ]);
    }

    /**
     * PUT|DELETE /projects/{project}/favorite — star / unstar the project for the signed-in user.
     */
    public function favorite(Request $request, Project $project, ToggleFavorite $toggle): JsonResponse
    {
        $this->authorize('view', $project);
        $toggle($project, (string) $request->user()?->getAuthIdentifier(), $request->isMethod('PUT'));

        return response()->json(['data' => ['id' => $project->id, 'favorite' => $request->isMethod('PUT')]]);
    }

    public function store(Request $request, CreateProject $create): JsonResponse|RedirectResponse
    {
        $organizationId = $this->organization->requireId();
        $this->access->authorize($request->user(), $organizationId, ProjectPolicy::MANAGE);

        $data = $request->validate(ProjectRules::project(true), ProjectRules::messages());
        $project = $create($organizationId, $request->user()?->getAuthIdentifier(), $data);

        if ($this->isInertia($request)) {
            return redirect("/projects/{$project->id}/{$project->production()?->slug}")->with('success', "Project {$project->name} created.");
        }

        return response()->json(['data' => $this->project($project)], 201);
    }

    /**
     * JSON project; a browser visit opens the production canvas.
     */
    public function show(Request $request, Project $project): JsonResponse|RedirectResponse
    {
        $this->authorize('view', $project);

        if ($request->wantsJson() && ! $this->isInertia($request)) {
            return response()->json(['data' => $this->project($project)]);
        }

        $project->loadMissing('environments');

        return redirect("/projects/{$project->id}/{$project->production()?->slug}");
    }

    public function settings(Request $request, Project $project): Response
    {
        $this->authorize('view', $project);

        return Inertia::render('Projects/Settings', [
            'project' => $this->project($project),
            'isOnlyProject' => Project::query()->where('organization_id', $project->organization_id)->count() <= 1,
            'can' => $this->abilities($this->access, $request->user(), $project->organization_id),
        ]);
    }

    public function update(Request $request, Project $project, UpdateProject $update): JsonResponse|RedirectResponse
    {
        $this->authorize('manage', $project);

        $update($project, $request->validate(ProjectRules::project(false), ProjectRules::messages()));

        return $this->isInertia($request)
            ? back()->with('success', 'Project updated.')
            : response()->json(['data' => $this->project($project->refresh())]);
    }

    public function destroy(Request $request, Project $project, DeleteProject $delete): JsonResponse|RedirectResponse
    {
        $this->authorize('manage', $project);

        $request->validate(['confirm' => ['required', 'string', 'in:'.$project->name]], ['confirm.in' => 'Type the project name to confirm.']);

        $delete($project);

        return $this->isInertia($request)
            ? redirect('/projects')->with('success', "Project {$project->name} deleted.")
            : response()->json(null, 204);
    }
}
