<?php

namespace App\Commands;

use App\Libraries\Delivery_vat_correction;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Shows or applies the hand-run correction for saved delivery VAT.
 */
class CorrectDeliveryVat extends BaseCommand
{
    protected $group       = 'Receivings';
    protected $name        = 'receivings:correct-vat';
    protected $description = 'Check or correct deliveries whose typed prices already included VAT.';
    protected $usage       = 'receivings:correct-vat [--apply]';
    protected $options     = [
        '--apply' => 'Correct checked deliveries and write an audit entry.',
    ];

    /**
     * Runs the read-only check or the verified correction.
     */
    public function run(array $params): void
    {
        $result = (new Delivery_vat_correction())->run(CLI::getOption('apply') !== null);

        foreach ($result['lines'] as $line) {
            CLI::write($line);
        }
        if ($result['exit_code'] !== 0) {
            exit($result['exit_code']);
        }
    }
}
