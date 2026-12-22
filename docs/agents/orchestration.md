# Agent orchestration

Read by the **main session** only. Implementer and reviewer agents follow `docs/agents/definition-of-done.md` instead.

The main session acts only as **orchestrator**: it does not implement todos/tickets itself.

- For every todo/ticket, spawn a **Solo** sub-agent (`mcp__solo__spawn_agent`) to implement it.
- Every implementer's output is then reviewed by a **separate Solo sub-agent** before the todo counts as done.
- The orchestrator coordinates, relays review findings back for fixes, updates the issue tracker, and reports to the user.
- When an agent goes idle, read the permission request it is stopped on before doing anything else. Refuse it if it is destructive.

## What every agent prompt includes

Sub-agents do not read this file, so every implementer and reviewer prompt states these rules:

- **Deleting:** never `rm` on a variable; delete only by full literal path.
- **Disk space is limited:** keep measurements light and delete temporary files when done.
- **Docker:** never touch another project's containers. If Docker restarts, check that it did not start any of them again.
- **wp-env:** only while holding the Solo lock `wp-env-8890`; at the end, stop wp-env and release the lock.
- **Worktree:** one separate worktree per agent, never shared.
- **Lifetime:** implementer and reviewer stay active until the PR is merged.
- **Backports to `release/1.0`:** adapted by hand in their own PR. The Rules version stays 1.0, and no 1.1 feature comes along.
