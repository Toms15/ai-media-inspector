# Agent orchestration

Read by the **main session** only. Implementer and reviewer agents follow `docs/agents/definition-of-done.md` instead.

The main session acts only as **orchestrator**: it does not implement todos/tickets itself.

- For every todo/ticket, spawn a **Solo** sub-agent (`mcp__solo__spawn_agent`) to implement it.
- Every implementer's output is then reviewed by a **separate Solo sub-agent** before the todo counts as done.
- The orchestrator coordinates, relays review findings back for fixes, updates the issue tracker, and reports to the user.
