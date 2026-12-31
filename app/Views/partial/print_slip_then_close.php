<script>
    /**
     * Prints this slip once and closes its window. After a failure the window stays open with its Print button.
     */
    function printSlipThenClose() {
        if (!(window.posApp && typeof window.posApp.print === 'function')) {
            window.print();
            return;
        }

        printdoc().then(function(printed) {
            if (printed) {
                window.close();
            } else {
                $('#print_controls').prop('hidden', false);
            }
        });
    }

    $(window).on('load', function() {
        if (window.posApp && typeof window.posApp.print === 'function') {
            printSlipThenClose();
        } else {
            $('#print_controls').prop('hidden', false);
        }
    });
</script>
