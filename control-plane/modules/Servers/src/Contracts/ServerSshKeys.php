<?php

namespace Forest\Servers\Contracts;

/**
 * What Forest lets log in to a server over SSH (Security's baseline report compares the server against it).
 */
interface ServerSshKeys
{
    /**
     * The public keys Forest installs, per unix user (the forest and root users), as OpenSSH lines.
     *
     * @return array<string, list<string>>
     */
    public function authorizedKeys(string $serverId): array;

    public function sshPort(string $serverId): int;
}
