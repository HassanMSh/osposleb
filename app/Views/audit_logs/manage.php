<?php
/**
 * Read-only audit log for the administrator (#389).
 *
 * @var array{start:string, end:string, employee_id:int|null, record_type:string|null} $filters
 * @var list<array<string, mixed>>                                                     $rows
 * @var int                                                                            $total
 * @var int                                                                            $page
 * @var int                                                                            $pages
 * @var array<int, string>                                                             $employees
 * @var array<int, string>                                                             $names
 * @var list<string>                                                                   $record_types
 * @var bool                                                                           $right_to_left
 * @var int|null                                                                       $item_id
 * @var string|null                                                                    $item_history_name
 */

use App\Libraries\Audit_log_format;

$page_link = static function (int $target) use ($filters, $item_id): string {
    $query = $item_id === null
        ? [
            'start_date'  => $filters['start'],
            'end_date'    => $filters['end'],
            'employee_id' => $filters['employee_id'] ?? '',
            'record_type' => $filters['record_type'] ?? '',
            'page'        => $target,
        ]
        : ['item_id' => $item_id, 'page' => $target];

    return site_url('audit_logs') . '?' . http_build_query($query);
};
?>

<?= view('partial/header') ?>

<div class="audit-log">
    <h3 class="audit-log-title"><?= esc(lang('Audit_logs.title')) ?></h3>
    <p class="text-muted"><?= esc(lang('Audit_logs.read_only_note')) ?></p>

    <?php if ($item_id !== null) { ?>
        <h4><?= esc(lang('Audit_logs.item_history')) ?> <bdi dir="auto"><?= esc($item_history_name ?? (string) $item_id) ?></bdi></h4>
        <p class="text-muted"><?= esc(lang('Audit_logs.all_dates')) ?></p>
        <p><a href="<?= esc(site_url('audit_logs'), 'attr') ?>"><?= esc(lang('Audit_logs.show_all_lines')) ?></a></p>
    <?php } ?>

    <?php if ($item_id === null) { ?>
    <form method="get" action="<?= esc(site_url('audit_logs'), 'attr') ?>" class="form-inline audit-log-filters">
        <div class="form-group">
            <label for="audit_start_date"><?= esc(lang('Audit_logs.from')) ?></label>
            <input type="date" class="form-control input-sm" id="audit_start_date" name="start_date" value="<?= esc($filters['start'], 'attr') ?>">
        </div>
        <div class="form-group">
            <label for="audit_end_date"><?= esc(lang('Audit_logs.to')) ?></label>
            <input type="date" class="form-control input-sm" id="audit_end_date" name="end_date" value="<?= esc($filters['end'], 'attr') ?>">
        </div>
        <div class="form-group">
            <label for="audit_employee_id"><?= esc(lang('Audit_logs.employee')) ?></label>
            <select class="form-control input-sm" id="audit_employee_id" name="employee_id">
                <option value=""><?= esc(lang('Audit_logs.everyone')) ?></option>
                <?php foreach ($employees as $employee_id => $name) { ?>
                    <option value="<?= (int) $employee_id ?>"<?= $filters['employee_id'] === (int) $employee_id ? ' selected' : '' ?>><?= esc($name) ?></option>
                <?php } ?>
            </select>
        </div>
        <div class="form-group">
            <label for="audit_record_type"><?= esc(lang('Audit_logs.record')) ?></label>
            <select class="form-control input-sm" id="audit_record_type" name="record_type">
                <option value=""><?= esc(lang('Audit_logs.everything')) ?></option>
                <?php foreach ($record_types as $record_type) { ?>
                    <option value="<?= esc($record_type, 'attr') ?>"<?= $filters['record_type'] === $record_type ? ' selected' : '' ?>><?= esc(Audit_log_format::word('record', $record_type)) ?></option>
                <?php } ?>
            </select>
        </div>
        <button type="submit" class="btn btn-primary btn-sm"><?= esc(lang('Audit_logs.show')) ?></button>
    </form>
    <?php } ?>

    <p class="audit-log-count"><?= esc(lang('Audit_logs.line_count', [$total])) ?></p>

    <?php if ($rows === []) { ?>
        <p class="audit-log-empty"><?= esc(lang('Audit_logs.no_lines')) ?></p>
    <?php } else { ?>
        <div class="table-responsive">
            <table class="table table-striped table-condensed audit-log-table">
                <thead>
                    <tr>
                        <th><?= esc(lang('Audit_logs.time')) ?></th>
                        <th><?= esc(lang('Audit_logs.employee')) ?></th>
                        <th><?= esc(lang('Audit_logs.pc')) ?></th>
                        <th><?= esc(lang('Audit_logs.action')) ?></th>
                        <th><?= esc(lang('Audit_logs.record')) ?></th>
                        <th><?= esc(lang('Audit_logs.details')) ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $row) { ?>
                        <tr class="audit-log-row audit-log-action-<?= esc((string) $row['action'], 'attr') ?>">
                            <td class="audit-log-time"><bdi dir="ltr"><?= esc((string) $row['created_at']) ?></bdi></td>
                            <td><bdi dir="auto"><?= esc((string) $row['employee_name']) ?></bdi></td>
                            <td><bdi dir="ltr"><?= esc((string) ($row['ip_address'] ?? '—')) ?></bdi></td>
                            <td><?= esc(Audit_log_format::word('action', (string) $row['action'])) ?></td>
                            <td><?= esc(Audit_log_format::word('record', (string) $row['record_type'])) ?><?= (int) $row['record_id'] > 0 ? ' <bdi dir="ltr">' . esc((string) $row['record_id']) . '</bdi>' : '' ?></td>
                            <td class="audit-log-details">
                                <?php foreach (Audit_log_format::describe($row['old_values'], $row['new_values'], $names, $right_to_left) as $line) { ?>
                                    <div><bdi dir="auto"><?= esc($line) ?></bdi></div>
                                <?php } ?>
                            </td>
                        </tr>
                    <?php } ?>
                </tbody>
            </table>
        </div>
    <?php } ?>

    <?php if ($pages > 1) { ?>
        <nav class="audit-log-pages">
            <?php if ($page > 1) { ?>
                <a class="btn btn-default btn-sm" href="<?= esc($page_link($page - 1), 'attr') ?>"><?= esc(lang('Audit_logs.newer')) ?></a>
            <?php } ?>
            <span><?= esc(lang('Audit_logs.page_of', [$page, $pages])) ?></span>
            <?php if ($page < $pages) { ?>
                <a class="btn btn-default btn-sm" href="<?= esc($page_link($page + 1), 'attr') ?>"><?= esc(lang('Audit_logs.older')) ?></a>
            <?php } ?>
        </nav>
    <?php } ?>
</div>

<?= view('partial/footer') ?>
