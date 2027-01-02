# Shop operations runbook

Run `./shop` from Git Bash in the repository folder.

The client folder is always `C:/OSPOS/Client` on Windows, even if the shell has another `OSPOS_DATA_DIR` value, and defaults to `$HOME/ospos-client` on Linux.

Shop commands and standalone backup and restore launchers share a lock in the client folder, so they cannot overlap.

The lock records its process ID, host, command, start time, and age for `./shop status`.

Client backups refuse to run or apply retention while `restore.unfinished` or `rollback.unfinished` exists.

If a command says another shop command or backup is running, check its owner with `./shop status`.

After a forced shutdown, inspect the owner with `./shop status` and use `./shop unlock` only after checking that no shop command or backup is running.

`./shop unlock` shows the owner details again and requires the exact phrase `UNLOCK SHOP LOCK`; `--yes` does not skip this prompt.

The backup log records a failed result, lock age, and unlock advice when a scheduled backup cannot get the lock.

The first install takes this lock before setup begins; setup accepts only that lock as a pre-existing entry, then creates the client files.

The exported `OSPOS_IMAGE_TAG` set by `./shop` takes priority over a value in `ospos.conf`.

## Item prices and pound amounts

Enter item cost and retail prices in Lebanese pounds (LL) on the item form.

The item form saves a stock quantity only if you changed it, so sales made while the form was open are kept.

If you changed it and the item was also sold meanwhile, your difference is applied: the form showed 10, you typed 15, 2 were sold, and the stock becomes 13.

A CSV import is different: it sets the stock and cost to the numbers in the file, so do not import an older file while the registers are selling.

Cost and retail prices both show rounded to the nearest 1,000 LL, with 500 LL and above rounding up.

The Items list shows those same rounded LBP cost and retail prices.

The database stores prices in dollars with two decimal places, and the current Settings rate controls the LBP values shown on item forms, the Items list, the till, and new receipts.

Saving an item without changing its displayed prices keeps its stored dollar prices unchanged.

On the till, each customer-paid unit is rounded to the nearest 1,000 LL after discount and VAT, then multiplied by its quantity; the LBP sale total is the sum of those rounded lines.

The change helper and receipt pound total use that same LBP sale total, while receipt lines and payment entry stay in dollars. The shop change helper only estimates change from the customer's cash; completing a sale saves the exact amount due, so overpayment is not stored or shown as receipt change. The helper calculates dollar and pound change from the LBP sale total, so the two figures are worth the same apart from rounding; 100 pieces at $1.00 and a rate of 89,500 with $110 in the helper show $9.44 change there. The helper rounds pound change to the nearest 1,000 LL, with 500 LL rounded up, because the shop gives no smaller notes; helper values do not change saved payments or totals. The typed cash stays when a line is removed or a whole-sale discount is applied, and is empty for the next sale.

The amount-due line below the dollar amount due is rounded to a whole pound and shows zero when the sale is fully paid.

Rule R can make a displayed retail price differ from the exact dollar price times the rate by up to 500 LL per unit.

Storing a typed pound price in cents can add up to 450 LL of difference at a 90,000 rate.

Retail prices typed outside whole thousands show rounded to the nearest 1,000 LL, so 2,500 LL shows as 3,000 LL.

A cost of 100,000 LL at a 90,000 rate stores as $1.11 and reopens at 99,900 LL because the database keeps cents.

At 90,000 LL per dollar, a $4.22 report total is 379,800 LL while rounded item lines can collect 380,000 LL, so the pound cash drawer may differ from the dollar total times the rate.

Each completed sale and return also saves the LBP sale total the till showed and the rate used, and returns save a negative total.

The "Total (LBP)" column and footer of the Sales Summary report add up those saved sale totals, so they match what the till charged even after the rate changes.

Use that figure as the expected pound total at closing, and still count the drawer and check the recorded payments separately.

The "Total (LBP)" cell stays blank for a day that includes a sale completed before this total was saved, and the footer stays blank when any such sale is in the selected dates.

The Detailed Transactions report also has a "Total (LBP)" column with each sale's saved total, blank for older sales, and a footer that follows the same rule.

The Taxes and Sales Taxes reports follow the chosen sale type and stock location. When a receipt has items from several locations, Sales Taxes shows each location its own part, and the parts add up to the VAT on the receipt. In Taxes, Returns is the combined figure minus Sales, so it can be 1 cent away from the VAT on the return receipts.

Held sales, quotes, and work orders save no LBP total until they are completed.

A reprinted or emailed receipt shows the saved LBP total and the rate used at the sale, not today's rate; receipts of older sales still use the current rate.

## Sales Dashboard

The Reports screen opens with the Sales Dashboard (لوحة المبيعات in Arabic), followed by the report links under the Reports (التقارير) heading. The Sales Dashboard shows sales today, sales this week, sales this month, and drawer cash today.

Each sales tile uses the Summary Sales report, including completed returns and saved LBP totals.

Today starts at midnight, this week starts Monday at midnight, and this month starts on the first day of the month.

Drawer cash today is cash sale payments minus Cash receivings (including VAT) minus Cash expenses, with no opening drawer amount. External receivings and expenses still count in purchases, expenses, and net, but do not change drawer cash.

The drawer tile lists the three parts so you can check the result, and the cash of each account is listed below the tiles.

Daily Sales on the till shows the signed-in cashier's own completed sales and totals for today. Show sales under Reports defaults to all users; choose one cashier to see that person's sales and drawer figures, or change the date buttons and range to change the period. The table pages through the period, and its search and totals cover all matching sales. Tap a row to open its receipt; **Print a copy** records a reprint. The top Print button prints the checked receipts, or the period summary when no receipts are checked. Item profit and drawer figures still require Receiving Reports access. For one cashier, purchases, expenses, and net are hidden.

Each sales tile compares its total with the same time yesterday, the same weekday and time last week, or the same day and time last month.

The last-month comparison stops at that month's last day when it has fewer days. Each tile shows one comparison line: Better or Worse with the absolute difference in store currency, or Same when the difference rounds to zero in that currency.

Better uses a green up arrow, and Worse uses a red down arrow. Earlier totals of zero or less follow the same comparison rule.

Best sales shows the highest all-time day, Monday-to-Sunday week, and month, with returns subtracted and the saved LBP total.

The current incomplete day, week, or month can be the best period, and a tie uses the earliest period.

If there are no completed sales, each best sales tile says no sales yet.

## Accounts and cash per account

Give each cashier their own account, because the drawer cash is counted per account.

An account can be open on one PC at a time.

If you log in with an account that is open elsewhere, the app asks "This account is open on another PC. Continue here?".

Continue signs the other PC out, and a sale that was not finished there is lost, so finish or hold it first.

Cancel leaves the other PC as it was.

A PC that was signed out goes back to the login page with a message at its next action.

Log out at the end of a shift, so nobody is asked at the next login.

A till signs out by itself after 10 minutes without a click, tap, key press or scan. Change the minutes in Settings > General ("Sign out after (minutes) without use"); the limit is the same for every account, admin included. Background saves do not count as use.

Closing OSPOS Till or the browser, or restarting the PC, also signs out. A sale, return or receiving that was not finished stays on that PC. Whoever signs in next there continues it, and it is saved under that person. Logout ends it.

An account signed out this way, or left on a PC that was switched off, no longer counts as open after the same minutes plus one.

After a crash or a power cut within those minutes the app may ask too; choose Continue.

The Sales Dashboard and the printed daily sales show today's cash for each account, for the people who can see the drawer cash.

An account with no cash sale, receiving or expense today is not listed.

The cash counts for the account saved on the sale, receiving or expense, not for the register.

If two cashiers use the same drawer in one day, add their two figures to get the cash of that drawer.

All accounts together add up to the drawer cash of the whole shop.

## Held sales on several registers

A held sale can be opened on two registers at once. The first register to finish it, cancel it, or change it and hold it again wins.

If the other register tries to finish after the sale was finished or cancelled, nothing is saved or printed. Its cart stays open. Write down any items you added, then press **Cancel** to clear the cart.

If the sale was changed and held again, it stays in the Suspended list. Write down any items you added, press **Cancel** to clear the cart, then open the sale again from that list.

Pressing **Cancel** there clears only that register's cart. The sale that was finished, cancelled or changed on the first register stays as it is.

If the Suspended list was left open and you pick a sale that has since ended, the app says it is no longer held and opens nothing.

## Start the shop

```bash
./shop start
```

Start does not pull new code or an image.

The web page is available on the shop computer at `http://localhost/` or at the configured port.

## Stop the shop

To close the shop for the night, so that it comes back with the PC:

```bash
./shop close
```

- It waits for a running backup, stops the app, then the database, and checks that the database ended cleanly.
- The containers and data stay, so the shop comes back when Docker starts.
- If an update is unfinished, finish it before running `./shop start`; `./shop status` shows how.
- `close` has not been tested on Windows with Docker Desktop yet.

To keep the shop stopped until `./shop start`:

```bash
./shop stop
```

Stop brings the containers down without removing the database volume.

Never remove volumes when stopping the shop.

### Shutdown from the staff account

The shop account owns `OSPOS close shop`, which closes the shop and schedules Windows shutdown in 60 seconds, and `OSPOS open shop`, which cancels a pending shutdown and starts the shop.
On Windows, the ordered shutdown is recorded in `shop-shutdown-pending` under the protected client folder; `C:\ProgramData\OSPOS\shop-progress.json` is display-only.
If the progress display cannot be written, closing the shop and scheduling shutdown still continue.
On Windows, starting, restoring, updating, or rolling back cancels a recent recorded countdown before starting containers.
Staff can start either task, but cannot edit, disable, or delete it, and cannot write to the progress folder.
Windows uses the same permission to start and stop a task, so staff can stop a running task; the PC then stays on and the data is safe, although that person could also press the power button.
Sign in to the shop Windows account and run `./shop shop-tasks` to register the tasks, or `./shop shop-tasks --remove` to remove them.
Run `./shop shop-tasks` right after restarting the PC and before staff sign in, so that no staff program still holds the folders open.
`./shop shop-tasks` also closes `C:\OSPOS`, the folder above the client folder, so that staff can look at it but cannot rename or replace it.
The tasks report `closing`, `closed`, `refused`, `failed`, `starting`, or `open` with a Unix time in `C:\ProgramData\OSPOS\shop-progress.json`.
The close and open command output overwrites `C:\OSPOS\Client\shop-task.log` each time.
- The red **Shut down the shop** button appears in OSPOS Till on the shop PC only after `./shop shop-tasks` has registered both tasks.
- Staff see which other employees are still signed in before confirming the shutdown.
- After confirmation, OSPOS Till shows the close result and says whether Windows will turn off the PC in 60 seconds.
- After a successful close, staff can choose **Open the shop** without signing in again.
- Register PCs using the shop's HTTPS address do not show the button.
**Do not set this up on a client before the owner has completed the Windows test.**

## Check shop health

```bash
./shop check
./shop status
```

Open the local shop page in Google Chrome and sign in.

On Windows, `./shop check` also reports secrets-folder access, USB backup-folder availability, container restart policies, and Docker Desktop startup warnings.

On every platform, `./shop status` shows the next hourly backup time in Beirut. On Windows it also shows whether the hourly task exists, its next run, and its last result. It warns if the old daily task remains or the hourly task is missing.

`./shop status` also says whether the shop is open to the network. To open it for other PCs, or to create the certificate with `./shop certificate`, follow [Set up a shop with several registers](multi-register-setup.md).

## One-minute weekly backup check

Run `./shop backups` and check the last line from `./shop status`.

`./shop status` shows the newest saved archive as "Last backup". When the latest hourly run did not save one, it also shows that run as "Last run": a run skipped outside opening hours (`outside_opening_hours`) or while another shop command held the lock (`shop_lock_held`) is normal; a failed run also prints a warning.

`./shop status` and `./shop check` also warn when backups have stopped: "no backup saved since …" appears once two scheduled hourly runs in a row saved nothing, 30 minutes after the second missed hour. Closed hours (outside `OSPOS_BACKUP_FIRST_HOUR` to `OSPOS_BACKUP_LAST_HOUR`) never count, so a backup saved at 23:00 warns only at 09:30 the next morning. When the newest backup is recent, `./shop check` prints "ok: last backup saved …". Check that Docker Desktop is running and the hourly task exists (`./shop schedule-backup`), then run `./shop backup`.

The same warning shows to the `admin` account at the top of the home page: "No backup saved since …. Call support." Each backup tells the app its time, so the warning clears within a minute of the next saved backup. After `./shop restore` the home page shows no warning until the next backup, because the restored database holds older backup times; run `./shop backup` after a restore so the warning works again at once.

Set `OSPOS_BACKUP_FIRST_HOUR` to the hour the server PC is really on. With the default 8, a PC switched on at 09:45 shows the warning until its 10:00 backup. A change of the opening hours reaches the home page after the next backup; `./shop status` uses the new hours at once.

The backup log is in the folder set by `OSPOS_BACKUP_DESTINATION` in `ospos.conf`, normally `<client>/backups/backup.log`.

Check that `backup.log` has successful `result=ok` lines for the hours in which the shop was open.

Check the `copy` value when a USB copy is configured.

`./shop backup` prints the copy result and warns when a configured USB copy did not succeed.

The log time and archive names use UTC.

Beirut is UTC+2 in winter and UTC+3 in summer.

See [backup and restore](backup-and-restore.md) for backup checks and restore steps.

## Restore a backup

Stop sales before restoring because restore replaces the selected database and uploads folder.

Check the archive and target before confirming the restore.

```bash
./shop restore ARCHIVE=ospos-backup-YYYYMMDD-HHMMSS.tar.gz
```

The command stops the app before restore and starts it after, because restore swaps in a new uploads folder and a running container keeps using the old one.

After a successful restore, the command prints the item, sale, and employee counts and the time it took.

`./shop` writes `restore.unfinished` before restore; a first code-20 failure clears the new marker and restarts the app, while an earlier marker or a code-21/unknown failure keeps it.

If the marker exists, a full restore has not succeeded, so `./shop start` and `./shop update` refuse to run.

Retry with `./shop restore ARCHIVE=<known-good-backup>`; a successful restore clears the marker.

Do not start the services with raw Compose commands while the marker exists, because Compose does not check it.

After the restore, open Settings and check that item pictures show.

## Update and rollback

`OSPOS_BRANCH` in `ospos.conf` is the branch this computer wants to follow. If the line is missing or empty, it follows `develop`. `installed-branch.conf` records the branch the shop is running. `./shop status` shows both when they differ.

To make a first switch to `mislmani` from an older checkout, get the updated shop command from that branch, then edit the setting and update:

```bash
git switch mislmani
git pull --ff-only origin mislmani
# Set OSPOS_BRANCH=mislmani in ospos.conf
./shop update
```

To switch back to `develop`, wait until `mislmani` has been merged into `develop` and its image has been published. Set `OSPOS_BRANCH=develop` in `ospos.conf`, then run `./shop update`. The update backs up first and keeps the shop's sales and settings.

The shop uses the moving `<branch>` image tag. Published builds also have fixed `<branch>-<short sha>` tags. A switch is refused until the new branch and its moving image include the shop's current version.

Before `./shop update`, stop sales at the register; it downloads only the app image while the old app is still running, then takes the backup used for rollback.

Update never downloads or changes the database image.

After the backup, update switches the checkout and starts the new app image.

The update checks Docker Hub with `docker buildx imagetools inspect` to see whether the selected branch image changed. `./shop` sets `OSPOS_IMAGE_TAG` itself.

The container applies pending database migrations when it starts.

If it cannot reach the database or a migration fails, it stops and writes the reason to its logs.

Because the container restarts automatically, a startup that keeps failing shows as a container that keeps restarting.

Check `./shop status` and `./shop logs`, then fix the database or restore the backup taken before the update.

The update command refuses tracked changes and non-ignored untracked files; move or delete the listed files before retrying.

The update command asks before it downloads the app image and takes the backup.

If `./shop status` shows a recovery marker, follow its recovery steps and wait for the marker to clear before opening the shop.

An update writes a recovery marker and pins the current app image before the image download; `./shop status` prints the allowed recovery steps if the update does not finish.

If an update marker exists but no rollback point was saved, retry with `./shop update`.

If a rollback point was saved, recover with `./shop rollback`.

Restore stays refused while the update marker exists, and only a successful rollback clears that marker.

Retry an unfinished rollback with `./shop rollback`; if it fails after the saved code is checked out, run these commands in order:

```bash
git switch develop
git pull --ff-only origin develop
./shop rollback
```

If the shop follows another branch, use the commands `./shop` printed: they name the right branch, such as `mislmani`. If `git pull` fails, restore the internet connection and run it again before `./shop rollback`.

A second completed rollback is refused until a new update saves a fresh point.

Restore is advised only when `restore.unfinished` shows that database changes may be partial.

### Recover a missing pinned image

If `./shop update` reports that its pinned image is missing, do not start the app or use raw Compose commands while the update marker remains.

If `./shop status` shows `Update pending: 1`, use the advised `./shop rollback`; its saved rollback image is the recovery image.

If no rollback point was saved, read the exact `UPDATE_SOURCE_IMAGE_ID` from `update.in-progress` in the client folder.

Ask the project owner or administrator to find that exact image in a trusted Docker image archive or another shop host.

Load the trusted archive with `docker load --input <archive-file>`.

Tag the exact recorded image ID with `docker tag <recorded-image-id> hassanshamseddine/osposlb:update-source`.

Confirm the tag with `docker image inspect --format '{{.Id}}' hassanshamseddine/osposlb:update-source` and compare its result with the marker.

After the exact image is back under that tag, retry with `./shop update`.

If the exact image cannot be recovered, leave the app stopped and contact the project owner; do not clear the marker by hand.

An update retry keeps the saved rollback point; a new update after a completed rollback saves a fresh point with the sales made since that rollback.

To roll back, use `./shop rollback`; it checks the saved archive checksum, manifest and database checksum, and fully extracts every archive entry before stopping the app, restores through the current checkout, checks out the saved code, then starts the saved image.

After one rollback finishes, a second rollback is refused until a new `./shop update` saves a fresh rollback point.

Older rollback records without an archive checksum are accepted after validation, and the command saves the calculated checksum only after its archive, commit, and image checks pass.

If a saved rollback archive fails validation, rollback stops before stopping the app and nothing was changed; ask the project owner to replace the saved archive and its recorded checksum from a trusted copy, then retry `./shop rollback`.

After a rollback, `./shop update` stops if either the published digest or downloaded image ID matches the image that was rolled back, even if the code has advanced.

If rollback recorded neither the source image ID nor digest, update requires `--allow-unknown-image` and the exact typed phrase `ALLOW UNKNOWN IMAGE`; `--yes` does not bypass this check.

Restore returns exit code 20 for failures before database import and 21 once import may have started; the Linux and Windows launchers pass 20 and 21 through and map every other Docker failure to 21.

Rolling back only the image is not supported, because a newer version may have changed the database.

If login keeps returning to the login page with "A database migration to ... will start after login", run `./shop rollback`.

### Update size and base image updates

An ordinary update downloads only the app layers, about 6 MB, because every base image in the `Dockerfile` is pinned by digest. On a phone hotspot that takes seconds.

The pins also hold back upstream security fixes for PHP, Apache and Debian. A maintainer bumps them on purpose: once a month, or soon after a security advisory for PHP, Apache or Debian.

1. Pick the newest exact version tag of each base image, for example `php:8.2.37-apache-trixie`, and read that tag's digest: `docker buildx imagetools inspect php:8.2.37-apache-trixie --format '{{json .Manifest.Digest}}'`.
2. Replace all four `FROM` lines in the `Dockerfile` together (PHP, Composer, Node and Alpine), each as `<exact tag>@<digest>`.
3. Open a pull request. Its checks build the image, and the merge publishes it as usual.

The first shop update after a bump downloads the whole image again, about 270 MB, so do it where the shop has a normal connection.

## Collect logs for support

```bash
./shop status
./shop logs LINES=200
```

Also collect `backup.log` from the backup folder and the Task Scheduler task history.

Do not send `secrets/`, passwords, customer data, or a full database backup unless support asks for it through an approved safe method.

## Install checklist

- Change the `admin` password at the first login.
- Set the timezone to Beirut in OSPOS Settings.
- Run `./shop install` to schedule hourly backups on Windows or print the Linux cron line. On an installed shop, run `./shop schedule-backup` after the first update if status still warns about the old daily task or a missing hourly task.
- Copy the `secrets` folder to a safe place away from the backup drive.
- Turn on Dependabot alerts in the GitHub repository settings.

## Support limits

Supported use is one Windows computer with Docker Desktop and Google Chrome.

English and Arabic (Lebanon) are supported.

Hardware support depends on the named devices and real-device checks.

Networked tills or tablets, remote access, cloud backups, and other browsers are not supported.

Updates without a backup first are not supported.

## Colour theme

Choose Default, Dark, Tech, or Earthy from the top bar.

Each browser remembers its own choice.

Tech and Earthy use lightly tinted pages and controls. Receipts, invoices, quotes, work orders, and kitchen tickets stay white for printing.

## Known risks

Without a USB drive, one disk failure can lose both the shop data and its backups.

MariaDB 10.5 is past end of life and remains an accepted tracked risk.

Automatic backups run only while the shop account is logged in.

Check `./shop status` and `backup.log` regularly for failed hourly runs; the task does not send a separate alert.
