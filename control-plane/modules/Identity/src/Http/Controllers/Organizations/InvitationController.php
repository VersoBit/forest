<?php

namespace Forest\Identity\Http\Controllers\Organizations;

use Forest\Identity\Application\Actions\AcceptInvitation;
use Forest\Identity\Application\Actions\InviteMember;
use Forest\Identity\Application\Actions\RevokeInvitation;
use Forest\Identity\Contracts\Role;
use Forest\Identity\Domain\Models\User;
use Forest\Kernel\Http\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class InvitationController extends Controller
{
    use ResolvesOrganization;

    public function store(Request $request, InviteMember $invite): RedirectResponse
    {
        $organization = $this->organization();
        $this->authorize('manageMembers', $organization);

        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'role' => ['required', Rule::enum(Role::class)->only(Role::assignable())],
        ]);

        /** @var User $inviter */
        $inviter = $request->user();
        $invite($organization, $inviter, $data['email'], Role::from($data['role']));

        return back();
    }

    public function destroy(string $invitation, RevokeInvitation $revoke): RedirectResponse
    {
        $organization = $this->organization();
        $this->authorize('manageMembers', $organization);

        $revoke($organization->invitations()->findOrFail($invitation));

        return back();
    }

    public function show(Request $request, string $token): Response
    {
        $invitation = AcceptInvitation::findPending($token);

        /** @var User $user */
        $user = $request->user();

        return Inertia::render('Identity/invitations/show', [
            'token' => $token,
            'invitation' => $invitation ? [
                'organization' => $invitation->organization?->name,
                'role' => $invitation->role->label(),
                'invited_by' => $invitation->inviter?->name,
                'email_matches' => mb_strtolower($invitation->email) === mb_strtolower($user->email),
                'email' => $invitation->email,
                'expires_at' => $invitation->expires_at->toIso8601String(),
            ] : null,
        ]);
    }

    public function accept(Request $request, string $token, AcceptInvitation $accept): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $accept($user, $token);

        return redirect(config('fortify.home'));
    }
}
