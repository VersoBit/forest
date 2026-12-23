<?php

namespace Forest\Databases\Contracts;

enum BackupBackend: string
{
    case Fkb1 = 'fkb1';
    case Kopia = 'kopia';

    public function label(): string
    {
        return match ($this) {
            self::Fkb1 => 'Standard (FKB1)',
            self::Kopia => 'Kopia (Direct to S3)',
        };
    }
}
