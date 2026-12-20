import type { Agent } from 'http';

/** URL used for the OTLP/HTTP request envelope when the transport is a Unix socket. */
export const UNIX_EXPORT_ENDPOINT = 'http://localhost:4318';

export type AgentFactory = (protocol: string) => Agent | Promise<Agent>;

/**
 * OTel `httpAgentOptions` factory that connects every exporter request to a Unix socket.
 * `http` and `net` are imported dynamically so instrumentation-http can patch them first.
 */
export function unixSocketAgentFactory(socketPath: string): AgentFactory {
  return async () => {
    const [{ Agent }, { connect }] = await Promise.all([import('http'), import('net')]);

    class UnixSocketAgent extends Agent {
      constructor() {
        super({ keepAlive: true });
      }

      override createConnection() {
        return connect({ path: socketPath });
      }
    }

    return new UnixSocketAgent();
  };
}
