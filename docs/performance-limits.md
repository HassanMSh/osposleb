# How many items, sales and registers the app can handle

This page helps to choose a computer for a new shop and shows which screens get slow as the shop grows.

The numbers come from tests on 2026-12-30 (issue #545) with version `mislmani-ea4c3de`.

## In short

- Selling stays fast on every size tested, also with 500,000 saved sales.
- The screens that look back get slow first: the Items list, Daily Sales, and the reports.
- A bigger computer does not make those screens faster. They need changes in the app (issues #571, #572 and #549).
- At normal selling pace, 16 registers worked at the same time on the minimum computer.

## Computer sizes

| | Minimum | Recommended |
|---|---|---|
| Processor | 4 cores | 4 cores |
| Memory of the computer | 8 GB | 16 GB |
| Memory that Docker may use | 3.5 GB | 7.5 GB |
| Disk | SSD with 20 GB free, plus space for backups | SSD with 50 GB free, plus space for backups |

- The database of the test shop with 500,000 sales needed about 3 GB.
- The memory of the computer and the free disk space are estimates. The memory for Docker is what was tested.
- With only 2 cores and 2 GB for Docker, 8 registers at normal pace still worked. Choose the minimum anyway, because Windows and other programs also need the processor and memory.

## Limits

| | Comfortable | Slow but usable | Stops working |
|---|---|---|---|
| Items, for scanning and searching | 50,000 (largest tested) | Not reached | Not reached |
| Saved sales, for selling | 500,000 (largest tested) | Not reached | Not reached |
| Saved deliveries, for entering a delivery | 12,500 (largest tested) | Not reached | Not reached |
| Saved sales, for the Items list, with 5,000 items | About 55,000 (estimate) | About 150,000 (estimate) | Not reached; 17 s with 500,000 sales and 20,000 items |
| Saved sales, for Daily Sales of one day | About 250,000 (estimate) | 500,000 (21 s) | Not reached |
| Saved sales, for reports of 30 days | About 75,000 (estimate) | 100,000 (largest tested) | See the next two rows |
| Sales in the period of a summary report | See above | See above | About 16,000 sales with 6 items each |
| Sales in the period of Detailed Sales | See above | See above | About 3,000 sales with 6 items each |
| All saved sales, for the Reports overview | Not measured | Not measured | About 16,000 sales with 6 items each |
| Lines in one sale, newer register | 150 | 200 (largest tested) | Not reached |
| Lines in one sale, old register (estimate) | 35 | 200 | Not reached |
| Lines in one delivery, newer register | 25 | 55 | Not reached; 18 s per scan with 200 lines |
| Lines in one delivery, old register (estimate) | Fewer than 10 | 20 | Not reached; 89 s per scan with 200 lines |
| Registers at the same time, normal pace | 16 (largest tested) | Not reached | Not reached |
| Registers at the same time, scanning without any pause | 8 | 16 (largest tested) | Not reached |

- The limits are for the minimum computer. The Items list and Daily Sales took the same time on the recommended one.
- The register rows were measured with 5,000 items and 100,000 saved sales. With 20,000 items and 500,000 saved sales on the recommended computer, scanning without any pause was comfortable with 4 registers and usable with 8. With 16 registers a scan took up to about 2 s.
- With 50,000 items and 100,000 saved sales, the Items list took 6 to 7 s, which is more than usable.
- The till waits 0.5 s after typing before it searches. This fixed wait is not counted in the search times on this page.
- A shop with 300 sales a day saves about 110,000 sales a year.
- "Stops working" means an error page. In the register tests no sale and no delivery was lost, saved twice or saved wrong.

"Comfortable" and "usable" mean these waiting times:

| Action | Comfortable | Usable |
|---|---|---|
| Scan or search | Up to 0.5 s | Up to 2 s |
| Open a screen, finish a sale | Up to 2 s | Up to 5 s |
| Report, Daily Sales | Up to 10 s | Up to 60 s |

## Measured times

Minimum computer. The first two data sets have 5,000 items, the last one has 20,000.

| Action | 30,000 sales | 100,000 sales | 500,000 sales |
|---|---|---|---|
| Scan an item in a sale | 0.03 s | 0.03 s | 0.06 s |
| Items list, one page | 1.2 s | 3.3 s | 17 s |
| Daily Sales, one day | 1.0 s | 3.7 s | 21 s |
| Sales summary, one day | 1.0 s | 3.9 s | 20 s |
| VAT summary, one day | 1.7 s | 7.3 s | 42 s |
| Sales summary, 30 days | 7.6 s | 11 s | Not measured |
| VAT summary, 30 days | 10 s | 17 s | Not measured |
| Whole backup | Not measured | 10 s | 46 s |

These are the times of the server. The browser adds a little more, for example 4.1 s instead of 3.3 s for the Items list. Importing 5,000 items took 16 s, also into a shop that already had 50,000 items.

With 50,000 items and 100,000 sales, a scan took 0.13 s and a search 0.24 s.

The database once made the Daily Sales list for one day in 0.6 s instead of about 4 s, with the same data. It sometimes chooses a faster way by itself, so a single fast try does not mean that the shop became faster.

## Good habits

- Reports, Daily Sales and receipts can be opened while registers sell. They no longer make a register wait to finish a sale. A long report still uses the server for as long as it runs, so open several long reports one after another.
- A report over a period shows the sales as they were when it was opened. Open it again to see newer sales.
- A backup during sales is fine.
- Keep deliveries short until issue #543 is fixed: up to about 20 lines on an old register and 50 on a newer one. Enter the rest of the invoice as a second delivery with the same reference.
- For Detailed Sales, choose a few days instead of a month.
- In the restaurant version, show only the items that are really sold on the till. With 300 items on the menu and 50 lines in the sale, a tap took 0.4 s, or about 1.2 s on an old register (estimate).

## How exact the numbers are

- The tests ran on a laptop with an Intel Core i7-7700HQ, with the processor cores and memory limited to the sizes above. An older processor is slower. As a guess, expect up to twice the time on a Core i5 from 2013.
- The old register is an estimate: the same browser, slowed down 4 times. No real old register was tested.
- Rows marked as an estimate were worked out between two measured sizes.
- Not measured: a real shop computer with Windows, a real old register, more than 50,000 items or 500,000 sales, and more than 16 registers.
- The scripts and how to repeat the tests are in `tests/perf-shop/README.md`.
