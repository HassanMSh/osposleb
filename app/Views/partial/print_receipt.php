<?php
/**
 * @var string      $selected_printer
 * @var bool        $print_after_sale
 * @var array       $config
 * @var string|null $return_page Page to open after an automatic print. The till when not given.
 */
$print_kind = $selected_printer == 'receipt_printer' ? 'receipt' : 'other';
?>

<script type="text/javascript">
    function printdoc() {
        if (window.posApp && typeof window.posApp.print === 'function') {
            try {
                return Promise.resolve(window.posApp.print('<?= $print_kind ?>'))
                    .then(function() {
                        return true;
                    })
                    .catch(function(error) {
                        console.error('Printing failed.', error);
                        return false;
                    });
            } catch (error) {
                console.error('Printing failed.', error);
                return Promise.resolve(false);
            }
        }

        // Install Firefox addon in order to use this plugin
        if (window.jsPrintSetup) {
            // Set top margins in millimeters
            jsPrintSetup.setOption('marginTop', '<?= $config['print_top_margin'] ?>');
            jsPrintSetup.setOption('marginLeft', '<?= $config['print_left_margin'] ?>');
            jsPrintSetup.setOption('marginBottom', '<?= $config['print_bottom_margin'] ?>');
            jsPrintSetup.setOption('marginRight', '<?= $config['print_right_margin'] ?>');

            <?php if (! $config['print_header']) { ?>
                // Set page header
                jsPrintSetup.setOption('headerStrLeft', '');
                jsPrintSetup.setOption('headerStrCenter', '');
                jsPrintSetup.setOption('headerStrRight', '');
            <?php } ?>
            <?php if (! $config['print_footer']) { ?>
                // Set empty page footer
                jsPrintSetup.setOption('footerStrLeft', '');
                jsPrintSetup.setOption('footerStrCenter', '');
                jsPrintSetup.setOption('footerStrRight', '');
            <?php } ?>

            var printers = jsPrintSetup.getPrintersList().split(',');
            // Get right printer here..
            for (var index in printers) {
                var default_ticket_printer = window.localStorage && localStorage['<?= esc($selected_printer, 'js') ?>'];
                var selected_printer = printers[index];
                if (selected_printer == default_ticket_printer) {
                    // Select Epson label printer
                    jsPrintSetup.setPrinter(selected_printer);
                    // Clears user preferences always silent print value
                    // to enable using 'printSilent' option
                    jsPrintSetup.clearSilentPrint();
                    <?php if (! $config['print_silently']) { ?>
                        // Suppress print dialog (for this context only)
                        jsPrintSetup.setOption('printSilent', 1);
                    <?php } ?>
                    // Do Print
                    // When print is submitted it is executed asynchronous and
                    // script flow continues after print independently of completetion of print process!
                    jsPrintSetup.print();
                }
            }
        } else {
            window.print();
        }
    }

    function printdocThenReturn(targetUrl, delayMilliseconds) {
        if (window.posApp && typeof window.posApp.print === 'function') {
            return printdoc().then(function(printed) {
                if (printed) {
                    window.setTimeout(function() {
                        window.location.href = targetUrl;
                    }, delayMilliseconds);
                }
            });
        }

        printdoc();
        window.setTimeout(function() {
            window.location.href = targetUrl;
        }, delayMilliseconds);
    }

    <?php if ($print_after_sale) { ?>
        $(window).on('load', (function() {
            printdocThenReturn("<?= site_url($return_page ?? 'sales') ?>", <?= $config['print_delay_autoreturn'] * 1000 ?>);
        }));

    <?php } ?>
</script>
