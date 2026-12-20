<?php

namespace Forest\Insights\Http\Controllers;

use Forest\Insights\Application\Actions\CommentOnIssue;
use Forest\Insights\Domain\Models\Issue;
use Forest\Insights\Domain\Models\IssueComment;
use Forest\Kernel\Http\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class CommentController extends Controller
{
    public function store(Request $request, Issue $issue, CommentOnIssue $comment): RedirectResponse
    {
        $this->authorize('update', $issue);
        $data = $request->validate(['body' => ['required', 'string', 'max:10000']]);

        $comment($issue, (string) $request->user()?->getAuthIdentifier(), $data['body']);

        return back();
    }

    public function destroy(Request $request, Issue $issue, IssueComment $comment): RedirectResponse
    {
        $this->authorize('view', $issue);
        abort_unless($comment->issue_id === $issue->id, 404);
        abort_unless($comment->user_id === $request->user()?->getAuthIdentifier(), 403, 'You can only delete your own comments.');

        $comment->delete();
        $issue->record('comment_deleted', $comment->user_id, ['comment_id' => $comment->id]);

        return back();
    }
}
