<?php

namespace Forest\Databases\Application;

use Forest\Fleet\Contracts\AgentGateway;
use Forest\Fleet\Contracts\Data\CommandHandle;
use Forest\Fleet\Contracts\Exceptions\AgentUnavailable;
use Illuminate\Validation\ValidationException;

/**
 * Thin wrapper over the AgentGateway that turns "no agent" into a user-facing validation error.
 */
final class AgentCommands
{
    public const NOT_CONNECTED = 'The server agent is not connected.';

    public function __construct(private readonly AgentGateway $agents) {}

    /**
     * @param  array<string, mixed>  $payload
     *
     * @throws ValidationException when the server has no agent
     */
    public function dispatch(string $serverId, string $type, array $payload, int $timeout, string $key, string $field = 'server'): CommandHandle
    {
        try {
            return $this->agents->dispatch($serverId, $type, $payload, $timeout, $key);
        } catch (AgentUnavailable) {
            throw ValidationException::withMessages([$field => self::NOT_CONNECTED]);
        }
    }

    /**
     * Background variant: returns null when the server has no agent.
     *
     * @param  array<string, mixed>  $payload
     */
    public function tryDispatch(string $serverId, string $type, array $payload, int $timeout, string $key): ?CommandHandle
    {
        try {
            return $this->agents->dispatch($serverId, $type, $payload, $timeout, $key);
        } catch (AgentUnavailable) {
            return null;
        }
    }
}
