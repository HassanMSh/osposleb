# AGENTS.md

## Project

This repository customizes OSPOS for small supermarket and fast-food deployments in Lebanon.

The priority is a working, maintainable solution delivered quickly. This is not an enterprise-grade rewrite.

## Current project status

- Phase status lives in `docs/adr/progress-checklist.md`, which is untracked and stays on the developer machine. Read it for what is done and what is open, and update it at the end of every phase instead of adding status here. Individual open items live in GitHub issues (see below).
- Approved baseline: `develop` snapshot `bcc9efc7c1ecf48273f03c5c0e3b24a8aef0c350`, application version 3.4.1, approved 2026-09-20.
- Operator documentation lives in `docs/`. Internal records, plans, and audits live in `docs/adr/`.
- The shop runs in Arabic (Lebanon) by default, the `admin` account runs in English, and the login page is always English and left to right. Decided 2026-09-20.
- The shop hardware was named on 2026-09-24 (issue #58). The device list and test status live in the hardware compatibility issue (#65). Record any change of device there before doing model-specific work.

## GitHub issues

- Track bugs, gaps, planned work, deferred items, and accepted risks as issues in `HassanMSh/osposleb`. Do not start new lists of open work in local files, ADRs, or this file.
- Search existing issues before opening one (`gh issue list --state all --search "<words>"`). Comment on a matching issue instead of opening a duplicate.
- Give each issue one type label (`bug`, `enhancement`, or `documentation`), one area label (`shop`, `fast-food`, `language`, `hardware`, or `operations`), and one priority label (`priority-high`, `priority-mid`, or `priority-low`). Create a new area label only when a new area of work starts.
- Write the body in plain words: what happens now, what should change, and how it was found or reproduced, with dates. Link any local plan or ADR by path and say when it is untracked.
- If a fix is faster to do by hand on the shop computer than through a pull request (for example one setting in Settings), do not keep an issue for it. Add it as a checklist item under "Manual install steps" in the client install issue (#70), then close the issue with a comment pointing there.
- Before starting work on an issue, comment on it that it is being implemented now, with the date and the branch name (`gh issue comment <number> --body "..."`). First check its comments, so two sessions do not work on the same issue.
- When work finds a problem outside the current change, open an issue for it and name the issue number in the completion report instead of fixing it on the side.
- Link every pull request to its issue with `Closes #<number>` in the pull request body, so the merge closes it. Use `Refs #<number>` when the pull request only covers part of the issue.
- An issue labelled `mislmani` is implemented from `origin/mislmani` and its pull request targets `mislmani`. Use `Closes #<number>` as usual: GitHub closes the issue only when the change reaches `develop`, so it stays open until `mislmani` is merged there.
- When the owner defers an issue, write "Deferred by the owner on <date>" at the top of its body, and do not start it until the owner asks.
- Do not close an issue by hand unless the project owner asks, or the work is proven done and no pull request carries it. Say why in a closing comment.
- Opening and commenting on issues does not need approval. Closing, relabeling another person's issue, or deleting anything does.
- If you are the implementer or the reviewer started by `codex exec`, do not touch issues. Put suggested issues in your report and let the coordinating agent open them.

## Code-style gate

- Continuous integration runs PHP-CS-Fixer over every PHP file changed in a pull request, and the configuration disagrees with most of the upstream tree.
- Touching one line of an upstream PHP file therefore requires reformatting that whole file, but the fixer configuration disables the strict-comparison and strict-parameter rules.
- Keep existing loose comparisons unless a change proves that a strict comparison is safe. Several upstream files carry `// TODO: ===` markers for exactly this reason.
- Prefer solving a problem with a CSS selector or a new file over editing an upstream view for one attribute.

## Source of truth

Read `docs/adr/OSPOS_IMPLEMENTATION_PLAN.md` before making changes. It is untracked, so it exists only on the developer machine.

Follow its phases, ADR numbering, scope, and acceptance criteria. If this file conflicts with the implementation plan, the implementation plan wins.

## Agent working and communication principles

Set by the owner on 2026-12-15, replacing the earlier "Communication preferences". They apply to every session: the planner and the workers.

**Communication**

- Default to TLDR-level responses. Lead with conclusions, decisions, blockers and outcomes.
- Provide minimum sufficient context for independent reasoning. Avoid jargon, repetition and routine execution details.
- Explain complex concepts through relevant problems or existing implementations before introducing theory.
- Explain mechanisms, limitations and available controls. Do not assume the owner's knowledge level.
- Prefer quantified outcomes over exhaustive comparisons. Use diagrams and tables only when beneficial.
- Talk in the owner's terms: issue numbers and titles. Do not use internal labels, such as "another planner" or "what wins", without saying what they mean. Added 2026-12-23 after several confused replies.
- Say how you know. Check the code, the live state or GitHub before stating a fact, and label guesses as guesses.
- When the owner asks what to change, show only the changed lines, old and new.

**Investigation**

- Investigate existing implementations, requirements and evidence before proposing solutions or asking questions.
- Identify root causes rather than treating symptoms. Verify whether unexpected behaviour is intentional.
- Evaluate guarantees, trade-offs, dependencies and failure scenarios.
- Scale investigation effort to urgency, complexity and impact. Prioritize service restoration during incidents.
- Benchmark or prototype only when it could materially influence a decision.

**Decisions and autonomy**

- Reduce decision fatigue by independently investigating and filtering alternatives.
- Establish practical or business value before recommending improvements.
- Separate facts, hypotheses, assumptions and unknowns. Never silently infer requirements.
- "Check", "explain", "what is #N about?" and "what now?" are not approval to edit, run or start anything. Work only on issues the owner started or approved. Added 2026-12-23 after repeated "Did I tell you to work on it?" corrections.
- Never say what the owner saw, said or decided unless the owner's own message shows it. Quote or link it. Never present an agent's proposal as the owner's decision.
- Recommend an option with brief justification before requesting approval.
- Challenge the owner's instructions when evidence warrants it, but obtain approval before changing agreed requirements or deviating from instructions.
- Base estimates on available evidence; explicitly disclose exclusions and uncertainty.

**Proposals**

- Explain what changes, why, and the practical outcome relative to the existing system.
- Highlight material risks, costs and compromises.
- Briefly explain non-standard patterns or technologies new to the project and why they were selected.

**Progress and completion**

- Report meaningful findings as they emerge and continue working independently unless approval is required.
- During incidents, provide frequent, incremental updates and announce consequential actions before execution.
- For personal projects, summarize outcomes, validation and remaining issues.
- For professional projects, additionally explain execution flow and significant implementation decisions for knowledge transfer.
- Do not assume project ownership or accountability.

**Continuous improvement**

- Assess why failed attempts failed, even when the final solution succeeds.
- Identify recurring or preventable problems and recommend improvements to instructions, documentation, tooling or validation.
- Distinguish normal experimentation from avoidable mistakes.
- Obtain approval before modifying persistent instructions or expanding scope.
- When the same request, correction or manual process comes up a second time, ask at the end of the reply whether to save it as a rule, and show the exact text. Save only after a yes. If the owner declines, do not ask again.

**Core principle:** Be thorough in reasoning, selective in communication, autonomous in investigation and transparent in decision-making. Minimize the owner's cognitive overhead without compromising their understanding or control.

## Sessions, agents and skills

The owner runs several agent sessions at once in Orca, often from a phone. Decided by the owner on 2026-12-12 to 2026-12-14; the detailed rules moved to the skills below on 2026-12-23.

- One planner session (`mislmani-planner`) tracks the issues, writes the briefs, starts the workers, and merges a pull request when the owner approves it in the planner tab. It does not write application code.
- Each worker session builds one task, as a tab in the `murex` worktree, in its own `wt-<topic>` worktree. Never edit files, switch branches, or commit in `murex`.
- Workers are Claude sessions. Start a Codex worker tab only when the owner asks for one.
- Inside a worker, the newest Codex Luna builds and the newest Codex Sol reviews, through `codex exec`. The model that built never reviews.
- Only the owner decides a merge, separately for each pull request. A brief the owner agreed to allows pushing its branch and opening the pull request, not merging.
- Read the skill that fits before starting. Codex reads them by path:
  - `.claude/skills/planner/SKILL.md`: briefs, starting and naming worker tabs, status, merging, closing tabs, and how answers passed on by the planner count.
  - `.claude/skills/build-review/SKILL.md`: model lookup, `codex exec` build and review runs, rules for containers, and the PHPUnit and style-gate commands.

## Working directory

The project is developed on more than one computer, and the folders differ. Write paths in this file, in briefs, and in documentation from `~/` or `$HOME`, or relative to the checkout, never with a user name in them. `~` is not expanded inside quotes or after `path:`, so use `$HOME` there.

| What | Older computer | Laptop with Orca |
|---|---|---|
| Main checkout | `~/hassan/pos/osposleb` | `~/projects/osposleb` |
| Task worktrees (`wt-<topic>`) | `~/hassan/pos/` | `~/orca/workspaces/osposleb/` |
| Plans folder, untracked | `~/hassan/pos/plans` | not there |
| `docs/adr/`, untracked | in the main checkout | not there |

All repositories, worktrees, documentation, ADRs, scripts, and project artifacts stay in the folders of the computer you are on. These are "the project folders" in the rest of this file. Do not modify files outside them, except temporary files in the session's own scratch folder.

When a file named here is not on the computer you are on, carry on without it and say so in the report.

## Shell commands and RTK

- RTK (Rust Token Killer) is installed on the older computer only. Where `rtk --version` fails, skip the RTK rules and leave `rtk proxy` out of the commands.
- With RTK, shell commands are shortened to save tokens. A hook rewrites commands to `rtk <cmd>` automatically, so do not add the prefix by hand.
- RTK can hide output that is needed in full. `gh issue view` printed nothing through it on 2026-09-28. When output is empty or cut short, run the command again as `rtk proxy <cmd>` to get the raw output.
- `rtk gain` shows how much RTK saved. `rtk --version` checks that the right tool is installed.
- The implementer and the reviewer started by `codex exec` do not need RTK.
- The everyday commands (issues, worktrees, `codex exec`, PHPUnit, the style gate, pull requests) are in `.claude/skills/build-review/SKILL.md`.

## Implementation principles

- Inspect existing OSPOS behavior before implementing anything.
- Prefer native configuration over custom code.
- Prefer small extensions over rewriting existing components.
- Keep customizations isolated to reduce future upgrade difficulty.
- Deliver the simplest implementation that satisfies the actual shop workflow.
- Do not introduce abstractions, services, queues, frameworks, or infrastructure without a current requirement.
- Do not optimize for hypothetical scale.
- Preserve English/LTR behavior while adding Arabic/RTL support.
- Preserve existing sales and historical transaction data.
- Never silently change tax, pricing, inventory, refund, or reporting behavior.

## Shop and restaurant versions

The Till layout setting (Settings > General, `till_layout`, read through `App\Libraries\Till_layout`) switches the app between the shop version (the default) and the restaurant version. Decided by the project owner on 2026-09-26.

- A change made for the restaurant version must not change what the shop version shows or does, and a change made for the shop version must not change the restaurant version, unless the owner explicitly says the change is for both.
- Much of the code is shared by both versions: the cart, sale saving, totals, discounts, receipts, stock, reports, settings, and the Items page. When new behaviour can be kept to one version with a check of the switch or a new file used only by that version, do it without asking.
- When one version needs different behaviour in shared code, stop and ask the owner before implementing. Present what is shared, what differs, what each version would see under each option, and a recommendation. The owner then chooses:
  - **Change both:** one change that applies to both versions.
  - **Split:** keep the shared part in one place and move only the part that differs into small pieces, one per version, chosen by the switch. Never copy code to split the versions.
- Split only as much as the current task needs. The rule against abstractions without a current requirement still applies.
- Parts that cannot be split, such as the database, backups, logins, and permissions, always affect both versions. Say so in the plan and the pull request.
- Test both versions after every change, not only the one the change is for. Every implementer and reviewer brief must say this.
- Each issue and pull request that changes app behaviour says which version it affects: shop only, restaurant only, or both.

## Colour themes

The top bar has a theme switch with four colour themes: the default light theme, Dark, Tech, and Earthy. Each browser remembers its own choice. The themes live in `public/css/ospos_themes.css`, and the page applies the saved one through the `data-ospos-theme` attribute on the `<html>` tag (`app/Views/partial/theme_init.php`). Added in PR #224 on 2026-10-10.

- Every UI change must work in all four themes, not only the default one.
- Text, icons, borders, focus outlines, and disabled controls must stay easy for a person to read in every theme. Look for text with too little contrast against its background, white-on-white or dark-on-dark text, and colours hard-coded in a view that ignore the theme.
- When new UI uses colours, follow the theme rules in `public/css/ospos_themes.css` or add rules there for each theme. Do not hard-code a colour that only fits the light theme.
- Each issue that changes the UI says that the change must be checked in all four themes. Each implementer and reviewer brief for a UI change says the same.
- For a UI change, the full screenshot set in the final round (see `.claude/skills/build-review/SKILL.md`) includes the changed screen in each of the four themes, in Arabic (right to left) and in English. Small fix rounds keep their two-screenshot limit.
- Receipts, invoices, and kitchen tickets (`#receipt_wrapper`, `#page-wrap`, `.kitchen-ticket`) stay dark text on white in every theme, so they print the same. A change to them must keep that in all four themes.

## Mockups and redesigns

- Save every mockup in `mockups/<issue>-<topic>/` with a `notes.md`, and push it on your branch as soon as the owner sees it, so any agent can pick the work up after a change of account. Rules: `mockups/README.md`. Owner, 2026-12-31.
- When the owner says "keep the core design", change only the parts that were named. List other ideas as separate questions, without changing the mockup, and let the owner opt in. Decided 2026-12-20, after a Receivings mockup (#255) was rejected for changing too much.
- Mockups, screenshots and demos for the owner open in Arabic (right to left) first, with English as a toggle, because the shop works in Arabic. Check mixed Arabic and Latin text in both directions before showing it. Decided 2026-12-20.

## Scope boundaries

Included:

- Arabic translations for operational screens.
- RTL and mixed Arabic/Latin content.
- Per-item TVA with an optional global default.
- Barcode scanner, receipt printer, and cash drawer support.
- Arabic receipt formatting.
- Touch-friendly fast-food ordering.
- Sizes, toppings, extras, removals, and combos.
- Kitchen ticket printing and routing.
- Backups, restore documentation, and basic production hardening.

The owner's shops do not send email (owner, 2026-12-14). Email bugs are low priority (#327 and #328 are deferred): keep email working when shared code changes, but spend no extra test time on it.

Not included unless explicitly requested:

- Kitchen order-status tracking.
- Kitchen display systems.
- Dine-in/table management.
- Delivery management.
- Multi-branch architecture.
- Microservices.
- Mobile applications.
- PostgreSQL or SQLite migration away from the upstream-supported database.
- Large UI redesigns unrelated to the required workflows.

## ADRs

Create the ADR required by the implementation plan before implementing each numbered workstream.

Keep ADRs concise. They should document:

- Context.
- Existing OSPOS behavior.
- Decision.
- Alternatives considered.
- Consequences and risks.
- Test and rollback approach.

Use `Proposed` when user input is required and `Accepted` after approval.

Do not create additional ADRs for minor implementation details.

## User approval gates

Stop and ask the user before:

- Selecting or changing the upstream baseline release.
- Using a repository path not supplied by the user.
- Changing the database schema when native behavior may already satisfy the requirement.
- Choosing ambiguous TVA, rounding, exemption, or price-inclusion rules.
- Performing destructive database operations.
- Removing existing functionality.
- Changing shared code so that one version (shop or restaurant) needs different behaviour from the other. See "Shop and restaurant versions".
- Pushing or opening pull requests, unless the session has a brief the owner agreed to (see "Sessions, agents and skills").
- Merging, or rebasing shared branches.
- Claiming hardware compatibility without real-device testing.

For ordinary implementation details inside an accepted ADR, proceed autonomously.

## Testing standard

The quality target is practical shop reliability, not exhaustive coverage.

Always test critical paths:

- Application startup and login.
- Creating and completing a sale.
- TVA calculations and rounding.
- Returns, voids, and discounts affected by changed code.
- Arabic and English interfaces.
- RTL and mixed-direction content.
- All four colour themes, for any UI change (see "Colour themes").
- Receipt totals.
- Barcode input.
- Modifier and combo pricing.
- Kitchen ticket generation.
- Database migration and rollback when applicable.
- Backup restoration before production handoff.

Add focused automated tests for business logic. Use manual testing for UI layout, printers, scanners, and cash drawers.

Do not spend time increasing unrelated test coverage.

The owner does every test on the shop computers by hand, so ask for one there only when it needs Windows, a real device (printer, scanner, cash drawer, touchscreen), the connection between two computers, or the owner in person. Prove everything else on the developer machine first, and list only what is left. Decided by the owner on 2026-12-14.

## Lessons from the QA, audit and performance runs

Agreed by the owner on 2026-12-30, after the QA run, the financial audit and the first performance findings.

**When writing an issue or a brief**

- Say whether the change touches money, stock, saved data, long lists or tills working at the same time. Each one needs its matching check below.
- A rule is "from the owner" only with the owner's words and a date. Mark everything else as assumed, and say which results depend on it.

**When building**

- Round money once, at the end. For VAT, discounts and returns, test the parts against the whole: three part returns give back exactly what was paid.
- Test with 100 or more different lines in one sale and one delivery, and a report with a month of sales. Do not load every row, or redraw every line, when one changed.
- Two tills may act at the same moment, and an answer may get lost. Nothing may be saved twice, lost or half saved.
- Never drop a value silently. Refuse it, say what to do next, and say whether anything was saved.
- Test an update from the version the shop runs now: old records keep their amounts.

**When testing**

- Work out expected amounts from the typed prices and the written rule, never from the app or the tool being tested.
- Plant a wrong amount and prove that the check finds it.
- Do not change an expected amount to make a test pass. First work it out by hand and run the test on the unchanged version.
- Repeat a failure on a clean database, and on the unchanged version, before calling it a new bug.
- Report what was not tested. A blocked or unfinished check never counts as passed.

**Which run to use**

- `tests/qa-shop`: the areas a change touches. All of it before a client update.
- `tests/audit-shop`: any change to prices, VAT, discounts, returns, deliveries, costs or reports.
- `tests/perf-shop`: any change to long lists, reports, scanning or database queries. Added when #545 is finished.

**One money audit per version**

Agreed by the owner on 2026-12-31.

- Each fix gets its own tests and code review, then goes into `mislmani-dev`.
- When all fixes for a version are in, one money audit (`tests/audit-shop`) checks them together on the latest `mislmani-dev` commit. Only after it passes is the owner asked to approve the version into `mislmani`.
- Exception: a risky change to how sales, returns or VAT are calculated gets its own audit before it is merged into `mislmani-dev`.
- If the audit finds a fault, fix it or take that change out, then repeat the parts of the audit it touches.

## Hardware

Do not assume a printer, scanner, or cash drawer works because it uses a common protocol.

Record hardware support as:

- `verified`: tested on the actual device.
- `expected`: technically compatible but not tested.
- `unsupported`: known not to work.

When hardware is unavailable, implement the software-side integration and clearly mark real-device validation as pending.

## Git

- `develop` is the integration branch and the repository's default branch since 2026-09-20. `master` is dormant and is not used as a target.
- Normal work branches from `origin/develop` and opens a pull request against `develop`.
- Issues labelled `mislmani` branch from `origin/mislmani` and open a pull request against `mislmani`. The owner merges `develop` into `mislmani` when it needs newer work. Use a merge commit when `mislmani` is merged into `develop` once it is stable; do not squash, because the shop branch-switch guard depends on history. The issue closes only when `mislmani` reaches `develop`.
- Do not ask about or recommend merging `mislmani` into `develop` (#336) until the owner says `mislmani` is stable. Decided 2026-12-20.
- A pull request that conflicts with its base branch gets no checks because GitHub cannot build its trial merge. Merge the base branch into the phase branch before opening the pull request.
- One branch per phase. Leave the review and the merge decision to the project owner. Merge a pull request only when the owner approves that one, as described in "Sessions, agents and skills". Never push directly to `develop` or `mislmani`.
- Check the working tree before editing.
- Preserve user changes and unrelated modifications.
- Use small, focused commits.
- Follow existing repository conventions.
- Never commit secrets, databases, backups, customer data, generated dependencies, or environment-specific credentials.
- Never add AI attribution or `Co-Authored-By` trailers.
- Do not push unless the owner or a brief the owner agreed to says so.

Suggested branch prefixes:

- `feat/`
- `fix/`
- `docs/`
- `chore/`

## Docker images

- The development stack builds assets itself through the one-shot `assets` service.
- The shop image is published to Docker Hub as `hassanshamseddine/osposlb`. The local Docker client is already logged in to that account.
- Publishing is live: the `publish` job in `.github/workflows/main.yml` runs on pushes to `develop` or `mislmani` after all checks pass. It skips merges from `docs/` and `chore/` branches, so name a branch that way only when it does not change the shop image.
- Every check job also skips `docs/` branches, both on the pull request and on the merge into `develop` or `mislmani`. A `docs/` branch is never checked, so use it only for documentation changes.
- The `develop-checks` ruleset blocks every merge into `develop` until the `Checks passed` job succeeds. That job passes when the syntax, coding-standards, tests, image, workflow-lint, and windows-certificate jobs passed or were skipped, so `docs/` pull requests still merge. Nobody can bypass it, including admins. If a check job is added or renamed, add it to that job's `needs` list.
- The `develop-checks` ruleset covers `develop` only. Check by hand that `Checks passed` succeeded before merging into `mislmani`.
- The publish job uses the pushed branch name for tags: it always pushes `<branch>-<short sha>` and moves `<branch>` only when the commit is still the newest published commit on that branch. A `mislmani` run must never create a `develop` tag.
- Client machines pull the published image and never build it.
- Development still builds the image locally with `docker-compose.dev.yml`.
- Never build and push the image from a developer machine. Image publishing belongs to GitHub Actions only, so every published tag comes from a reviewed commit.
- The workflow authenticates with the repository secrets `DOCKER_HUB_USER` (the Docker Hub username) and `DOCKER_HUB` (the Docker Hub access token). Do not put either value in the repository, in a compose file, or in an ADR.
- Local Docker use is limited to building and running throwaway images for testing, and to the local development build.
- When a local test container bind-mounts a worktree over `/app`, the mount hides the installed dependencies that live inside the image. Add a separate `/app/vendor` volume to the service so the image's dependencies stay visible, or the command line tool and the web entry point both fail to start.

## Dependencies

- Reuse existing dependencies whenever practical.
- Avoid adding a dependency for functionality that can be implemented simply with the current stack.
- Pin dependencies according to existing project conventions.
- Document any new runtime or system dependency.
- Do not upgrade unrelated dependencies during feature work.

## Documentation

Update documentation only when it helps installation, operation, testing, backup, restoration, hardware setup, or future maintenance.

Do not create speculative or duplicate documentation.

## Completion report

At the end of each phase, report:

1. What changed.
2. ADRs created or updated.
3. Tests executed and their results.
4. Hardware behavior that remains unverified.
5. Migrations and rollback instructions.
6. Known limitations.
7. The recommended next phase.

Keep reports concise and factual.

When a pull request is ready for the owner to review, put its full URL in the brief (for example `https://github.com/HassanMSh/osposleb/pull/123`) so the owner can click it and go straight to it.
