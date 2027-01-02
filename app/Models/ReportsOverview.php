<?php

namespace App\Models;

use App\Models\Reports\Detailed_receivings;
use App\Models\Reports\Sales_snapshot;
use App\Models\Reports\Sales_totals;
use App\Models\Reports\Summary_payments;
use App\Models\Reports\Summary_sales;
use CodeIgniter\Model;
use Config\OSPOS;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * Builds the Reports overview, receipt, and chart figures from existing reports.
 */
class ReportsOverview extends Model
{
    private Summary_sales $summarySales;
    private Summary_payments $summaryPayments;
    private Detailed_receivings $detailedReceivings;
    private Sales_totals $salesTotals;

    /**
     * @var array<string, list<string>>
     */
    private array $localizedCashLabels = [];

    /**
     * Loads the report models used to calculate overview figures.
     */
    public function __construct()
    {
        parent::__construct();
        $this->summarySales       = model(Summary_sales::class);
        $this->summaryPayments    = model(Summary_payments::class);
        $this->detailedReceivings = model(Detailed_receivings::class);
        $this->salesTotals        = model(Sales_totals::class);
    }

    /**
     * Returns sales totals, same-time comparisons, best periods, and drawer cash when allowed.
     *
     * @param bool $includeDrawer Whether Receiving Reports access allows drawer totals.
     *
     * @return array<string, mixed> Overview figures for the sales tiles and optional drawer tile.
     */
    public function getOverview(DateTimeImmutable $now, bool $includeDrawer): array
    {
        return $this->withTimestampReportBoundaries(function () use ($now, $includeDrawer): array {
            $today    = $now->setTime(0, 0);
            $week     = $now->modify('monday this week')->setTime(0, 0);
            $month    = $now->modify('first day of this month')->setTime(0, 0);
            $overview = [
                'sales_today' => $this->getSalesSummary($today, $now),
                'sales_week'  => $this->getSalesSummary($week, $now),
                'sales_month' => $this->getSalesSummary($month, $now),
            ];

            $overview['comparisons'] = [];

            foreach (['today', 'week', 'month'] as $period) {
                $overview['comparisons'][$period] = $this->getComparisonFigures(
                    $overview['sales_' . $period]['total'],
                    $period,
                    $now,
                );
            }

            $overview['best_sales'] = $this->getBestSalesPeriods($now);

            if ($includeDrawer) {
                $overview['drawer_cash'] = $this->getDrawerFigures($today, $now);
                // Lines taken off the till today, per cashier (#391), shown next to the drawer cash.
                $overview['drawer_cash']['voids'] = $this->getVoidFigures($today);
            }

            return $overview;
        });
    }

    /**
     * Returns today's voids per cashier from the audit log. The drawer figures still show if the log cannot be read.
     *
     * @return list<array{employee_id:int, name:string, count:int, amount:string}>
     */
    private function getVoidFigures(DateTimeImmutable $today): array
    {
        try {
            return (new Audit_log_search($this->db))->void_summary($today->format('Y-m-d H:i:s'), $today->modify('+1 day')->format('Y-m-d H:i:s'));
        } catch (Throwable $exception) {
            log_message('error', 'The voids could not be read from the audit log: ' . $exception->getMessage());

            return [];
        }
    }

    /**
     * Returns the same-time comparison status and its currency-rounded amount difference.
     *
     * @param float  $currentTotal Total in the current period.
     * @param string $period       Period kind: today, week, or month.
     *
     * @return array{status: string, difference: float} Comparison data.
     */
    private function getComparisonFigures(float $currentTotal, string $period, DateTimeImmutable $now): array
    {
        [$previousStart, $previousEnd] = $this->getPreviousPeriodBounds($period, $now);
        $previousTotal                 = $this->getSalesSummary($previousStart, $previousEnd)['total'];

        $difference = round(abs($currentTotal - $previousTotal), totals_decimals(), PHP_ROUND_HALF_UP);
        $status     = $difference === 0.0 ? 'same' : ($currentTotal > $previousTotal ? 'better' : 'worse');

        return [
            'status'     => $status,
            'difference' => $difference,
        ];
    }

    /**
     * Returns the previous period through the same weekday or clock time, or the last second of a shorter month.
     *
     * @return array{0: DateTimeImmutable, 1: DateTimeImmutable} Previous period start and end.
     */
    private function getPreviousPeriodBounds(string $period, DateTimeImmutable $now): array
    {
        if ($period === 'today') {
            return [$now->modify('-1 day')->setTime(0, 0), $now->modify('-1 day')];
        }

        if ($period === 'week') {
            $start = $now->modify('monday this week')->setTime(0, 0)->modify('-1 week');

            return [$start, $now->modify('-1 week')];
        }

        $start   = $now->modify('first day of this month')->setTime(0, 0)->modify('-1 month');
        $day     = (int) $now->format('j');
        $lastDay = (int) $start->format('t');

        if ($day > $lastDay) {
            $end = $start->setDate((int) $start->format('Y'), (int) $start->format('n'), $lastDay)->setTime(23, 59, 59);
        } else {
            $end = $start->setDate((int) $start->format('Y'), (int) $start->format('n'), $day)
                ->setTime((int) $now->format('G'), (int) $now->format('i'), (int) $now->format('s'));
        }

        return [$start, $end];
    }

    /**
     * Returns the highest day, Monday week, and month totals across all completed sales.
     *
     * One day-total query feeds all three period rankings; saved pound totals are loaded only for the winners.
     *
     * @return array{day: array<string, mixed>|null, week: array<string, mixed>|null, month: array<string, mixed>|null} Best periods.
     */
    private function getBestSalesPeriods(DateTimeImmutable $now): array
    {
        $firstSaleDate = new DateTimeImmutable('1000-01-01 00:00:00', $now->getTimezone());
        $inputs        = $this->getSalesInputs($firstSaleDate, $now);
        $dailyRows     = $this->salesTotals->getTotals($inputs['start_date'], $inputs['end_date'], 'day');
        $periodTotals  = ['day' => [], 'week' => [], 'month' => []];
        $decimals      = max(2, totals_decimals()); // Saved cash rounding keeps its cents.

        foreach ($dailyRows as $row) {
            $saleDate = new DateTimeImmutable($row['sale_date'], $now->getTimezone());
            $keys     = [
                'day'   => $saleDate->format('Y-m-d'),
                'week'  => $saleDate->modify('monday this week')->format('Y-m-d'),
                'month' => $saleDate->format('Y-m-01'),
            ];

            foreach ($keys as $period => $key) {
                $periodTotals[$period][$key] = bcadd($periodTotals[$period][$key] ?? '0', (string) $row['total'], $decimals);
            }
        }

        $best = [];

        foreach (['day', 'week', 'month'] as $period) {
            $winnerKey   = null;
            $winnerTotal = null;

            foreach ($periodTotals[$period] as $key => $total) {
                if ($winnerTotal === null || bccomp($total, $winnerTotal, $decimals) > 0) {
                    $winnerKey   = $key;
                    $winnerTotal = $total;
                }
            }

            if ($winnerKey === null || $winnerTotal === null) {
                $best[$period] = null;

                continue;
            }

            $start     = new DateTimeImmutable($winnerKey, $now->getTimezone());
            $periodEnd = match ($period) {
                'week'  => $start->modify('+6 days')->setTime(23, 59, 59),
                'month' => $start->modify('last day of this month')->setTime(23, 59, 59),
                default => $start->setTime(23, 59, 59),
            };
            $totalEnd = $periodEnd > $now ? $now : $periodEnd;

            $lbpRows       = $this->summarySales->get_lbp_totals($this->getSalesInputs($start, $totalEnd), false);
            $best[$period] = [
                'start'     => $start->format('Y-m-d'),
                'end'       => $periodEnd->format('Y-m-d'),
                'total'     => (float) $winnerTotal,
                'lbp_total' => complete_lbp_total($lbpRows[0] ?? null),
            ];
        }

        return $best;
    }

    /**
     * Returns sales with saved pound totals and payments, plus item profit and drawer costs when access allows.
     *
     * @param bool $includeDrawer Whether Receiving Reports access allows item profit, period costs, and drawer amounts.
     *
     * @return array<string, mixed> Receipt figures, counts, payments, and permission-gated item profit and drawer amounts.
     */
    public function getReceiptData(DateTimeImmutable $start, DateTimeImmutable $end, bool $includeDrawer): array
    {
        return $this->getReceiptDataForSnapshot($start, $end, $includeDrawer, null);
    }

    /**
     * Returns one employee's sales, payment, and drawer figures for the selected period.
     *
     * @return array<string, mixed> Employee-only sales totals, counts, payments, and cash drawer parts.
     */
    public function getEmployeeReceiptData(DateTimeImmutable $start, DateTimeImmutable $end, int $employeeId): array
    {
        return $this->getReceiptDataForSnapshot($start, $end, true, $employeeId);
    }

    /**
     * Returns one employee's sales totals, counts, and payment types without receiving report figures.
     *
     * @return array<string, mixed> Employee-only sales data without item costs or cash drawer values.
     */
    public function getEmployeeSalesReceiptData(DateTimeImmutable $start, DateTimeImmutable $end, int $employeeId): array
    {
        return $this->getReceiptDataForSnapshot($start, $end, false, $employeeId);
    }

    /**
     * Returns Show sales figures for one employee, including protected item profit and drawer accounts when allowed.
     *
     * @return array<string, mixed> Employee-only figures with costs and drawer accounts, without period purchases or expenses.
     */
    public function getShowSalesEmployeeReceiptData(DateTimeImmutable $start, DateTimeImmutable $end, int $employeeId): array
    {
        return $this->getReceiptDataForSnapshot($start, $end, true, $employeeId, true);
    }

    /**
     * Calculates receipt figures over one sales snapshot, optionally limited to one employee.
     *
     * @return array<string, mixed> Receipt figures and any drawer data requested by the caller.
     */
    private function getReceiptDataForSnapshot(DateTimeImmutable $start, DateTimeImmutable $end, bool $includeDrawer, ?int $employeeId, bool $includeEmployeeProfit = false): array
    {
        return $this->withTimestampReportBoundaries(function () use ($start, $end, $includeDrawer, $employeeId, $includeEmployeeProfit): array {
            // Every figure below comes from the same sales, also when a register finishes a sale meanwhile.
            $snapshot = model(Sales_snapshot::class);

            try {
                $snapshot->take($this->formatReportBoundary($start), $this->formatReportBoundary($end), $employeeId);

                $this->dropTemporaryTables(['sales_items_taxes_temp', 'sales_payments_temp']);
                $summary      = $this->summarySales->getSummaryData($this->getSalesInputs($start, $end) + ['include_cost_with_vat' => $includeDrawer && ($employeeId === null || $includeEmployeeProfit)]);
                $salesSummary = [
                    'total'     => (float) ($summary['total'] ?? 0),
                    'lbp_total' => $summary['lbp_total'] ?? null,
                ];
                $payments = $this->getPaymentTotals($start, $end);

                $data = [
                    'sales_total'   => $salesSummary,
                    'sales_count'   => $this->getSaleCount($start, $end, [SALE_TYPE_POS, SALE_TYPE_INVOICE]),
                    'returns_count' => $this->getSaleCount($start, $end, [SALE_TYPE_RETURN]),
                    'payments'      => $payments,
                ];

                if ($includeDrawer && $employeeId === null) {
                    $cost                = (float) ($summary['cost'] ?? 0);
                    $costWithTax         = (float) ($summary['cost_with_vat'] ?? 0);
                    $bought              = $this->getReceivingTotal($start, $end);
                    $expenses            = $this->getExpenseTotal($start, $end);
                    $drawer              = $this->getDrawerFigures($start, $end);
                    $data['item_profit'] = [
                        'sales_before_tax'  => (float) ($summary['subtotal'] ?? 0),
                        'sales_with_tax'    => (float) ($summary['total'] ?? 0),
                        'cost'              => $cost,
                        'cost_with_tax'     => $costWithTax,
                        'profit_before_tax' => (float) ($summary['profit'] ?? 0),
                        'profit_with_tax'   => round((float) ($summary['total'] ?? 0) - $costWithTax, 8),
                    ];
                    $data['bought_total']    = $bought;
                    $data['expenses_total']  = $expenses;
                    $data['net_total']       = round($salesSummary['total'] - $bought - $expenses, totals_decimals(), PHP_ROUND_HALF_UP);
                    $data['drawer_cash']     = ['total' => $drawer['total']];
                    $data['cash_in']         = $drawer['cash_in'];
                    $data['cash_receivings'] = $drawer['receivings'];
                    $data['cash_expenses']   = $drawer['expenses'];
                    $data['cash_accounts']   = $drawer['accounts'];
                } elseif ($includeDrawer && $includeEmployeeProfit) {
                    $costWithTax         = (float) ($summary['cost_with_vat'] ?? 0);
                    $drawer              = $this->getDrawerFigures($start, $end, $employeeId);
                    $data['item_profit'] = [
                        'sales_before_tax'  => (float) ($summary['subtotal'] ?? 0),
                        'sales_with_tax'    => $salesSummary['total'],
                        'cost'              => (float) ($summary['cost'] ?? 0),
                        'cost_with_tax'     => $costWithTax,
                        'profit_before_tax' => (float) ($summary['profit'] ?? 0),
                        'profit_with_tax'   => round($salesSummary['total'] - $costWithTax, 8),
                    ];
                    $data['drawer_cash']     = ['total' => $drawer['total']];
                    $data['cash_in']         = $drawer['cash_in'];
                    $data['cash_receivings'] = $drawer['receivings'];
                    $data['cash_expenses']   = $drawer['expenses'];
                    $data['cash_accounts']   = $drawer['accounts'];
                } elseif ($includeDrawer) {
                    $drawer                  = $this->getDrawerFigures($start, $end, $employeeId);
                    $data['drawer_cash']     = ['total' => $drawer['total']];
                    $data['cash_in']         = $drawer['cash_in'];
                    $data['cash_receivings'] = $drawer['receivings'];
                    $data['cash_expenses']   = $drawer['expenses'];
                }

                return $data;
            } finally {
                try {
                    $this->dropTemporaryTables([
                        'sales_items_taxes_temp',
                        'sales_payments_temp',
                        'sales_paid_lines_temp',
                        'sumpay_taxes_temp',
                        'sumpay_items_temp',
                        'sumpay_payments_temp',
                    ]);
                } finally {
                    $snapshot->drop();
                }
            }
        });
    }

    /**
     * Returns chart labels and completed sale totals through the current timestamp.
     *
     * @return array{labels: list<string>, values: list<float>} Chart buckets, including empty buckets.
     */
    public function getGraphData(string $period, DateTimeImmutable $now): array
    {
        return $this->withTimestampReportBoundaries(function () use ($period, $now): array {
            if (! in_array($period, ['hour', 'day', 'week', 'month', 'year'], true)) {
                $period = 'day';
            }

            $buckets     = $this->getGraphBuckets($period, $now);
            $valueTotals = array_fill_keys(array_column($buckets, 'key'), '0');
            $start       = $buckets[0]['start'];
            $inputs      = $this->getSalesInputs($start, $now);
            $grouping    = $period === 'hour' ? 'hour' : 'day';
            $rows        = $this->salesTotals->getTotals($inputs['start_date'], $inputs['end_date'], $grouping);

            foreach ($rows as $row) {
                if ($period === 'hour') {
                    $key = substr($row['sale_hour'], 11, 2);
                } else {
                    $saleDate = new DateTimeImmutable($row['sale_date'], new DateTimeZone(date_default_timezone_get()));
                    $key      = $this->getGraphBucketKey($period, $saleDate);
                }

                if (array_key_exists($key, $valueTotals)) {
                    $valueTotals[$key] = bcadd($valueTotals[$key], (string) $row['total'], max(2, totals_decimals()));
                }
            }

            return [
                'labels' => array_column($buckets, 'label'),
                'values' => array_map('floatval', array_values($valueTotals)),
            ];
        });
    }

    /**
     * Runs report queries with timestamp bounds, then restores the configured date mode.
     *
     * @param callable(): mixed $callback Report calculation to run with timestamp filtering.
     */
    private function withTimestampReportBoundaries(callable $callback): mixed
    {
        $settings                                             = config(OSPOS::class)->settings;
        $hadDateMode                                          = array_key_exists('date_or_time_format', $settings);
        $savedDateMode                                        = $settings['date_or_time_format'] ?? null;
        config(OSPOS::class)->settings['date_or_time_format'] = 'H:i:s';

        try {
            return $callback();
        } finally {
            if ($hadDateMode) {
                config(OSPOS::class)->settings['date_or_time_format'] = $savedDateMode;
            } else {
                unset(config(OSPOS::class)->settings['date_or_time_format']);
            }
        }
    }

    /**
     * Returns the per-sale total and saved pound total for a date range.
     *
     * @return array{total: float, lbp_total: int|null} Sales total and saved pound total.
     */
    private function getSalesSummary(DateTimeImmutable $start, DateTimeImmutable $end): array
    {
        $inputs  = $this->getSalesInputs($start, $end);
        $summary = $this->salesTotals->getTotals($inputs['start_date'], $inputs['end_date']);
        $lbpRows = $this->summarySales->get_lbp_totals($inputs, false);

        return [
            'total'     => (float) ($summary[0]['total'] ?? 0),
            'lbp_total' => complete_lbp_total($lbpRows[0] ?? null),
        ];
    }

    /**
     * Returns the cash payment, cash receiving, and cash expense parts of the period's drawer total.
     * The whole is the sum of the accounts read here, so a sale saved during the report cannot make the two disagree.
     *
     * @return array{total: float, cash_in: array{total: float}, receivings: array{total: float}, expenses: array{total: float}, accounts: list<array<string, mixed>>} Dollar-only drawer total, its three checkable parts, and the same figures per account.
     */
    private function getDrawerFigures(DateTimeImmutable $start, DateTimeImmutable $end, ?int $employeeId = null): array
    {
        $accounts   = $this->getDrawerAccountFigures($start, $end, $employeeId);
        $cashSales  = round(array_sum(array_column($accounts, 'cash_in')), 8);
        $receivings = round(array_sum(array_column($accounts, 'receivings')), 8);
        $expenses   = round(array_sum(array_column($accounts, 'expenses')), 8);

        return [
            'total'      => round($cashSales - $receivings - $expenses, 8),
            'cash_in'    => ['total' => $cashSales],
            'receivings' => ['total' => $receivings],
            'expenses'   => ['total' => $expenses],
            'accounts'   => $accounts,
        ];
    }

    /**
     * Returns cash activity grouped by the employee saved on each source record.
     *
     * Sale payments are attributed through sales.employee_id, not sales_payments.employee_id.
     * The receiving report's temporary rows and employee join keep this calculation on the same
     * VAT-inclusive receiving values as the existing drawer total.
     *
     * @return list<array{id: int|null, name: string, username: string|null, total: float, cash_in: float, receivings: float, expenses: float}> Account totals and their drawer parts.
     */
    private function getDrawerAccountFigures(DateTimeImmutable $start, DateTimeImmutable $end, ?int $employeeId = null): array
    {
        $cashLabels = $this->getLocalizedCashLabels('Sales.php');
        $groups     = [
            'cash_in'    => $this->getCashSalesByEmployee($start, $end, $employeeId),
            'receivings' => $this->getCashReceivingsByEmployee($start, $end, $employeeId),
            'expenses'   => $this->getCashExpensesByEmployee($start, $end, $employeeId),
        ];
        $employeeIds = [];

        foreach ($groups as $rows) {
            foreach ($rows as $row) {
                $employeeId = (int) ($row['employee_id'] ?? 0);
                if ($employeeId > 0) {
                    $employeeIds[$employeeId] = $employeeId;
                }
            }
        }

        $employees = $this->getDrawerEmployeeDetails(array_values($employeeIds));
        $accounts  = [];

        foreach ($groups as $part => $rows) {
            $partCashLabels = $part === 'expenses'
                ? array_values(array_unique(array_merge($cashLabels, $this->getLocalizedCashLabels('Expenses.php'))))
                : $cashLabels;

            foreach ($rows as $row) {
                if (! $this->isCashPaymentType((string) ($row['payment_type'] ?? ''), $partCashLabels)) {
                    continue;
                }

                $employeeId = (int) ($row['employee_id'] ?? 0);
                $hasAccount = $employeeId > 0 && isset($employees[$employeeId]);
                $accountKey = $hasAccount ? 'employee:' . $employeeId : 'unknown';

                $accounts[$accountKey] ??= [
                    'id'         => $hasAccount ? $employeeId : null,
                    'name'       => $hasAccount ? $employees[$employeeId]['name'] : lang('Reports.overview_unknown_account'),
                    'username'   => $hasAccount ? $employees[$employeeId]['username'] : null,
                    'total'      => 0.0,
                    'cash_in'    => 0.0,
                    'receivings' => 0.0,
                    'expenses'   => 0.0,
                ];
                $accounts[$accountKey][$part] += (float) $row['amount'];
            }
        }

        $duplicateNames = [];

        foreach ($accounts as $account) {
            if ($account['id'] !== null) {
                $nameKey                  = strtolower($account['name']);
                $duplicateNames[$nameKey] = ($duplicateNames[$nameKey] ?? 0) + 1;
            }
        }

        foreach ($accounts as &$account) {
            $account['total'] = $account['cash_in'] - $account['receivings'] - $account['expenses'];
            if ($account['id'] !== null && ($duplicateNames[strtolower($account['name'])] ?? 0) < 2) {
                $account['username'] = null;
            }
        }
        unset($account);

        usort($accounts, static fn (array $left, array $right): int => strnatcasecmp($left['name'], $right['name']));

        return array_values($accounts);
    }

    /**
     * Returns completed sale payments grouped by the cashier saved on the sale and payment type.
     *
     * @return list<array{employee_id: int|null, payment_type: string|null, amount: float|string|null}>
     */
    private function getCashSalesByEmployee(DateTimeImmutable $start, DateTimeImmutable $end, ?int $employeeId = null): array
    {
        $builder = $this->db->table('sales AS sales');
        $builder->select('sales.employee_id, sales_payments.payment_type, SUM(sales_payments.payment_amount - sales_payments.cash_refund) AS amount');
        $builder->join('sales_payments AS sales_payments', 'sales.sale_id = sales_payments.sale_id', 'left');
        $builder->where('sales.sale_status', COMPLETED);
        $builder->whereIn('sales.sale_type', [SALE_TYPE_POS, SALE_TYPE_INVOICE, SALE_TYPE_RETURN]);
        $builder->where($this->getDateCondition('sales.sale_time', $start, $end), null, false);
        if ($employeeId !== null) {
            $builder->where('sales.employee_id', $employeeId);
        }
        $builder->groupBy(['sales.employee_id', 'sales_payments.payment_type']);

        return $builder->get()->getResultArray();
    }

    /**
     * Returns VAT-inclusive receiving amounts grouped by employee and payment type, from the Detailed Receivings report rows.
     *
     * @return list<array{employee_id: int|null, payment_type: string|null, amount: float|string|null}>
     */
    private function getCashReceivingsByEmployee(DateTimeImmutable $start, DateTimeImmutable $end, ?int $employeeId = null): array
    {
        $this->dropTemporaryTables(['receivings_items_temp']);
        $this->detailedReceivings->create([
            'start_date'     => $this->formatReportBoundary($start),
            'end_date'       => $this->formatReportBoundary($end),
            'location_id'    => 'all',
            'receiving_type' => 'all',
            'definition_ids' => [],
        ]);

        $builder = $this->db->table('receivings_items_temp AS receivings_items_temp');
        $builder->select('receivings_items_temp.employee_id, receivings_items_temp.payment_type, SUM(receivings_items_temp.total) AS amount');
        $builder->join('people AS employee', 'receivings_items_temp.employee_id = employee.person_id');
        if ($employeeId !== null) {
            $builder->where('receivings_items_temp.employee_id', $employeeId);
        }
        $builder->groupBy(['receivings_items_temp.employee_id', 'receivings_items_temp.payment_type']);

        return $builder->get()->getResultArray();
    }

    /**
     * Returns non-deleted expenses grouped by saved employee and payment type.
     *
     * @return list<array{employee_id: int|null, payment_type: string|null, amount: float|string|null}>
     */
    private function getCashExpensesByEmployee(DateTimeImmutable $start, DateTimeImmutable $end, ?int $employeeId = null): array
    {
        $builder = $this->db->table('expenses');
        $builder->select('employee_id, payment_type, SUM(amount) AS amount');
        $builder->where('deleted', 0);
        $builder->where($this->getDateCondition('date', $start, $end), null, false);
        if ($employeeId !== null) {
            $builder->where('employee_id', $employeeId);
        }
        $builder->groupBy(['employee_id', 'payment_type']);

        return $builder->get()->getResultArray();
    }

    /**
     * Loads one name and username lookup for all employees with a cash record.
     * Deleted employees stay present because their records must remain attributable.
     *
     * @param list<int> $employeeIds Employee IDs found in the grouped cash queries.
     *
     * @return array<int, array{name: string, username: string}>
     */
    private function getDrawerEmployeeDetails(array $employeeIds): array
    {
        if ($employeeIds === []) {
            return [];
        }

        $rows = $this->db->table('employees AS employee')
            ->select('employee.person_id AS id, CONCAT_WS(" ", people.first_name, people.last_name) AS name, employee.username')
            ->join('people AS people', 'people.person_id = employee.person_id', 'left')
            ->whereIn('employee.person_id', $employeeIds)
            ->get()
            ->getResultArray();
        $employees = [];

        foreach ($rows as $row) {
            $name     = trim(html_entity_decode((string) ($row['name'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $username = trim(html_entity_decode((string) ($row['username'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($name !== '') {
                $employees[(int) $row['id']] = [
                    'name'     => $name,
                    'username' => $username,
                ];
            }
        }

        return $employees;
    }

    /**
     * Returns sale payments with cash labels merged under the current language's cash label.
     *
     * @return array<string, array{total: float}> Dollar payment amounts by label.
     */
    private function getPaymentTotals(DateTimeImmutable $start, DateTimeImmutable $end): array
    {
        $this->dropTemporaryTables(['sumpay_taxes_temp', 'sumpay_items_temp', 'sumpay_payments_temp']);
        $payments   = [];
        $cashLabel  = trim((string) lang('Sales.cash'));
        $cashLabels = $this->getLocalizedCashLabels('Sales.php');

        foreach ($this->summaryPayments->getData($this->getSalesInputs($start, $end)) as $row) {
            if ($row['trans_group'] != lang('Reports.trans_payments')) {
                continue;
            }

            $amount      = (float) $row['trans_amount'];
            $paymentType = (string) $row['trans_type'];

            if ($this->isCashPaymentType($paymentType, $cashLabels)) {
                $paymentType = $cashLabel;
            }

            $payments[$paymentType] ??= ['total' => 0.0];
            $payments[$paymentType]['total'] += $amount;
        }

        return $payments;
    }

    /**
     * Checks whether a payment type matches one of the localized cash labels after trimming whitespace.
     *
     * @param string       $paymentType Payment label saved with the transaction.
     * @param list<string> $cashLabels  Cash labels loaded from installed languages.
     *
     * @return bool Whether the label matches a localized cash label.
     */
    private function isCashPaymentType(string $paymentType, array $cashLabels): bool
    {
        return in_array(trim($paymentType), $cashLabels, true);
    }

    /**
     * Loads and trims the cash label from each installed language file.
     *
     * @param string $languageFileName Language file name, such as Sales.php or Expenses.php.
     *
     * @return list<string> Distinct non-empty cash labels.
     */
    private function getLocalizedCashLabels(string $languageFileName): array
    {
        if (isset($this->localizedCashLabels[$languageFileName])) {
            return $this->localizedCashLabels[$languageFileName];
        }

        $labels = [];

        foreach (glob(APPPATH . 'Language/*/' . $languageFileName) ?: [] as $languagePath) {
            $language = require $languagePath;
            $label    = $language['cash'] ?? null;

            if (is_string($label) && trim($label) !== '') {
                $labels[] = trim($label);
            }
        }

        $this->localizedCashLabels[$languageFileName] = array_values(array_unique($labels));

        return $this->localizedCashLabels[$languageFileName];
    }

    /**
     * Counts completed sales or returns in a period using the report date and sale type rules.
     *
     * @param list<int> $saleTypes Sale types to count.
     */
    private function getSaleCount(DateTimeImmutable $start, DateTimeImmutable $end, array $saleTypes): int
    {
        $builder = $this->db->table('sales AS sales');
        $builder->select('COUNT(DISTINCT sales.sale_id) AS sale_count');
        $builder->join('sales_items AS sales_items', 'sales_items.sale_id = sales.sale_id', 'inner');
        $builder->where('sales.sale_status', COMPLETED);
        $builder->whereIn('sales.sale_type', $saleTypes);
        $builder->where($this->getDateCondition('sales.sale_time', $start, $end));

        return (int) $builder->get()->getRow()->sale_count;
    }

    /**
     * Returns the VAT-inclusive total for every receiving and merchant return in the date range.
     * Reading the temporary report rows directly keeps records whose employee or supplier details are missing.
     */
    private function getReceivingTotal(DateTimeImmutable $start, DateTimeImmutable $end): float
    {
        $this->dropTemporaryTables(['receivings_items_temp']);
        $this->detailedReceivings->create([
            'start_date'     => $this->formatReportBoundary($start),
            'end_date'       => $this->formatReportBoundary($end),
            'location_id'    => 'all',
            'receiving_type' => 'all',
            'definition_ids' => [],
        ]);

        $row = $this->db->table('receivings_items_temp')
            ->select('SUM(total) AS total')
            ->get()
            ->getRow();

        return (float) ($row->total ?? 0);
    }

    /**
     * Returns all non-deleted expenses in the date range, regardless of payment type.
     */
    private function getExpenseTotal(DateTimeImmutable $start, DateTimeImmutable $end): float
    {
        $row = $this->db->table('expenses')
            ->select('SUM(amount) AS total')
            ->where('deleted', 0)
            ->where($this->getDateCondition('date', $start, $end), null, false)
            ->get()
            ->getRow();

        return (float) ($row->total ?? 0);
    }

    /**
     * Formats drawer account values and assigns rounding pennies so their displayed cash totals match the drawer.
     *
     * @param list<array{id: int|null, name: string, username: string|null, total: float, cash_in: float, receivings: float, expenses: float}> $accounts Raw account drawer figures.
     *
     * @return list<array{id: int|null, name: string, username: string|null, total: string, cash_in: string, receivings: string, expenses: string}> Formatted account figures.
     */
    public function formatDrawerAccounts(array $accounts, float $drawerTotal): array
    {
        if ($accounts === []) {
            return [];
        }

        $decimals   = max(0, (int) (config(OSPOS::class)->settings['currency_decimals'] ?? 0));
        $scale      = 10 ** $decimals;
        $minor      = [];
        $remainders = [];

        foreach ($accounts as $index => $account) {
            $scaled             = (float) $account['total'] * $scale;
            $minor[$index]      = (int) round($scaled, 0, PHP_ROUND_HALF_UP);
            $remainders[$index] = $scaled - $minor[$index];
        }

        $difference = (int) round($drawerTotal * $scale, 0, PHP_ROUND_HALF_UP) - array_sum($minor);
        if ($difference !== 0) {
            $direction = $difference > 0 ? 1 : -1;
            $indexes   = array_keys($accounts);
            usort($indexes, static fn (int $left, int $right): int => $direction > 0
                    ? $remainders[$right] <=> $remainders[$left]
                    : $remainders[$left] <=> $remainders[$right]);

            for ($step = 0; $step < abs($difference); $step++) {
                $minor[$indexes[$step % count($indexes)]] += $direction;
            }
        }

        $formatted = [];

        foreach ($accounts as $index => $account) {
            $formatted[] = [
                'id'         => $account['id'],
                'name'       => $account['name'],
                'username'   => $account['username'] ?? null,
                'total'      => to_currency(number_format($minor[$index] / $scale, $decimals, '.', '')),
                'cash_in'    => to_currency((string) $account['cash_in']),
                'receivings' => to_currency((string) $account['receivings']),
                'expenses'   => to_currency((string) $account['expenses']),
            ];
        }

        return $formatted;
    }

    /**
     * Returns all zero-filled date buckets for the selected chart period.
     *
     * @return list<array{key: string, label: string, start: DateTimeImmutable}> Chart buckets.
     */
    private function getGraphBuckets(string $period, DateTimeImmutable $now): array
    {
        $today   = $now->setTime(0, 0);
        $periods = [
            'hour' => [
                'count'        => 24,
                'first'        => $today,
                'step'         => 'hours',
                'key_format'   => 'H',
                'label_format' => 'H',
            ],
            'day' => [
                'count'        => 30,
                'first'        => $today->modify('-29 days'),
                'step'         => 'days',
                'key_format'   => 'Y-m-d',
                'label_format' => 'd/m',
            ],
            'week' => [
                'count'        => 12,
                'first'        => $today->modify('monday this week')->modify('-11 weeks'),
                'step'         => 'weeks',
                'key_format'   => 'Y-m-d',
                'label_format' => 'd/m',
            ],
            'month' => [
                'count'        => 12,
                'first'        => $today->modify('first day of this month')->modify('-11 months'),
                'step'         => 'months',
                'key_format'   => 'Y-m',
                'label_format' => null,
            ],
            'year' => [
                'count'        => 5,
                'first'        => $today->setDate((int) $today->format('Y') - 4, 1, 1),
                'step'         => 'years',
                'key_format'   => 'Y',
                'label_format' => 'Y',
            ],
        ];
        $description = $periods[$period] ?? $periods['year'];
        $buckets     = [];

        for ($index = 0; $index < $description['count']; $index++) {
            $start = $description['first']->modify('+' . $index . ' ' . $description['step']);
            $label = $period === 'month'
                ? lang('Calendar.' . strtolower($start->format('F'))) . ' ' . $start->format('Y')
                : $start->format($description['label_format']);

            $buckets[] = [
                'key'   => $start->format($description['key_format']),
                'label' => $label,
                'start' => $start,
            ];
        }

        return $buckets;
    }

    /**
     * Returns the chart bucket key for a daily Summary Sales row.
     */
    private function getGraphBucketKey(string $period, DateTimeImmutable $saleDate): string
    {
        if ($period === 'week') {
            return $saleDate->modify('monday this week')->format('Y-m-d');
        }

        return $saleDate->format(match ($period) {
            'month' => 'Y-m',
            'year'  => 'Y',
            default => 'Y-m-d',
        });
    }

    /**
     * Returns Summary Sales filters for all stock locations and completed sales and returns.
     *
     * @return array{start_date: string, end_date: string, sale_type: string, location_id: string} Report filters.
     */
    private function getSalesInputs(DateTimeImmutable $start, DateTimeImmutable $end): array
    {
        return [
            'start_date'  => $this->formatReportBoundary($start),
            'end_date'    => $this->formatReportBoundary($end),
            'sale_type'   => 'complete',
            'location_id' => 'all',
        ];
    }

    /**
     * Builds an escaped date range condition for a report column and the configured date mode.
     *
     * Date-only mode compares calendar dates; timestamp mode compares the full formatted boundaries.
     */
    private function getDateCondition(string $column, DateTimeImmutable $start, DateTimeImmutable $end): string
    {
        $startDate = $this->db->escape($this->formatReportBoundary($start));
        $endDate   = $this->db->escape($this->formatReportBoundary($end));

        return empty(config(OSPOS::class)->settings['date_or_time_format'])
            ? "DATE({$column}) BETWEEN {$startDate} AND {$endDate}"
            : "{$column} BETWEEN {$startDate} AND {$endDate}";
    }

    /**
     * Formats a date bound the same way the existing reports expect it.
     */
    private function formatReportBoundary(DateTimeImmutable $dateTime): string
    {
        return empty(config(OSPOS::class)->settings['date_or_time_format'])
            ? $dateTime->format('Y-m-d')
            : $dateTime->format('Y-m-d H:i:s');
    }

    /**
     * Drops report temporary tables before the next report query on this database connection.
     *
     * @param list<string> $tableNames Names without the configured database prefix.
     */
    private function dropTemporaryTables(array $tableNames): void
    {
        foreach ($tableNames as $tableName) {
            $this->db->query('DROP TEMPORARY TABLE IF EXISTS ' . $this->db->prefixTable($tableName));
        }
    }
}
