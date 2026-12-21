<?php

namespace Forest\SourceControl\Http\Controllers\Api;

use Forest\Identity\Contracts\CurrentOrganization;
use Forest\Identity\Contracts\OrganizationAccess;
use Forest\Kernel\Http\Controller;
use Forest\SourceControl\Application\Actions\CreateConnection;
use Forest\SourceControl\Domain\Models\Connection;
use Forest\SourceControl\Http\Requests\StoreConnectionRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Public API v1: source control connections (credentials are write-only and never returned).
 */
final class ConnectionApiController extends Controller
{
    public function __construct(
        private readonly CurrentOrganization $organization,
        private readonly OrganizationAccess $access,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $organizationId = $this->organization->requireId();
        $this->access->authorize($request->user(), $organizationId, 'source_control.view');

        return response()->json(['data' => Connection::query()
            ->where('organization_id', $organizationId)
            ->orderBy('created_at')
            ->get()
            ->map(fn (Connection $connection) => $this->resource($connection))
            ->all()]);
    }

    public function store(StoreConnectionRequest $request, CreateConnection $create): JsonResponse
    {
        $organizationId = $this->organization->requireId();
        $this->access->authorize($request->user(), $organizationId, 'source_control.manage');

        $connection = $create(
            $organizationId,
            $request->user()?->getAuthIdentifier(),
            $request->provider(),
            $request->validated('auth_type'),
            $request->credentials(),
            $request->validated('name'),
            $request->validated('base_url'),
        );

        return response()->json(['data' => $this->resource($connection)], 201);
    }

    /**
     * @return array<string, mixed>
     */
    private function resource(Connection $connection): array
    {
        return [
            'id' => $connection->id,
            'provider' => $connection->provider->value,
            'name' => $connection->name,
            'auth_type' => $connection->auth_type,
            'base_url' => $connection->base_url,
            'created_at' => $connection->created_at?->toIso8601String(),
        ];
    }
}
