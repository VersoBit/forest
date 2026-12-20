<?php

namespace Forest\Secrets\Domain\Enums;

enum ProviderStatus: string
{
    case Untested = 'untested';
    case Ok = 'ok';
    case Error = 'error';
}
