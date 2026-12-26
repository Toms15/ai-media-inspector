# Agent orchestration

Read by the **main session** only. Implementer and reviewer agents follow `docs/agents/definition-of-done.md` instead.

The main session acts only as **orchestrator**: it does not implement todos/tickets itself.

- For every todo/ticket, spawn a **Solo** sub-agent (`mcp__solo__spawn_agent`) to implement it.
- Every implementer's output is then reviewed by a **separate Solo sub-agent** before the todo counts as done.
- The orchestrator coordinates, relays review findings back for fixes, updates the issue tracker, and reports to the user.
- Give each agent its own worktree. Keep implementer and reviewer available for fixes and re-review: do not close them before the merge.
- When an agent goes idle, first check whether it is stopped on a permission request, and read it before answering. Refuse any `rm` on a variable, and anything that deletes or overwrites what the agent did not create.

## What every agent prompt includes

Sub-agents do not read this file, so every implementer and reviewer prompt states these rules:

- **Deleting:** never `rm` on a variable; delete only by full literal path.
- **Disk space is limited:** keep measurements light and delete temporary files when done.
- **Measurements by hand:** a script that calls `FixtureFactory::file()` ends with `FixtureFactory::remove_files()`, or writes its files in its own temporary directory and deletes it; otherwise the `imprinta*` files stay in the system temp directory.
- **Docker:** never touch another project's containers. If Docker is down, tell the orchestrator instead of restarting it; after any restart, report other projects' containers that started again.
- **wp-env:** only while holding the Solo lock `wp-env-8890`; as soon as the tests that need it finish, stop wp-env and release the lock.
- **Worktree:** the full path of the agent's own worktree; it works only there.
- **Lifetime:** stay available for fixes and re-review until the PR is merged.
- **Limits against hostile input:** answer the four questions in `CODING_STANDARDS.md`, "Reading image files", in the PR.
- **Backports to `release/1.0`** (only in those prompts): branch from `release/1.0` and open the PR against it, not `main`; adapt the fix by hand. The Rules version stays 1.0, the owner's exception to the bump in `CODING_STANDARDS.md`. No 1.1 feature comes along.
