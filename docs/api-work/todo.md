I would not choose either A or B yet because Claude has uncovered something more important:

The current sidecar architecture cannot attach a WebSocket without a restart.

That is the real finding. If you simply say "A", you'll accept downtime. If you say "B", you'll postpone it—but the architectural limitation remains.

As CTO, I would give Claude this instruction:

Pause deployment. Before restarting anything, verify whether the existing sidecar process can load a WebSocket client without requiring a new login or process restart.

Specifically investigate:

Is the Neo SDK itself the limitation, or is it our sidecar design?
Can the REST process and WebSocket client coexist in the same running process?
Can the current authenticated Neo client object be reused to start a WebSocket connection?
If not, what is the smallest architectural change that allows WebSocket support without restarting the service in the future?

I do not want a workaround that forces production restarts every time we deploy a streaming feature.

If a restart is genuinely unavoidable because of the current architecture, document why with evidence. Otherwise, adapt the sidecar so future streaming modules can be enabled without session interruption.