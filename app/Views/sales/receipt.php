<?php
/**
 * @var int             $sale_id_num
 * @var string|null     $customer_email
 * @var bool            $print_after_sale
 * @var array           $config
 * @var int|string|null $sale_status
 * @var int|string|null $sale_type
 */

use App\Libraries\Kitchen_ticket;
use App\Models\Employee;
use App\Models\Sale;

// Emailing a saved sale needs Sales Reports, the same as opening an old receipt (#387).
$can_email_receipt = ! empty($customer_email) && model(Employee::class)->has_grant('reports_sales', session('person_id'));
// A copy opened from Show sales goes back there; right after a sale the button opens the cashier's own Daily Sales.
$can_show_sales = ! empty($reprint_time) && model(Employee::class)->has_grant('reports_sales', session('person_id'));

?>

<?= view('partial/header') ?>

<style media="print">
    @page {
        margin: 0;
    }

    #receipt_wrapper {
        padding: 3mm;
        box-sizing: border-box;
    }
</style>

<?php
if (isset($error_message)) {
    echo '<div class="alert alert-dismissible alert-danger">' . $error_message . '</div>';

    exit;
}
?>

<?php if ($can_email_receipt): ?>
    <script type="text/javascript">
        $(document).ready(function() {
            var send_email = function() {
                $.get('<?= site_url() . esc("/sales/sendPdf/{$sale_id_num}/receipt") ?>',
                    function(response) {
                        $.notify({
                            message: response.message
                        }, {
                            type: response.success ? 'success' : 'danger'
                        })
                    }, 'json'
                );
            };

            $("#show_email_button").click(send_email);

            <?php if (! empty($email_receipt)): ?>
                send_email();
            <?php endif; ?>
        });
    </script>
<?php endif; ?>

<?= view('partial/print_receipt', ['print_after_sale' => $print_after_sale, 'selected_printer' => 'receipt_printer']) ?>

<div class="print_hide" id="control_buttons" style="text-align: right;">
    <a href="javascript:printdoc();">
        <div class="btn btn-info btn-sm" id="show_print_button"><?= '<span class="glyphicon glyphicon-print">&nbsp;</span>' . lang('Common.print') ?></div>
    </a>
    <?php if ($can_email_receipt): ?>
        <a href="javascript:void(0);">
            <div class="btn btn-info btn-sm" id="show_email_button"><?= '<span class="glyphicon glyphicon-envelope">&nbsp;</span>' . lang('Sales.send_receipt') ?></div>
        </a>
    <?php endif; ?>
    <?= anchor('sales', '<span class="glyphicon glyphicon-shopping-cart">&nbsp;</span>' . lang('Sales.register'), ['class' => 'btn btn-info btn-sm', 'id' => 'show_sales_button']) ?>
    <?= anchor($can_show_sales ? 'sales/manage' : 'sales/daily', '<span class="glyphicon glyphicon-list-alt">&nbsp;</span>' . lang($can_show_sales ? 'Reports.period_show_sales' : 'Sales.takings'), ['class' => 'btn btn-info btn-sm', 'id' => 'show_takings_button']) ?>
</div>

<?= view('sales/' . $config['receipt_template']) ?><?php
if (Kitchen_ticket::is_eligible($config, $sale_status ?? null, $sale_type ?? null)) {
    echo view('sales/kitchen_ticket', [
        'config'           => $config,
        'comments'         => $comments,
        'language_code'    => current_language_code(),
        'sale_id_num'      => $sale_id_num,
        'sale_status'      => $sale_status,
        'sale_type'        => $sale_type,
        'ticket_lines'     => model(Sale::class)->get_kitchen_ticket_lines((int) $sale_id_num),
        'transaction_time' => $transaction_time,
        'reprint_time'     => $reprint_time ?? null,
    ]);
}
?>

<?= view('partial/footer') ?>
