# Show sales in Reports

- Issue: HassanMSh/osposleb#510
- Page: https://claude.ai/artifact/4eZQfsFxxfN841s6f5qTtD
- Made: 2026-12-31, from the real OSPOS page of a test shop with made-up sales. Arabic first, with switches for English and for light and dark. Its own page since 2027-01-01.
- Status: approved; built on feat/show-sales-per-user, waiting for the review and the pull request (2027-01-01).

## Decided (owner)
- 2026-12-29: "the show sales, is not clear what does it show. If it shows all sales for today for all users then it should be filtered per user not per sale type."
- 2027-01-01, "$ agreed": no $ button; a tap on the row opens the receipt.
- 2027-01-01, "Edit, agreed": edit stays here for users with `sales_delete`, and is never in Daily Sales.
- 2027-01-01, "Yes": page numbers, 25 sales per page ("lines per page" in Settings), all sorting kept, also by amount over the whole period. Work out only the amount of each sale for the sort, then the details of the 25 on the page. Measured on #510.
- 2027-01-01, "Hide them": purchases, expenses and the net box are hidden when one user is chosen. They stay for all users.
- 2027-01-01, asked "can the Invoices and Selected customer filters go too?": "Sure". Both are removed. The search still finds a customer by name.
- 2027-01-01, planner tab, asked "should a deleted user still appear in the list of users, marked deleted, when they have sales in the chosen dates?": "Yes ofc".
- 2027-01-01, planner tab, asked "should the restaurant get the new Show sales page too?": "Yes". Shop and restaurant.
- 2027-01-01, planner tab, asked "approve the Show sales page?" with the link: "Yes". Build it after the Daily Sales pull request is open.
