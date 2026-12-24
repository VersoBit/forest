<?php

namespace Forest\Databases\Contracts\Exceptions;

use RuntimeException;

final class KopiaUnavailable extends RuntimeException
{
    public static function notConfigured(): self
    {
        return new self('Kopia backups are not configured for this organization. Configure a repository under Settings → Backup storage.');
    }

    public static function notReady(string $message = ''): self
    {
        return new self($message !== '' ? "The organization's Kopia repository is not ready: {$message}" : "The organization's Kopia repository is not ready.");
    }
}
