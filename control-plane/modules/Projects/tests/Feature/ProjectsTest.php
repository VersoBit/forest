<?php

use Forest\Identity\Contracts\Role;
use Forest\Identity\Domain\Models\AuditEntry;
use Forest\Projects\Application\Actions\BackfillProjects;
use Forest\Projects\Application\Actions\PlaceService;
use Forest\Projects\Contracts\ProjectDirectory;
use Forest\Projects\Contracts\ServiceKind;
use Forest\Projects\Domain\Models\Project;
use Forest\Projects\Events\ProjectCreated;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

require_once __DIR__.'/../Support/helpers.php';

beforeEach(function () {
    [$this->user, $this->organization] = actingAsMember(Role::Developer);
    $this->default = projects_default_env($this->organization)->project;
});

it('creates projects with a production environment', function () {
    Event::fake([ProjectCreated::class]);

    $response = $this->postJson('/projects', ['name' => 'Shop', 'description' => 'Storefront', 'icon' => 'cart'])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Shop')
        ->assertJsonPath('data.description', 'Storefront')
        ->assertJsonPath('data.icon', 'cart')
        ->assertJsonPath('data.is_default', false)
        ->assertJsonPath('data.environments.0.slug', 'production')
        ->assertJsonPath('data.environments.0.is_production', true);

    $this->postJson('/projects', ['name' => 'Shop'])->assertUnprocessable()->assertJsonValidationErrors(['name' => 'A project named "Shop" already exists.']);
    $this->postJson('/projects', ['name' => 'X', 'icon' => 'Not An Icon'])->assertUnprocessable()->assertJsonValidationErrors('icon');

    Event::assertDispatched(ProjectCreated::class, fn ($e) => $e->projectId === $response->json('data.id') && ! $e->isDefault);
    expect(AuditEntry::query()->where('action', 'project.created')->where('subject_id', $response->json('data.id'))->exists())->toBeTrue();
});

it('redirects Inertia project creation to the new canvas', function () {
    $response = $this->post('/projects', ['name' => 'Shop'], ['X-Inertia' => 'true']);
    $project = Project::query()->where('name', 'Shop')->sole();

    $response->assertRedirect("/projects/{$project->id}/production");
});

it('updates and deletes projects', function () {
    $project = Project::query()->findOrFail($this->postJson('/projects', ['name' => 'Shop'])->json('data.id'));

    $this->patchJson("/projects/{$project->id}", ['name' => 'Store', 'description' => null])
        ->assertOk()->assertJsonPath('data.name', 'Store');
    $this->patchJson("/projects/{$project->id}", ['name' => 'Default'])->assertUnprocessable()->assertJsonValidationErrors('name');

    $this->deleteJson("/projects/{$project->id}", ['confirm' => 'wrong'])->assertUnprocessable()->assertJsonValidationErrors('confirm');

    projects_site($this->organization, 'Shop', [], $project->production());
    $this->deleteJson("/projects/{$project->id}", ['confirm' => 'Store'])->assertUnprocessable()->assertJsonValidationErrors(['project' => 'Delete the services of this project first.']);

    $project->services()->delete();
    $this->deleteJson("/projects/{$project->id}", ['confirm' => 'Store'])->assertNoContent();

    expect(Project::query()->whereKey($project->id)->exists())->toBeFalse();
});

it('cannot delete the last remaining project', function () {
    $this->get("/projects/{$this->default->id}/settings")->assertOk()->assertInertia(fn ($page) => $page
        ->component('Projects/Settings', false)
        ->where('isOnlyProject', true));

    $this->deleteJson("/projects/{$this->default->id}", ['confirm' => 'Default'])
        ->assertUnprocessable()->assertJsonValidationErrors(['project' => 'The last remaining project cannot be deleted.']);
});

it('deletes the default project once another exists and promotes the oldest remaining project', function () {
    $shop = Project::query()->findOrFail($this->postJson('/projects', ['name' => 'Shop'])->assertCreated()->json('data.id'));

    $this->get("/projects/{$this->default->id}/settings")->assertOk()->assertInertia(fn ($page) => $page->where('isOnlyProject', false));
    $this->get("/projects/{$shop->id}/settings")->assertOk()->assertInertia(fn ($page) => $page->where('isOnlyProject', false));

    // Still refuses deleting Default while it has services.
    projects_site($this->organization, 'Legacy', [], $this->default->production());
    $this->deleteJson("/projects/{$this->default->id}", ['confirm' => 'Default'])
        ->assertUnprocessable()->assertJsonValidationErrors(['project' => 'Delete the services of this project first.']);
    expect(Project::query()->whereKey($this->default->id)->exists())->toBeTrue();

    // Once empty, deleting Default promotes Shop.
    $this->default->services()->delete();
    $this->deleteJson("/projects/{$this->default->id}", ['confirm' => 'Default'])->assertNoContent();

    expect(Project::query()->whereKey($this->default->id)->exists())->toBeFalse()
        ->and($shop->refresh()->is_default)->toBeTrue()
        ->and(app(ProjectDirectory::class)->defaultEnvironment($this->organization->id)?->id)->toBe($shop->production()->id);

    $audit = AuditEntry::query()->where('action', 'project.deleted')->where('subject_id', $this->default->id)->sole();
    expect($audit->context)->toMatchArray(['name' => 'Default', 'promoted_default_id' => $shop->id]);

    // Setup checklist keeps hasProject true even though Shop is now default.
    $this->get('/projects')->assertOk()->assertInertia(fn ($page) => $page
        ->where('setup.hasProject', true));

    // Backfill and unplaced services reuse the promoted default instead of recreating "Default".
    expect(app(BackfillProjects::class)($this->organization->id)['projects'])->toBe(0);
    $placed = app(PlaceService::class)($this->organization->id, ServiceKind::Site, strtolower((string) Str::ulid()), 'Unplaced');
    expect($placed->project_id)->toBe($shop->id)
        ->and($placed->environment_id)->toBe($shop->production()->id)
        ->and(Project::query()->where('organization_id', $this->organization->id)->count())->toBe(1);

    // Shop is now the sole remaining project and cannot be deleted.
    $this->get("/projects/{$shop->id}/settings")->assertOk()->assertInertia(fn ($page) => $page->where('isOnlyProject', true));
    $this->deleteJson("/projects/{$shop->id}", ['confirm' => 'Shop'])
        ->assertUnprocessable()->assertJsonValidationErrors(['project' => 'The last remaining project cannot be deleted.']);

    // Adding a third project lets Shop be deleted and promotes Blog.
    $blog = Project::query()->findOrFail($this->postJson('/projects', ['name' => 'Blog'])->assertCreated()->json('data.id'));
    $shop->services()->delete();
    $this->deleteJson("/projects/{$shop->id}", ['confirm' => 'Shop'])->assertNoContent();
    expect($blog->refresh()->is_default)->toBeTrue();
});

it('deletes the default project via the public API once another exists', function () {
    $shop = Project::query()->findOrFail($this->postJson('/api/v1/projects', ['name' => 'Shop'])->assertCreated()->json('data.id'));

    $this->deleteJson("/api/v1/projects/{$this->default->id}")->assertNoContent();
    expect(Project::query()->whereKey($this->default->id)->exists())->toBeFalse()
        ->and($shop->refresh()->is_default)->toBeTrue();

    $this->deleteJson("/api/v1/projects/{$shop->id}")
        ->assertUnprocessable()->assertJsonValidationErrors(['project' => 'The last remaining project cannot be deleted.']);
});

it('renders the projects grid with service icons, deployments and status', function () {
    $environment = projects_default_env($this->organization);
    projects_database($this->organization, 'db', $environment, 'mysql');
    $site = projects_site($this->organization, 'Web', [], $environment);
    $deployment = projects_deployment($site, 'failed', ['finished_at' => now()]);

    $this->get('/projects')->assertOk()->assertInertia(fn ($page) => $page
        ->component('Projects/Index', false)
        ->has('projects', 1)
        ->where('projects.0.name', 'Default')
        ->where('projects.0.is_default', true)
        ->where('projects.0.services_count', 2)
        ->where('projects.0.services', [
            ['kind' => 'database', 'name' => 'db', 'icon' => 'mysql'],
            ['kind' => 'site', 'name' => 'Web', 'icon' => 'laravel'],
        ])
        ->where('projects.0.environments.0.slug', 'production')
        ->where('projects.0.last_deployment.id', $deployment->id)
        ->where('projects.0.status', 'failed')
        ->where('can.create', true));

    $this->getJson('/projects')->assertOk()->assertJsonPath('data.0.name', 'Default');
});

it('renders the settings page with environments', function () {
    projects_environment($this->organization, 'staging');

    $this->get("/projects/{$this->default->id}/settings")->assertOk()->assertInertia(fn ($page) => $page
        ->component('Projects/Settings', false)
        ->where('project.id', $this->default->id)
        ->has('project.environments', 2)
        ->where('project.environments.0.slug', 'production')
        ->where('project.environments.1.slug', 'staging')
        ->where('can.manage', true));
});

it('summarises the production environment of each project and stars projects per user', function () {
    $environment = projects_default_env($this->organization);
    projects_database($this->organization, 'db', $environment);
    $server = sites_server($this->organization->id, ['name' => 'web-1']);
    $web = projects_site($this->organization, 'Web', [], $environment, [$server]);
    projects_deployment($web, 'succeeded', ['finished_at' => now()]);
    projects_site($this->organization, 'Idle', [], $environment, [$server]);
    $platform = $this->postJson('/projects', ['name' => 'Platform'])->assertCreated()->json('data.id');

    $this->putJson("/projects/{$platform}/favorite")->assertOk()->assertJsonPath('data.favorite', true);
    $this->putJson("/projects/{$platform}/favorite")->assertOk();

    $projects = collect($this->getJson('/projects')->assertOk()->json('data'))->keyBy('name');

    expect($projects['Default']['production'])->toBe(['name' => 'production', 'slug' => 'production', 'services' => 3, 'online' => 2, 'health' => 'partial'])
        ->and($projects['Default']['favorite'])->toBeFalse()
        ->and($projects['Default']['last_activity_at'])->not->toBeNull()
        ->and($projects['Platform']['favorite'])->toBeTrue()
        ->and($projects['Platform']['production'])->toMatchArray(['services' => 0, 'online' => 0, 'health' => 'empty']);

    // Favorites are per user.
    actingAsMember(Role::Viewer, $this->organization);
    expect(collect($this->getJson('/projects')->json('data'))->firstWhere('name', 'Platform')['favorite'])->toBeFalse();

    $this->deleteJson("/projects/{$platform}/favorite")->assertOk()->assertJsonPath('data.favorite', false);
});
