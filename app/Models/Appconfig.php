<?php

namespace App\Models;

use CodeIgniter\Database\ResultInterface;
use CodeIgniter\Model;
use Config\OSPOS;
use ReflectionException;
use Throwable;

/**
 * Appconfig class
 */
class Appconfig extends Model
{
    protected $table            = 'app_config';
    protected $primaryKey       = 'key';
    protected $useAutoIncrement = false;
    protected $useSoftDeletes   = false;

    /**
     * True while batch_save runs, so each save leaves the cache refresh to the end of the batch.
     */
    private bool $in_batch = false;

    protected $allowedFields = [
        'key',
        'value',
    ];

    /**
     * Checks to see if a given configuration exists in the database.
     *
     * @param string $key Key name to be searched.
     *
     * @return bool True if the key is found in the database or false if it does not exist.
     */
    public function exists(string $key): bool
    {
        $builder = $this->db->table('app_config');
        $builder->where('key', $key);

        return $builder->get()->getNumRows() === 1;
    }

    /**
     * Get all OpenSourcePOS configuration values from the database.
     */
    public function get_all(): ResultInterface
    {
        $builder = $this->db->table('app_config');
        $builder->orderBy('key', 'asc');

        return $builder->get();
    }

    public function get_value(string $key, string $default = ''): string
    {
        $builder = $this->db->table('app_config');
        $query   = $builder->getWhere(['key' => $key], 1);

        if ($query->getNumRows() === 1) {
            return $query->getRow()->value;
        }

        return $default;
    }

    /**
     * Calls the parent save() from BaseModel and updates the cached reference.
     *
     * @param array|object $data
     *
     * @return bool true when the save was successful and false if the save failed.
     *
     * @throws ReflectionException
     */
    public function save($data): bool
    {
        $data      = is_object($data) ? get_object_vars($data) : $data;
        $key       = array_keys($data)[0];
        $value     = $data[$key];
        $save_data = ['key' => $key, 'value' => $value];
        $old_row   = $this->db->table('app_config')->where('key', $key)->get()->getRowArray();
        $changed   = $old_row === null || $this->normalize_value($old_row['value']) !== $this->normalize_value($value);
        $depth     = $this->begin_audit_transaction();
        if ($depth === false) {
            return false;
        }

        try {
            $success = parent::save($save_data);
            if ($success && $changed) {
                $success = $this->write_setting_audit((string) $key, $old_row['value'] ?? null, $value, 'edit');
            }
        } catch (Throwable $exception) {
            log_message('error', 'Settings save failed: ' . $exception->getMessage());
            $success = false;
        }

        if (! $success || ! $this->finish_audit_transaction($depth)) {
            $this->rollback_audit_transaction($depth);

            return false;
        }

        // A batch refreshes the cache once after it commits; a single save refreshes it now, as before.
        if (! $this->in_batch) {
            config(OSPOS::class)->update_settings();
        }

        return true;
    }

    /**
     * @throws ReflectionException
     */
    public function batch_save(array $data): bool
    {
        $success        = true;
        $this->in_batch = true;

        try {
            $this->db->transStart();

            foreach ($data as $key => $value) {
                $success &= $this->save([$key => $value]);
            }

            $this->db->transComplete();

            $success &= $this->db->transStatus();
        } finally {
            $this->in_batch = false;
        }

        // Values of a batch that was rolled back never reach the cache (#392).
        if ($success) {
            config(OSPOS::class)->update_settings();
        }

        return (bool) $success;
    }

    /**
     * Deletes a row from the Appconfig table given the name of the setting to delete.
     *
     * @param ?string $id    The field name to be deleted in the Appconfig table.
     * @param bool    $purge A hard delete is conducted if true and soft delete on false.
     *
     * @return bool Result of the delete operation.
     */
    public function delete($id = null, bool $purge = false): bool
    {
        $old_row = $this->db->table('app_config')->where('key', $id)->get()->getRowArray();
        if ($old_row === null) {
            return true;
        }

        $depth = $this->begin_audit_transaction();
        if ($depth === false) {
            return false;
        }

        $success = $this->db->table('app_config')->delete(['key' => $id]);
        if ($success) {
            $success = $this->write_setting_audit((string) $id, $old_row['value'], null, 'delete');
        }

        if (! $success || ! $this->finish_audit_transaction($depth)) {
            $this->rollback_audit_transaction($depth);

            return false;
        }

        config(OSPOS::class)->update_settings();

        return true;
    }

    public function delete_all(): bool    // TODO: This function is never used in the code. Consider removing it.
    {
        $rows  = $this->db->table('app_config')->get()->getResultArray();
        $depth = $this->begin_audit_transaction();
        if ($depth === false) {
            return false;
        }

        $success = $this->db->table('app_config')->emptyTable();

        foreach ($rows as $row) {
            if ($success && ! $this->write_setting_audit((string) $row['key'], $row['value'], null, 'delete')) {
                $success = false;
            }
        }

        if (! $success || ! $this->finish_audit_transaction($depth)) {
            $this->rollback_audit_transaction($depth);

            return false;
        }

        config(OSPOS::class)->update_settings();

        return true;
    }

    /**
     * Writes a changed setting without retaining password, API key, token or secret values.
     */
    private function write_setting_audit(string $key, mixed $old_value, mixed $new_value, string $action): bool
    {
        $employee_id = (int) (session()->get('person_id') ?? 0);
        if ($employee_id < 1) {
            return true;
        }

        if (preg_match('/pass(word)?|pwd|api[_-]?key|token|secret|credential/i', $key) === 1) {
            $old = ['secret_changed' => []];
            $new = ['secret_changed' => [$key]];
        } else {
            $old = $old_value === null ? null : [$key => $old_value];
            $new = $new_value === null ? null : [$key => $new_value];
        }

        return (new Audit_log($this->db))->insert([
            'employee_id' => $employee_id,
            'action'      => $action,
            'record_type' => 'settings',
            'record_id'   => 0,
            'old_values'  => $old,
            'new_values'  => $new,
        ]);
    }

    /**
     * Normalizes database and posted scalar values for a no-op comparison.
     */
    private function normalize_value(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return $value === null ? '' : (string) $value;
    }

    /**
     * Starts an audit transaction or a savepoint inside the caller's batch transaction.
     */
    private function begin_audit_transaction(): false|int
    {
        $depth = $this->db->transDepth;
        if ($depth === 0) {
            return $this->db->transBegin() ? 0 : false;
        }

        return $this->db->query('SAVEPOINT appconfig_audit_save') ? $depth : false;
    }

    private function finish_audit_transaction(int $depth): bool
    {
        return $depth === 0 ? $this->db->transCommit() : (bool) $this->db->query('RELEASE SAVEPOINT appconfig_audit_save');
    }

    private function rollback_audit_transaction(int $depth): void
    {
        if ($depth === 0) {
            $this->db->transRollback();
        } else {
            $this->db->query('ROLLBACK TO SAVEPOINT appconfig_audit_save');
            $this->db->query('RELEASE SAVEPOINT appconfig_audit_save');
        }
    }

    /**
     * @throws ReflectionException
     */
    public function acquire_next_invoice_sequence(bool $save = true): string
    {
        $config    = config(OSPOS::class)->settings;
        $last_used = (int) $config['last_used_invoice_number'] + 1;

        if ($save) {
            $this->save(['last_used_invoice_number' => $last_used]);
        }

        return $last_used;
    }

    /**
     * @throws ReflectionException
     */
    public function acquire_next_quote_sequence(bool $save = true): string
    {
        $config    = config(OSPOS::class)->settings;
        $last_used = (int) $config['last_used_quote_number'] + 1;

        if ($save) {
            $this->save(['last_used_quote_number' => $last_used]);
        }

        return $last_used;
    }

    /**
     * @throws ReflectionException
     */
    public function acquire_next_work_order_sequence(bool $save = true): string
    {
        $config    = config(OSPOS::class)->settings;
        $last_used = (int) $config['last_used_work_order_number'] + 1;

        if ($save) {
            $this->save(['last_used_work_order_number' => $last_used]);
        }

        return $last_used;
    }
}
