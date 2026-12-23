<?php

namespace Forest\Databases\Contracts\Data;

/**
 * Ephemeral Kopia connection payload sent inside kopia.* agent commands.
 * Contains secrets: callers must never log or persist $payload.
 */
final readonly class KopiaConnectionPayload
{
    /**
     * @param  array<string, mixed>  $payload  matches schema $defs/kopia
     */
    public function __construct(
        public string $repositoryId,
        public string $storageProviderId,
        public string $compression,
        #[\SensitiveParameter] public array $payload,
    ) {}
}
