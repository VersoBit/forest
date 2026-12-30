<?php

use Forest\Identity\Contracts\ChecksOrganizationAccess;
use Forest\Identity\Contracts\OrganizationAccess;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

function checks_org_policy(OrganizationAccess $access): object
{
    return new class($access)
    {
        use ChecksOrganizationAccess;

        public function view(Authenticatable $user, Model|string $resource): Response
        {
            return $this->checkOrganizationAccess($user, $resource, 'example.view', 'example.view');
        }

        public function manage(Authenticatable $user, Model|string $resource): Response
        {
            return $this->checkOrganizationAccess($user, $resource, 'example.manage', 'example.view');
        }
    };
}

function checks_org_model(string $organizationId): Model
{
    $model = new class extends Model
    {
        protected $guarded = [];
    };
    $model->forceFill(['organization_id' => $organizationId]);

    return $model;
}

it('allows with the action permission and forbids with 403 without it', function () {
    $user = Mockery::mock(Authenticatable::class);
    $access = Mockery::mock(OrganizationAccess::class);
    $access->shouldReceive('can')->with($user, 'org-1', 'example.view')->andReturn(true);
    $access->shouldReceive('can')->with($user, 'org-1', 'example.manage')->andReturn(false);

    $policy = checks_org_policy($access);
    $model = checks_org_model('org-1');

    expect($policy->view($user, $model)->allowed())->toBeTrue()
        ->and($policy->manage($user, $model)->denied())->toBeTrue()
        ->and($policy->manage($user, $model)->status())->toBeNull();
});

it('hides resources of organizations the caller cannot view as 404', function () {
    $user = Mockery::mock(Authenticatable::class);
    $access = Mockery::mock(OrganizationAccess::class);
    $access->shouldReceive('can')->with($user, 'org-2', 'example.view')->andReturn(false);

    $policy = checks_org_policy($access);
    $model = checks_org_model('org-2');

    expect($policy->view($user, $model)->status())->toBe(404)
        ->and($policy->manage($user, $model)->status())->toBe(404);
});

it('accepts an organization id string directly', function () {
    $user = Mockery::mock(Authenticatable::class);
    $access = Mockery::mock(OrganizationAccess::class);
    $access->shouldReceive('can')->with($user, 'org-9', 'example.view')->andReturn(true);
    $access->shouldReceive('can')->with($user, 'org-9', 'example.manage')->andReturn(true);

    $policy = checks_org_policy($access);

    expect($policy->manage($user, 'org-9')->allowed())->toBeTrue();
});
