<?php

namespace Forest\Limits\Http\Controllers;

use Forest\Identity\Contracts\OrganizationAccess;
use Forest\Kernel\Http\Controller;
use Forest\Limits\Application\CapacityReport;
use Forest\Servers\Contracts\ServerDirectory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class CapacityController extends Controller
{
    /**
     * GET /servers/{server}/capacity (and /api/v1/…): every service's limits on the server against its RAM and cores.
     */
    public function show(Request $request, string $server, ServerDirectory $servers, OrganizationAccess $access, CapacityReport $report): JsonResponse
    {
        $data = $servers->find($server);

        // Other organizations' servers don't exist.
        abort_if($data === null || ! $access->can($request->user(), $data->organizationId, 'servers.view'), 404);

        return response()->json(['data' => $report->for($data)]);
    }
}
