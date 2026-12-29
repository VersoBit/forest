<?php

namespace Forest\Recipes\Domain\Policies;

use Forest\Identity\Contracts\ChecksOrganizationAccess;
use Forest\Recipes\Domain\Models\Recipe;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Authenticatable;

final class RecipePolicy
{
    use ChecksOrganizationAccess;

    public function view(Authenticatable $user, Recipe $recipe): Response
    {
        return $this->checkOrganizationAccess($user, $recipe, 'recipes.view', 'recipes.view');
    }

    public function update(Authenticatable $user, Recipe $recipe): Response
    {
        return $this->checkOrganizationAccess($user, $recipe, 'recipes.manage', 'recipes.view');
    }

    public function delete(Authenticatable $user, Recipe $recipe): Response
    {
        return $this->checkOrganizationAccess($user, $recipe, 'recipes.manage', 'recipes.view');
    }

    public function run(Authenticatable $user, Recipe $recipe): Response
    {
        return $this->checkOrganizationAccess($user, $recipe, 'recipes.run', 'recipes.view');
    }
}
