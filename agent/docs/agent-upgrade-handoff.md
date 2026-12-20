# Agent upgrades and supervised programs

A server's `forest-agent` runs supervised programs (workers, daemons and other long-running services from `proc.apply`)
as child processes it owns. Their restart loops, stdout/stderr pipes and stop handling live in the agent process, so a
new agent binary cannot take them over. Changing systemd's `KillMode` does not change that ownership: it only decides
which processes systemd signals when the unit stops.

For that reason `system.upgrade_agent` does not claim a zero-downtime handoff. When it will restart the agent (the
default, and an explicit `restart: true`), it first asks the supervisor for a handoff reservation:

- The reservation is refused while any supervised program exists, including a program that is only waiting for its
  masked environment variables after a reboot. The error lists the programs; no download or binary replacement happens.
- While the reservation is held, `proc.apply`, `ApplyWithSlices` and `proc.restart` are refused. This prevents a new
  program from starting that the pending agent restart would orphan.
- The reservation is acquired before the binary is downloaded or replaced and stays held across the swap and the
  delayed restart. It is released on every failure, if the restart cannot begin, and if the asynchronous restart call
  returns an error. A release is idempotent and cannot clear a later reservation.
- When the binary was staged by an earlier request (`restart: false`, or a swap whose restart failed) and the running
  agent is still an older build, a restart request acquires the same reservation before scheduling the restart.
- An upgrade that finds the requested build already installed and running is a true no-op: it reserves nothing and
  schedules no restart.
- `restart: false` stages the new binary without reserving the supervisor and without restarting. It is not a safe
  manual restart path: the running processes are still owned by the old agent. A later upgrade request with restart
  enabled enforces the guard before restarting the staged binary.

## Operator guidance

Do not treat the reservation as process adoption; it is a fail-closed guard. To upgrade a server with supervised
programs:

1. Drain the server's supervised workloads through the control plane (stop the sites, workers and daemons that use
   `proc.apply`, and wait until the agent reports no programs in `proc.status` and no sites in `missing_secrets`).
2. Trigger the agent upgrade (`POST /api/v1/servers/{server}/agent/upgrade` or the panel's agent update action).
3. Let the agent restart. The new agent starts and the control plane reapplies the desired programs, creating fresh
   processes under the new binary.

If an upgrade is refused with `agent handoff unsafe: supervised programs present (...)` or
`agent handoff already pending`, stop the named supervised programs (or wait for the other upgrade to finish) and
retry. Failed downloads, failed pre-flight checks and restart scheduling errors release the reservation automatically;
retrying is safe and resumes from the installed or staged binary. If the restart callback fails after the swap, the
reservation is released so the agent keeps accepting program changes until the next upgrade attempt.

This guard protects supervised workloads from being left behind; it does not make an upgrade zero-downtime. Plan a
maintenance window for servers with running supervised programs.
