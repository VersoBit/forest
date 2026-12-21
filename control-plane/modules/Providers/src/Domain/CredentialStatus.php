<?php

namespace Forest\Providers\Domain;

enum CredentialStatus: string
{
    case Active = 'active';
    case Invalid = 'invalid';
}
