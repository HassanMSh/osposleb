# Shop performance checks

This suite measures an isolated, disposable OSPOS shop with limited CPU and memory. It compares app requests, browser-visible work, seeded database sizes and concurrent registers. It does not establish minimum Windows hardware requirements. Never target a real shop. Do not use a shared computer unless that fact is recorded in the result.

## Before running

Confirm the exact image, profile and a dedicated Podman host. Set `PERF_IMAGE`. The runner checks at least 45 GB free on Podman's storage filesystem. `perf.conf` supplies the project and loopback port; matching `PERF_*` variables override it. `common.py --target` checks the configured app and database labels, pod membership and exact `127.0.0.1:<port>:80` publication before benchmark access. The pod removal commands refuse any pod with an unlabeled member. `up` and `limits` write `runtime/settings.json` with the image, DB limits, till layout and active item count.

## Run order

1. `./shop.sh up quiet` (use a dedicated host and the selected profile).
2. `python3 seed.py base`, then `python3 seed.py items 1000` (or the intended catalogue size).
3. `python3 seed.py templates`, followed by `python3 seed.py sales N` and `python3 seed.py deliveries N` for the fixture sizes. `templates.json` is bound to the pod project, database creation timestamp and catalogue identity; move an old file aside before creating templates for another shop.
4. `python3 seed.py check` checks cloned document structure, return links, tax rows, inventory links and stock totals. `python3 seed.py reset` rebuilds the current sales and delivery counts from the verified templates. For a restaurant menu fixture, `python3 seed.py items N --menu 1000` leaves the first 1,000 items active and synchronizes offer visibility; `--menu all` restores them.
5. Run `server.py`, `browser.mjs` and `load.py` groups serially, each with a distinct `--set NAME` where supported. Keep the exact image, DB settings, layout, active item count, data size and CPU/memory profile with the result. Use separate accounts for simultaneous browser or report activity.
6. `python3 report.py --set NAME` reads only that set. `python3 common.py --self-test` and `python3 report.py --self-test` run local checks without a shop. Finish with `./shop.sh down` when the fixture is no longer needed.

## Reading results

Each action records successful timing samples separately from attempts and failures. The report keeps failure-only actions visible. More than 5% failed attempts, every attempt failing, or a failed reconciliation marks the action as `stops working`. The p95 is nearest-rank, with the maximum used for fewer than 20 successful samples. Settings and fixture counts separate otherwise similar runs. The `comfortable`, `slow` and `stops working` timing bands come from `limits.json`; they describe these thresholds and workloads, not a general health guarantee.

Direct HTTP time excludes browser rendering and physical input. Browser timings and request-level splits are instrumentation estimates. Container CPU quota is not the same as a physical CPU, and the memory limit does not reproduce Windows, Docker Desktop, register hardware or the shop's SSD. Report highest tested passing points with the exact workload; if all points pass, report a lower bound. Values for untested computers remain estimates.

## Seed workload and bias

Items have repeated Arabic product words, sizes and categories, valid barcodes, supplier links and stock. This can make broad text searches select too many rows and can make prefix or category searches look unlike a real catalogue. The rotating sequence of item IDs and basket sampling spread activity across the catalogue, so they can understate contention around a small set of popular goods. Ordered insertion and recently analyzed tables can make locality and cache behavior look better than a shop after long use. The fixture uses app-created documents and preserves their tax/payment shapes, but prices and offers do not model every shop; the generated catalogue's VAT mix and history size are fixture-specific. Template barcode selection is loaded before workers start to avoid duplicate concurrent initialization. Compare runs with a deliberately hot-item fixture and representative search terms before drawing conclusions about popular-item workloads.

## Scope

The suite does not test printers, scanners, cash drawers, touchscreens, Windows behavior, backup restoration or production data safety. A successful backup timing alone does not prove restore capability. No result proves a device is compatible without testing the actual device.

When adding an action, use the exact request sent by the page, record successes and failures separately, validate the visible or saved outcome, and state the fixture and interpretation. Keep all writes inside the disposable shop and never alter a document being measured.
