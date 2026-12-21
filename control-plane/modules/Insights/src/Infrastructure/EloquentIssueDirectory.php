<?php

namespace Forest\Insights\Infrastructure;

use Forest\Insights\Contracts\Data\IssueData;
use Forest\Insights\Contracts\IssueDirectory;
use Forest\Insights\Contracts\IssueStatus;
use Forest\Insights\Domain\Models\Issue;

final class EloquentIssueDirectory implements IssueDirectory
{
    public function find(string $issueId): ?IssueData
    {
        return Issue::query()->find($issueId)?->toData();
    }

    public function open(string $organizationId, ?string $siteId = null, int $limit = 50): array
    {
        return Issue::query()
            ->where('organization_id', $organizationId)
            ->where('status', IssueStatus::Open)
            ->when($siteId, fn ($query) => $query->where('site_id', $siteId))
            ->orderByDesc('last_seen_at')
            ->limit($limit)
            ->get()
            ->map(fn (Issue $issue) => $issue->toData())
            ->all();
    }
}
