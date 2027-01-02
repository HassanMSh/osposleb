# How many items, sales and registers the app can handle

This page helps to choose a computer for a new shop and shows which screens get slow as the shop grows.

The numbers come from tests on 2026-12-30 (issue #545) with version `mislmani-ea4c3de`.
Daily Sales of 30 days and a year, the summary reports and the Reports overview were measured again on 2027-01-01, after the change for issue #549.
Detailed Sales was measured again on the same day, after the change for issue #546.

## In short

- Selling stays fast on every size tested, also with 500,000 saved sales.
- The screens that look back get slow first: the Items list, Daily Sales, and the reports.
- A bigger computer does not make those screens faster. They need changes in the app (issues #571 and #572).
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
| Saved sales, for Daily Sales of one day | 100,000 (largest tested again; 0.3 s) | Not measured again | Not reached |
| Sales in the period of a summary report or Daily Sales | About 15,000 (estimate) | About 80,000 (estimate) | Not reached; up to 71 s with 100,000 sales |
| Sales in the period of Detailed Sales, to open it and turn pages | 100,000 (largest tested; 0.9 s) | Not reached | Not reached |
| Sales in the period of Detailed Sales, for its totals, a search or a sort | About 9,000 (5 s) | 100,000 (largest tested; 61 s) | Not reached |
| All saved sales, for the Reports overview | 100,000 (largest tested; 3.3 s) | Not reached | Not reached |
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
| Reports overview | 1.3 s | 3.3 s | Not measured |
| Daily Sales, one day | 0.3 s | 0.3 s | Not measured again |
| Sales summary, one day | 0.2 s | 0.3 s | Not measured again |
| VAT summary, one day | 0.2 s | 0.3 s | Not measured again |
| Daily Sales, 30 days | 4.7 s | 4.0 s | Not measured |
| Sales summary, 30 days | 3.6 s | 3.0 s | Not measured |
| VAT summary, 30 days | 5.6 s | 4.5 s | Not measured |
| Daily Sales, all sales within a year | 15 s | 43 s | Not measured |
| Sales summary, all sales within a year | 12 s | 27 s | Not measured |
| VAT summary, all sales within a year | 21 s | 71 s | Not measured |
| Detailed Sales, 30 days: open, or turn a page | 0.3 s, 0.04 s | 0.5 s, 0.04 s | Not measured |
| Detailed Sales, 30 days: totals, a search or a sort | 4.5 s | 4.6 s | Not measured |
| Detailed Sales, all sales within a year: open, or turn a page | 0.4 s, 0.05 s | 0.9 s, 0.05 s | Not measured |
| Detailed Sales, all sales within a year: totals, a search or a sort | 15 s | 61 s | Not measured |
| Detailed Sales, 30 days: export to a file | 23 s | Not measured | Not measured |
| Detailed Sales, all sales within a year: export to a file | 90 s | Not measured | Not measured |
| Whole backup | Not measured | 10 s | 46 s |

These are the times of the server. The browser adds a little more, for example 4.1 s instead of 3.3 s for the Items list. Importing 5,000 items took 16 s, also into a shop that already had 50,000 items.

With 50,000 items and 100,000 sales, a scan took 0.13 s and a search 0.24 s.

The times of 30 days are higher with 30,000 sales than with 100,000 because other programs used the laptop at that moment.
Four reports over all 100,000 sales, opened at the same time, all finished within 76 s and needed less than 400 MB of memory together.
A receipt with the same VAT rate both included and added on top takes more work. With many such receipts among 30,000 sales, the Reports overview took 7 s.

## Good habits

- Reports, Daily Sales and receipts can be opened while registers sell. They no longer make a register wait to finish a sale. A long report still uses the server for as long as it runs, so open several long reports one after another.
- A report over a period shows the sales as they were when it was opened. Open it again to see newer sales.
- Detailed Sales, the reports for one customer, employee, discount or merchant, and Detailed Receivings read each page when you turn to it. If another computer changes a listed sale or receiving in the meantime, its row can be newer than the totals. Open the report again to bring them together.
- A backup during sales is fine.
- Keep deliveries short until issue #543 is fixed: up to about 20 lines on an old register and 50 on a newer one. Enter the rest of the invoice as a second delivery with the same reference.
- Detailed Sales, Customer, Employee, Discount, Merchant and Receiving reports load one page at a time, so they open without loading every row into the page. Their totals, searches, sorts and exports read the full matching period, so choose a few days for these when you can.
- In the restaurant version, show only the items that are really sold on the till. With 300 items on the menu and 50 lines in the sale, a tap took 0.4 s, or about 1.2 s on an old register (estimate).

## How exact the numbers are

- The tests ran on a laptop with an Intel Core i7-7700HQ, with the processor cores and memory limited to the sizes above. An older processor is slower. As a guess, expect up to twice the time on a Core i5 from 2013.
- The old register is an estimate: the same browser, slowed down 4 times. No real old register was tested.
- Rows marked as an estimate were worked out between two measured sizes.
- Not measured: a real shop computer with Windows, a real old register, more than 50,000 items or 500,000 sales, and more than 16 registers.
- The scripts and how to repeat the tests are in `tests/perf-shop/README.md`.
