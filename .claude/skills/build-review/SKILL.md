---
name: build-review
description: >-
  Build and review one osposleb task: hand the implementation to the newest
  Codex Luna and the review to the newest Codex Sol with codex exec, run
  throwaway Docker stacks safely, and run PHPUnit and the style gate. Use in
  every worker session before writing code, and whenever a brief says
  "implement", "review" or "run the tests".
---

# Build and review

Moved word for word from `AGENTS.md` on 2026-12-23, except where marked "Changed 2026-12-23".

## Models

Changed 2026-12-23: never write a fixed Luna or Sol version. Look up the newest ones at the start of the session, and stop and tell the owner if the lookup prints nothing:

```bash
latest() { codex debug models | jq -r '.models[] | select(.visibility=="list") | .slug' | grep -- "-$1\$" | sort -V | tail -1; }
LUNA=$(latest luna); SOL=$(latest sol); echo "$LUNA $SOL"
```

Below, `$LUNA` and `$SOL` are those names. Name the model that actually ran in every report.

## Agent roles

- In a Claude session, hand implementation work to Luna (`$LUNA`), run through the Codex command line: `codex exec -m "$LUNA" -c model_reasoning_effort="high"`. Changed 2026-12-29: use `xhigh` only when the change touches money, stock, permissions or the database. For the first two tasks at `high`, report the build time and the number of review findings, so the owner can compare.
- Hand review work to Sol (`$SOL`): `codex exec -m "$SOL" -c model_reasoning_effort="high"`.
- Pass `-m` and the reasoning effort every time. The local Codex default model and medium effort are used otherwise, so leaving them out silently runs the wrong model or a weaker setting.
- Close standard input (`< /dev/null`) or `codex exec` waits forever.
- Do not rewrite older reports that name older models. They record what actually ran at the time.
- Forbid `ps`, `pgrep`, `pkill`, `kill` and `top` in every delegated prompt, because the implementation agent can match and kill its own process.
- The coordinating agent keeps audit, decision records, review, Git and GitHub operations, and is responsible for checking whatever the implementation agent returns before it is committed.
- Name the model that actually ran the work in the phase completion report. Do not record an intended model as if it had been used.
- The rules above are for the coordinating agent only. If you are Luna (`$LUNA`) or Sol (`$SOL`) and were started by `codex exec`, you are the worker, not the coordinator. They do not apply to a Codex worker session in an Orca tab, which coordinates its own task (see "Codex as a worker session" in `.claude/skills/planner/SKILL.md`).
- If you are Luna (`$LUNA`) started by `codex exec`, you are the implementer. Do the work yourself in this run. Do not start `codex exec`, another Codex session, or any sub-agent, and do not hand the task on to another model.
- If you are Sol (`$SOL`) started by `codex exec`, you are the reviewer. Review the work yourself in this run and do not edit files. Do not start `codex exec`, another Codex session, or any sub-agent, and do not run your own review rounds.
- One run is one round. The implementer and the reviewer each finish their run with a report and stop. The coordinating agent decides whether another round is needed and starts it.
- Match the checks in each brief to the size of the change. A small fix round runs only the affected test files, the style gate on the changed PHP files, and at most two screenshots (Arabic desktop and phone) when the screen changed. Run the full PHPUnit suite (no database, clean database, seeded database) and the full screenshot set once, in the final round before the pull request is opened or updated. Do a fix of a few lines directly instead of starting a new implementer round. Decided by the owner on 2026-10-10, after small fix rounds took 15 to 45 minutes each.

### Containers for the implementer

- Use `bash tools/ospos-test.sh <issue> test`, `style`, `up`, and `down`; do not build a separate test or style setup.
- The shared script owns its labelled containers, networks, volumes, port, snapshots, cache, and PHPUnit concurrency limit.
- The implementer sandbox on this laptop cannot reach Podman, so the coordinating agent runs the script and sends back the results.
- Luna (`$LUNA`) may start Docker containers to run tests, a throwaway app stack, or browser QA, but only from inside the Codex sandbox.
- Start it with `-s workspace-write -c sandbox_workspace_write.network_access=true --add-dir ~/hassan/pos/plans`. Leave out `--add-dir` on a computer without the plans folder. Files outside the worktree and the added folders stay read-only, and the network setting is what lets the Docker command reach the Docker service.
- Never start the implementer with `danger-full-access` or `--dangerously-bypass-approvals-and-sandbox`.
- The Docker service runs as root, so the sandbox does not limit what a container mounts. The rules below are therefore part of every implementer brief.
- Use one throwaway Compose project per task, named after the issue (for example `ospos143`), with its own network, its own volumes, and its own host port bound to `127.0.0.1`.
- Mount only the task worktree read-write. Mount anything else read-only, such as `vendor` from the main checkout.
- Never mount `/`, the home folder, `/var/run/docker.sock`, or any path outside the project folders (see "Working directory").
- Never run privileged containers or containers with host networking.
- Never stop, remove, or change containers, volumes, or networks the implementer did not create in this run, including the development stack (`ospos_dev`, `mysql`, port 18090) and other throwaway projects.
- Never run `docker push`, `docker login`, `docker logout`, or `docker system prune`, and never tag an image as `hassanshamseddine/*`.
- Remove the throwaway project with its volumes (`docker compose down -v`) before finishing, and say in the report that it was removed.
- The reviewer, Sol (`$SOL`), still runs with `-s read-only` and never starts containers.


## Commands

Commands used in almost every session, from the main checkout or a worktree:

```bash
# Priority labels, then every open issue with its labels
gh label list --repo HassanMSh/osposleb --limit 100 | grep -i -E "prio|urgent|critical|high"; echo ---; gh issue list --repo HassanMSh/osposleb --state open --limit 200 --json number,title,labels --jq '.[] | "\(.number)\t\(.title)\t\([.labels[].name]|join(","))"'

# Read one issue in full (use rtk proxy, plain output can come back empty)
rtk proxy gh issue view <number> --json title,body,labels,state,comments

# Say that an issue is being implemented, before starting on it
gh issue comment <number> --repo HassanMSh/osposleb --body "Being implemented now (<date>) on branch <branch>."

# Search before opening an issue
gh issue list --repo HassanMSh/osposleb --state all --search "<words>"

# New worktree and branch for a normal task, from the latest develop
git fetch origin && git worktree add -b feat/<topic> <worktrees folder>/wt-<topic> origin/develop

# For an issue labelled mislmani, branch from the latest mislmani
git fetch origin && git worktree add -b feat/<topic> <worktrees folder>/wt-<topic> origin/mislmani

# Implementer and reviewer runs (see "Agent roles"); stdin must be closed
# Luna: "high", or "xhigh" for money, stock, permissions or the database
codex exec -m "$LUNA" -c model_reasoning_effort="high" -s workspace-write -c sandbox_workspace_write.network_access=true --add-dir ~/hassan/pos/plans -C <worktree> "<prompt>" < /dev/null
codex exec -m "$SOL" -c model_reasoning_effort="high" -s read-only -C <worktree> "<prompt>" < /dev/null

# PHPUnit runs without a database, with a clean database, and with the used-shop seed.
bash tools/ospos-test.sh <issue> test
# Focused runs default to the clean database; select a mode when needed.
bash tools/ospos-test.sh <issue> test --mode clean --filter '<text>'
# The CI PHP syntax and coding-standards gate runs in the same runtime image.
bash tools/ospos-test.sh <issue> style
# Add a false failure only after it also fails in an unchanged base worktree.
# Record its exact mode, kind, full test id, literal message, and cause in tests/known-failures.tsv.
# To prove it: `git worktree add --detach <folder> origin/mislmani`, then run the script of that folder with `<issue>-base`.
# That branch has the script once #495 is merged into it.

# Normal pull request against develop, after merging develop into the branch
git merge origin/develop && git push -u origin <branch>
gh pr create --base develop --head <branch> --title "<title>" --body-file <file>

# Pull request for a mislmani issue, after merging mislmani into the branch
git merge origin/mislmani && git push -u origin <branch>
gh pr create --base mislmani --head <branch> --title "<title>" --body-file <file>
```

