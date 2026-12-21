<?php

namespace Forest\Insights\Application\Actions;

use Forest\Identity\Contracts\AuditLog;
use Forest\Identity\Contracts\OrganizationAccess;
use Forest\Insights\Domain\Models\Issue;
use Illuminate\Validation\ValidationException;

final class AssignIssue
{
    public function __construct(
        private readonly OrganizationAccess $access,
        private readonly AuditLog $audit,
    ) {}

    /**
     * @throws ValidationException when the assignee is not a member of the issue's organization
     */
    public function __invoke(Issue $issue, ?string $assigneeId, string $userId): void
    {
        if ($assigneeId !== null && ! $this->access->isMember($assigneeId, $issue->organization_id)) {
            throw ValidationException::withMessages(['assignee_id' => 'The assignee must be a member of the organization.']);
        }

        if ($issue->assignee_id === $assigneeId) {
            return;
        }

        $issue->forceFill(['assignee_id' => $assigneeId])->save();
        $issue->record($assigneeId ? 'assigned' : 'unassigned', $userId, $assigneeId ? ['assignee_id' => $assigneeId] : []);
        $this->audit->record('insights.issue.assigned', 'insights_issue', $issue->id, ['assignee_id' => $assigneeId], $issue->organization_id, $userId);
    }
}
