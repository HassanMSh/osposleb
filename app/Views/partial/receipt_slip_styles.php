<style media="print">
    @page {
        margin: 0;
    }

    #receipt_wrapper {
        padding: 3mm;
        box-sizing: border-box;
    }

    .receipt-batch-page + .receipt-batch-page {
        break-before: page;
        page-break-before: always;
    }
</style>

<style>
    /* Keeps the slip dark on white in every colour theme. */
    #receipt_wrapper {
        background: #fff;
        color: #222;
    }

    #receipt_items.receipt-slip {
        table-layout: fixed;
    }

    #receipt_items.receipt-slip td,
    #receipt_items.receipt-slip th {
        overflow-wrap: anywhere;
        white-space: normal;
    }

    #receipt_items.receipt-slip .receipt-slip-id {
        white-space: nowrap;
    }

    #receipt_items.receipt-slip .receipt-slip-total td {
        border-top: 2px solid #000;
        font-weight: bold;
    }

    @media screen {
        #receipt_wrapper {
            box-sizing: border-box;
            margin: 0 auto;
            max-width: 80mm;
            padding: 3mm;
        }
    }
</style>
