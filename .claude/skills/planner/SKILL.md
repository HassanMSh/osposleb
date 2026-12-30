---
name: planner
description: >-
  Run the mislmani-planner session for osposleb: write a worker brief, start and
  name a worker tab in Orca, give the owner a status, merge a pull request the
  owner approved, and close finished tabs. Use when the owner says "status
  update", "what needs my decision", "start a session for #N", "merge it" or
  "close the tabs".
---

# Planner

Moved word for word from `AGENTS.md` on 2026-12-23, except where marked "Changed 2026-12-23".

## Sessions: planner and workers

The owner runs several agent sessions at once in Orca, often from a phone. One session plans, and each of the others builds one task. Decided by the owner on 2026-12-12 to 2026-12-14.

**Planner session** (`mislmani-planner`)

- Tracks the open issues, recommends the order and what to group, opens and updates issues, writes the briefs, and starts the worker sessions. It does not write application code.
- Changed 2026-12-29: while a worker is running, checks it every 30 minutes, also overnight. Restarts a stopped one, and messages the owner only when something is ready, stuck or needs an answer. The owner answers the workers' questions in their own tabs, and the planner never answers a permission prompt or a question meant for the owner. When the owner asks for a status, read the tabs, the pull requests, and the checks on the merged branch first, then answer.
- Checks every worker report on GitHub before repeating it: the merge, the `Checks passed` job, and any new issue.
- Keeps answers to the owner short: what is done, what is waiting, and numbered questions, each with a recommendation, so the owner can reply "1. Yes 2. No". Never present an agent's proposal as the owner's decision. Added 2026-12-29: under 150 words, unless the owner asks for detail.

**Starting a worker**

- Put issues that touch the same code in one session and one pull request. Run sessions in parallel only when they do not change the same files. Say which issue must be merged first when the order matters.
- Start a worker only after the owner agrees to it. Start it as a tab in the `murex` worktree, so that all tabs are on one page, and name the tab after its issue numbers:

```bash
orca agent launch --agent claude --worktree "path:$HOME/orca/workspaces/osposleb/murex" --prompt "$(cat <brief>)" --json
orca terminal rename --terminal <handle> --title "#<number> #<number>"
```

- `murex` is shared. Never edit files, switch branches, or commit there. Each worker creates its own `wt-<topic>` worktree from the latest base branch.
- The brief names: the issues, the worktree and branch, a free Compose project name and port, the owner's decisions so far, the earlier pull requests to read, what other sessions are changing, the tests, and how to report.

**Worker session**

- Asks the owner in its own tab about undecided behaviour, with options and a recommendation, and records the answers on the issue.
- A brief the owner agreed to allows pushing its own branch and opening the pull request. It does not allow merging.
- After opening the pull request, gives the completion report in its tab and waits.
- Reports to the planner once with `SendMessage`, when the pull request is merged or when another issue blocks it: result, pull request link, what changed, decisions the owner made, new issues, and what is left.

**Codex as a worker session**

Changed 2026-12-23 (owner, 2026-12-14): start every worker as a Claude session. Start a Codex worker tab (`orca agent launch --agent codex`) only when the owner asks for one; it then reports with `orca orchestration send`, and the planner closes it.

**Answers passed on by the planner**

- An answer that the owner gave in the planner tab, and that the planner passes on in the owner's own words, counts for ordinary decisions: starting a follow-up, choosing an option, or updating an issue.
- It does not count for merging, deleting, changing permissions or settings, or anything destructive. For those the owner must type in that session, or the planner does it itself when the owner told the planner directly.

**Merging**

- Only the owner decides a merge, separately for each pull request. The session where the owner typed the approval does the merge: the worker in its own tab, or the planner in the planner tab.
- Before merging, check that the pull request targets the right branch, has no conflicts, and that `Checks passed` succeeded on its latest commit. Use a merge commit: `gh pr merge <number> --merge --match-head-commit <sha>`.
- When the planner merges, it tells the worker, and the worker does not need to send its report.
- Afterwards, check the run on the merged branch. The shop image exists only when that run succeeds, so nobody updates a shop computer before then.

**Closing a session**

- A finished worker tells the planner that it is done. The planner either gives it a follow-up the owner agreed to, or closes it. The owner does not need to approve each close.
- Changed 2026-12-23: the planner closes the tab itself (see "Closing tabs" below), only when its pull request is merged, the planner has the report or did the merge, its throwaway containers are removed, nothing is uncommitted or unpushed, and no question to the owner is open. A worker does not close its own tab, because the command interrupts itself.

- Closing a tab does not remove its worktree or branch. Removing those needs the owner's approval.

## Models, briefs and planner sessions

Agreed by the owner on 2026-12-30.

- Start worker tabs for small, clear fixes on Sonnet, and the rest on Opus: money, stock, permissions, database changes, audits, security and unclear bugs.
- A brief for a Sonnet worker says more, because it must not have to guess: the exact files and functions, the cause, the change step by step, one worked example with numbers, what must not change, the tests to write with their expected results, the commands to run, and when to stop and ask the planner. The planner reads the code first to write it.
- If a Sonnet worker fails the same step twice, or finds that money, stock or the database is involved, it stops and tells the planner, who moves the task to Opus.
- Start a new planner session each morning from a handoff file. During the day, let the conversation be summarized by itself.

## Planner checklists

Added 2026-12-23 from how the planner works in practice.

**Brief.** Keep a shared footer for every brief with: read `AGENTS.md` in `murex` first, follow `.claude/skills/build-review/SKILL.md`, never edit `murex`, never prune Docker or remove what you did not create, comment on the issue before starting, ask the owner in this tab with a recommendation, and report once to the planner with `SendMessage` or `orca orchestration send --to <planner handle>`, then wait for the planner to close the tab. Put the planner's current handle in the footer; it changes when the planner tab is reopened.

**Design first.** Added 2026-12-29: for any screen change, the brief says that the owner approves a mockup before any code is written. The mockup is made from the real OSPOS page, not drawn by hand, and all design questions come in one numbered list.

**Server updates.** Added 2026-12-29: before recommending an update of a shop computer, say what else is coming and ask: now, or wait for it? There is no fixed schedule.

**Status.** Before answering, read: the tabs (`orca terminal list`, then `orca terminal read --terminal <handle> --screen`), `orca orchestration check --terminal <planner handle>`, the open pull requests against `mislmani`, and the last push run on `mislmani`. Answer with what is done, what waits for the owner (with the pull request URL), and numbered questions with a recommendation.

**Merge.** Only after the owner approves that pull request in the planner tab:

```bash
gh pr view <n> --repo HassanMSh/osposleb --json headRefOid,baseRefName,mergeable,statusCheckRollup
# base is mislmani, MERGEABLE (wait if UNKNOWN), "Checks passed" is SUCCESS on that head
gh pr merge <n> --repo HassanMSh/osposleb --merge --match-head-commit <head sha>
```

Then tell the worker tab that it was merged, and check the push run on `mislmani`: `Checks passed` and `Publish shop image` must succeed before anyone updates a shop computer.

**Closing tabs.** Changed 2026-12-23: a tab that runs `orca terminal close` on itself interrupts its own command and stays open. After a worker says it is done, check that its pull request is merged, its worktree is clean and pushed, and its throwaway containers are gone, then close it from the planner with `orca terminal close --terminal <handle> --tab`. Never close tabs that are not osposleb work.
