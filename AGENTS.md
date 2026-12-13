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

## Agent roles

- Hand implementation work to `gpt-6-luna`, run through the Codex command line: `codex exec -m gpt-6-luna -c model_reasoning_effort="xhigh"`.
- Hand review work to `gpt-6-sol`: `codex exec -m gpt-6-sol -c model_reasoning_effort="high"`.
- Pass `-m` and the reasoning effort every time. The local Codex default is `gpt-6-luna` at medium effort, so leaving them out silently runs the wrong model or a weaker setting.
- Close standard input (`< /dev/null`) or `codex exec` waits forever.
- Do not rewrite older reports that name the 5.6 models. They record what actually ran at the time.
- Forbid `ps`, `pgrep`, `pkill`, `kill` and `top` in every delegated prompt, because the implementation agent can match and kill its own process.
- The coordinating agent keeps audit, decision records, review, Git and GitHub operations, and is responsible for checking whatever the implementation agent returns before it is committed.
- Name the model that actually ran the work in the phase completion report. Do not record an intended model as if it had been used.
- The rules above are for the coordinating agent only. If you are `gpt-6-luna` or `gpt-6-sol` and were started by `codex exec`, you are the worker, not the coordinator.
- If you are `gpt-6-luna`, you are the implementer. Do the work yourself in this run. Do not start `codex exec`, another Codex session, or any sub-agent, and do not hand the task on to another model.
- If you are `gpt-6-sol`, you are the reviewer. Review the work yourself in this run and do not edit files. Do not start `codex exec`, another Codex session, or any sub-agent, and do not run your own review rounds.
- One run is one round. The implementer and the reviewer each finish their run with a report and stop. The coordinating agent decides whether another round is needed and starts it.
- Match the checks in each brief to the size of the change. A small fix round runs only the affected test files, the style gate on the changed PHP files, and at most two screenshots (Arabic desktop and phone) when the screen changed. Run the full PHPUnit suite (no database, clean database, seeded database) and the full screenshot set once, in the final round before the pull request is opened or updated. Do a fix of a few lines directly instead of starting a new implementer round. Decided by the owner on 2026-10-10, after small fix rounds took 15 to 45 minutes each.

### Containers for the implementer

- `gpt-6-luna` may start Docker containers to run tests, a throwaway app stack, or browser QA, but only from inside the Codex sandbox.
- Start it with `-s workspace-write -c sandbox_workspace_write.network_access=true --add-dir /home/dev-hassanshd/hassan/pos/plans`. Files outside the worktree and the added folders stay read-only, and the network setting is what lets the Docker command reach the Docker service.
- Never start the implementer with `danger-full-access` or `--dangerously-bypass-approvals-and-sandbox`.
- The Docker service runs as root, so the sandbox does not limit what a container mounts. The rules below are therefore part of every implementer brief.
- Use one throwaway Compose project per task, named after the issue (for example `ospos143`), with its own network, its own volumes, and its own host port bound to `127.0.0.1`.
- Mount only the task worktree read-write. Mount anything else read-only, such as `vendor` from the main checkout.
- Never mount `/`, the home folder, `/var/run/docker.sock`, or any path outside `/home/dev-hassanshd/hassan/pos`.
- Never run privileged containers or containers with host networking.
- Never stop, remove, or change containers, volumes, or networks the implementer did not create in this run, including the development stack (`ospos_dev`, `mysql`, port 18090) and other throwaway projects.
- Never run `docker push`, `docker login`, `docker logout`, or `docker system prune`, and never tag an image as `hassanshamseddine/*`.
- Remove the throwaway project with its volumes (`docker compose down -v`) before finishing, and say in the report that it was removed.
- The reviewer (`gpt-6-sol`) still runs with `-s read-only` and never starts containers.

## Working directory

All repositories, documentation, ADRs, scripts, and project artifacts must remain under:

`/home/dev-hassanshd/hassan/pos`

Do not modify files outside this directory.

## Shell commands and RTK

- Shell commands on the developer machine run through RTK (Rust Token Killer), which shortens command output to save tokens. A hook rewrites commands to `rtk <cmd>` automatically, so do not add the prefix by hand.
- RTK can hide output that is needed in full. `gh issue view` printed nothing through it on 2026-09-28. When output is empty or cut short, run the command again as `rtk proxy <cmd>` to get the raw output.
- `rtk gain` shows how much RTK saved. `rtk --version` checks that the right tool is installed.
- The implementer and the reviewer started by `codex exec` do not need RTK.

Commands used in almost every session, from `/home/dev-hassanshd/hassan/pos/osposleb`:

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
git fetch origin && git worktree add -b feat/<topic> ../wt-<topic> origin/develop

# For an issue labelled mislmani, branch from the latest mislmani
git fetch origin && git worktree add -b feat/<topic> ../wt-<topic> origin/mislmani

# Implementer and reviewer runs (see "Agent roles"); stdin must be closed
codex exec -m gpt-6-luna -c model_reasoning_effort="xhigh" -s workspace-write -c sandbox_workspace_write.network_access=true --add-dir /home/dev-hassanshd/hassan/pos/plans -C <worktree> "<prompt>" < /dev/null
codex exec -m gpt-6-sol -c model_reasoning_effort="high" -s read-only -C <worktree> "<prompt>" < /dev/null

# PHPUnit and the style gate from a worktree (no PHP on the host).
# The public and header_assets mounts must come from a checkout whose assets were built,
# or AssetIntegrityTest fails for setup reasons only.
docker run --rm -v "$PWD":/app \
  -v /home/dev-hassanshd/hassan/pos/osposleb/vendor:/app/vendor:ro \
  -v /home/dev-hassanshd/hassan/pos/osposleb/public:/app/public:ro \
  -v /home/dev-hassanshd/hassan/pos/osposleb/app/Views/partial/header_assets.php:/app/app/Views/partial/header_assets.php:ro \
  -w /app --user "$(id -u):$(id -g)" --entrypoint sh osposleb-ospos \
  -c 'vendor/bin/phpunit --no-coverage --colors=never'
# Style gate: same docker run with -e PHP_CS_FIXER_IGNORE_ENV=1 and
#   vendor/bin/php-cs-fixer fix <files> --dry-run --config=.php-cs-fixer.no-header.php --using-cache=no

# Normal pull request against develop, after merging develop into the branch
git merge origin/develop && git push -u origin <branch>
gh pr create --base develop --head <branch> --title "<title>" --body-file <file>

# Pull request for a mislmani issue, after merging mislmani into the branch
git merge origin/mislmani && git push -u origin <branch>
gh pr create --base mislmani --head <branch> --title "<title>" --body-file <file>
```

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
- For a UI change, the full screenshot set in the final round (see "Agent roles") includes the changed screen in each of the four themes, in Arabic (right to left) and in English. Small fix rounds keep their two-screenshot limit.
- Receipts, invoices, and kitchen tickets (`#receipt_wrapper`, `#page-wrap`, `.kitchen-ticket`) stay dark text on white in every theme, so they print the same. A change to them must keep that in all four themes.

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
- Pushing, merging, rebasing shared branches, or opening pull requests.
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
- A pull request that conflicts with its base branch gets no checks because GitHub cannot build its trial merge. Merge the base branch into the phase branch before opening the pull request.
- One branch per phase. Leave the review and the merge to the project owner. Never merge a pull request. Never push directly to `develop` or `mislmani`.
- Check the working tree before editing.
- Preserve user changes and unrelated modifications.
- Use small, focused commits.
- Follow existing repository conventions.
- Never commit secrets, databases, backups, customer data, generated dependencies, or environment-specific credentials.
- Never add AI attribution or `Co-Authored-By` trailers.
- Do not push unless explicitly requested.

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
