<?php

namespace Tests\Support;

use DateTimeImmutable;
use DateTimeInterface;
use Forest\Fleet\Contracts\AgentDirectory;
use Forest\Fleet\Contracts\AgentStatus;
use Forest\Fleet\Contracts\Data\AgentInfo;

/**
 * In-memory AgentDirectory. Facts are keyed by server id and may be mutated directly while a test runs;
 * servers absent from `$facts` have no agent (unless a `'*'` entry supplies facts for every server).
 */
final class FakeAgentDirectory implements AgentDirectory
{
    /** @var array<string, array<string, mixed>> server id => facts */
    public array $facts;

    /**
     * @param  array<string, array<string, mixed>>  $facts  server id => facts
     */
    public function __construct(
        array $facts = [],
        private readonly string $version = '1.0.0',
        private readonly string $host = 'host',
        private readonly string $arch = 'amd64',
    ) {
        $this->facts = $facts;
    }

    /**
     * @param  array<string, array<string, mixed>>  $facts  server id => facts
     */
    public static function install(array $facts = [], string $version = '1.0.0', string $host = 'host', string $arch = 'amd64'): self
    {
        $directory = new self($facts, $version, $host, $arch);
        app()->instance(AgentDirectory::class, $directory);

        return $directory;
    }

    public function forServer(string $serverId): ?AgentInfo
    {
        return $this->forServers([$serverId])[$serverId] ?? null;
    }

    public function forServers(array $serverIds): array
    {
        $out = [];

        foreach ($serverIds as $id) {
            $facts = $this->facts[$id] ?? $this->facts['*'] ?? null;

            if ($facts !== null) {
                $out[$id] = new AgentInfo('agent', $id, AgentStatus::Online, $this->version, $this->host, $this->arch, $facts, [], new DateTimeImmutable, null, null);
            }
        }

        return $out;
    }

    public function metrics(string $serverId, DateTimeInterface $since): array
    {
        return [];
    }
}
