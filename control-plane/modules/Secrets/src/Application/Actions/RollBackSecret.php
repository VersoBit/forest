<?php

namespace Forest\Secrets\Application\Actions;

use Forest\Secrets\Application\SecretCipher;
use Forest\Secrets\Domain\Models\Secret;
use Forest\Secrets\Domain\Models\SecretVersion;
use Illuminate\Validation\ValidationException;

/**
 * Roll back to version N: a new version with N's value (re-sealed for its own version number). History is
 * never rewritten. The copy happens on the server, so it is not a read of the value (no access log entry).
 * A linked version that recorded the value it had upstream is restored pinned to that value.
 */
final class RollBackSecret
{
    public function __construct(
        private readonly SecretCipher $cipher,
        private readonly SetSecretValue $set,
    ) {}

    public function __invoke(Secret $secret, int $version, ?string $userId): SecretVersion
    {
        $target = SecretVersion::query()->where('secret_id', $secret->id)->where('version', $version)->first();

        if ($target === null) {
            throw ValidationException::withMessages(['version' => "Version {$version} does not exist."]);
        }

        if ($target->disabled_at !== null) {
            throw ValidationException::withMessages(['version' => "Version {$version} is disabled; it can't be restored."]);
        }

        if ($version === $secret->current_version) {
            throw ValidationException::withMessages(['version' => "Version {$version} is already the current version."]);
        }

        // A linked version with a snapshot pins the secret to that value (deployments stop asking the provider).
        $snapshot = $this->cipher->openSnapshot($secret, $target);

        return ($this->set)($secret, $this->cipher->open($secret, $target), $userId, restoredFrom: $version, snapshot: $snapshot, note: $snapshot !== null ? "Pinned to the value of v{$version}" : null);
    }
}
