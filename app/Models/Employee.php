<?php

namespace App\Models;

use CodeIgniter\Database\ResultInterface;
use CodeIgniter\Session\Session;
use Config\ShopLockdown;

/**
 * Employee class
 *
 * @property Session session
 */
class Employee extends Person
{
    public const SESSION_TOKEN_KEY  = 'active_login_token';
    public const LOGIN_SESSION_KEYS = [
        'person_id',
        self::SESSION_TOKEN_KEY,
        'last_use',
        'login_cookie',
        'pending_login',
        'sales_employee',
    ];

    public Session $session;
    private ?string $save_failure_reason = null;
    protected $table                     = 'Employees';
    protected $primaryKey                = 'person_id';
    protected $useAutoIncrement          = false;
    protected $useSoftDeletes            = false;
    protected $allowedFields             = [
        'username',
        'password',
        'deleted',
        'hashversion',
        'language',
        'language_code',
    ];

    public function __construct()
    {
        parent::__construct();
        $this->session = session();
    }

    /**
     * Determines if a given person_id is an employee
     */
    public function exists(int $person_id): bool
    {
        $builder = $this->db->table('employees');
        $builder->join('people', 'people.person_id = employees.person_id');
        $builder->where('employees.person_id', $person_id);

        return $builder->get()->getNumRows() == 1;    // TODO: ===
    }

    public function username_exists(int $employee_id, string $username): bool
    {
        $builder = $this->db->table('employees');
        $builder->where('employees.username', $username);
        $builder->where('employees.person_id <>', $employee_id);

        return $builder->get()->getNumRows() == 1;    // TODO: ===
    }

    /**
     * Gets total of rows
     */
    public function get_total_rows(): int
    {
        $builder = $this->db->table('employees');
        $builder->where('deleted', 0);

        return $builder->countAllResults();
    }

    /**
     * Returns all the employees
     */
    public function get_all(int $limit = 10000, int $offset = 0): ResultInterface
    {
        $builder = $this->db->table('employees');
        $builder->where('deleted', 0);
        $builder->join('people', 'employees.person_id = people.person_id');
        $builder->orderBy('last_name', 'asc');
        $builder->limit($limit);
        $builder->offset($offset);

        return $builder->get();
    }

    /**
     * Gets information about a particular employee
     */
    public function get_info(int $person_id): object
    {
        $builder = $this->db->table('employees');
        $builder->join('people', 'people.person_id = employees.person_id');
        $builder->where('employees.person_id', $person_id);
        $query = $builder->get();

        if ($query->getNumRows() == 1) {    // TODO: ===
            return $query->getRow();
        }

        // Get empty base parent object, as $employee_id is NOT an employee
        $person_obj = parent::get_info(NEW_ITEM);

        // Get all the fields from employee table
        // Append those fields to base parent object, we have a complete empty object
        foreach ($this->db->getFieldNames('employees') as $field) {
            $person_obj->{$field} = null;
        }

        return $person_obj;
    }

    /**
     * Gets information about multiple employees
     */
    public function get_multiple_info(array $person_ids): ResultInterface
    {
        $builder = $this->db->table('employees');
        $builder->join('people', 'people.person_id = employees.person_id');
        $builder->whereIn('employees.person_id', $person_ids);
        $builder->orderBy('last_name', 'asc');

        return $builder->get();
    }

    /**
     * Saves employee details and the administrative grants allowed for the actor.
     *
     * @param array<string, mixed>             $person_data   Person fields to save.
     * @param array<string, mixed>             $employee_data Employee fields to save.
     * @param array<int, array<string, mixed>> $grants_data   Requested grants.
     * @param int                              $employee_id   Employee identifier to update, or NEW_ENTRY.
     */
    public function save_employee(array &$person_data, array &$employee_data, array &$grants_data, int $employee_id = NEW_ENTRY): bool
    {
        $this->save_failure_reason = null;

        if ($employee_id !== NEW_ENTRY && ! $this->exists($employee_id)) {
            return false;
        }

        $is_new_employee = $employee_id === NEW_ENTRY;
        $actor_id        = (int) ($this->session->get('person_id') ?? 0);
        $actor_is_admin  = $actor_id > 0 && $this->has_administrator_capability($actor_id);
        $target_is_admin = $employee_id !== NEW_ENTRY && $this->has_administrator_capability($employee_id);

        if (! $actor_is_admin && $target_is_admin) {
            $this->save_failure_reason = 'cannot_edit_settings_employee';

            return false;
        }

        $old_audit_values = $is_new_employee ? null : $this->employee_audit_snapshot($employee_id);

        $current_is_admin = $employee_id !== NEW_ENTRY
            && $this->has_administrator_capability($employee_id);
        $stock_admin_fallback = $employee_id !== NEW_ENTRY
            && ! $current_is_admin
            && ! $this->has_any_grant($employee_id)
            && $this->is_stock_admin($employee_id);
        $requested_is_admin = $this->requested_administrator_capability($grants_data);

        if (($current_is_admin || $stock_admin_fallback)
            && ! $requested_is_admin
            && ! $this->has_other_active_holder('config', $employee_id)) {
            $this->save_failure_reason = 'last_administrator';

            return false;
        }

        $resolved_grants = $this->resolve_administrative_grants($grants_data, $employee_id, $current_is_admin && $requested_is_admin);
        if ($resolved_grants === null) {
            $this->save_failure_reason = 'cannot_give_permission';

            return false;
        }
        $grants_data = $resolved_grants;

        if ($employee_id === NEW_ENTRY && $grants_data === []) {
            $grants_data = $this->standard_cashier_grants();
        } else {
            $grants_data = $this->prepare_grants($grants_data);
        }

        $success = false;

        // Run these queries as a transaction, we want to make sure we do all or nothing
        $this->db->transStart();

        if (parent::save_value($person_data, $employee_id)) {
            $builder = $this->db->table('employees');
            if ($employee_id == NEW_ENTRY) {
                $employee_data['person_id'] = $employee_id = $person_data['person_id'];
                $success                    = $builder->insert($employee_data);
            } else {
                $builder->where('person_id', $employee_id);
                $success = $builder->update($employee_data);
            }

            // We have either inserted or updated a new employee, now lets set permissions.
            if ($success) {
                // First lets clear out any grants the employee currently has.
                $builder = $this->db->table('grants');
                $success = $builder->delete(['person_id' => $employee_id]);

                // Now insert the new grants
                if ($success) {
                    foreach ($grants_data as $grant) {
                        $data = [
                            'permission_id' => $grant['permission_id'],
                            'person_id'     => $employee_id,
                            'menu_group'    => $grant['menu_group'],
                        ];

                        $builder = $this->db->table('grants');
                        $success = $builder->insert($data);
                    }
                }
            }
        }

        if ($success) {
            $success = $this->write_employee_audit(
                $old_audit_values,
                $this->employee_audit_snapshot($employee_id),
                $is_new_employee ? 'create' : 'edit',
                (int) $employee_id,
                array_key_exists('password', $employee_data),
            );
        }

        if ($success) {
            $this->db->transComplete();
            $success = $this->db->transStatus();
        } else {
            $this->db->transRollback();
        }

        return $success;
    }

    /**
     * Returns the administrative grants the active actor can give to a target.
     *
     * @return list<string>
     */
    public function grantable_administrative_permissions(int $target_id): array
    {
        $actor_id = (int) ($this->session->get('person_id') ?? 0);
        if ($actor_id < 1 || ! $this->has_administrator_capability($actor_id)) {
            return [];
        }

        if ($target_id > 0 && $this->has_administrator_capability($target_id)) {
            return ShopLockdown::ADMINISTRATIVE_GRANTS;
        }

        return ['employees'];
    }

    /**
     * Returns the requested grants with the implied administrative ones added, or null when one of them may not be given.
     *
     * Outside an administrator account, Office comes and goes with Employees, and an Employees grant
     * survives a save by someone who cannot give it.
     *
     * @param array<int, array<string, mixed>> $grants_data         Requested grant rows.
     * @param bool                             $stays_administrator Whether the target is an administrator and keeps Settings.
     *
     * @return array<int, array<string, mixed>>|null
     */
    private function resolve_administrative_grants(array $grants_data, int $employee_id, bool $stays_administrator): ?array
    {
        $allowed = $this->grantable_administrative_permissions($employee_id);

        if (! $stays_administrator) {
            $allowed = array_intersect($allowed, ['employees']);

            if ($allowed === [] && $this->has_capability('employees', $employee_id)) {
                $allowed[]     = 'employees';
                $grants_data[] = ['permission_id' => 'employees'];
            }

            if ($this->requested_grant($grants_data, 'employees')) {
                $allowed[]     = 'office';
                $grants_data[] = ['permission_id' => 'office'];
            }
        }

        foreach ($grants_data as $grant) {
            $permission_id = $grant['permission_id'] ?? null;
            if (in_array($permission_id, ShopLockdown::ADMINISTRATIVE_GRANTS, true) && ! in_array($permission_id, $allowed, true)) {
                return null;
            }
        }

        return $grants_data;
    }

    /**
     * Returns the reason for the last refused employee save, if one exists.
     */
    public function get_save_failure_reason(): ?string
    {
        return $this->save_failure_reason;
    }

    /**
     * Checks whether an active employee has the config capability used for administration.
     */
    private function has_administrator_capability(int $employee_id): bool
    {
        return $this->has_capability('config', $employee_id);
    }

    /**
     * Checks whether an active employee has a named capability grant.
     */
    private function has_capability(string $permission_id, int $employee_id): bool
    {
        return $this->db->table('employees AS employees')
            ->join('grants AS grants', 'grants.person_id = employees.person_id')
            ->where('employees.person_id', $employee_id)
            ->where('employees.deleted', 0)
            ->where('grants.permission_id', $permission_id)
            ->countAllResults() > 0;
    }

    /**
     * Checks whether an employee has any grant row to inspect.
     */
    private function has_any_grant(int $employee_id): bool
    {
        return $this->db->table('grants')
            ->where('person_id', $employee_id)
            ->countAllResults() > 0;
    }

    /**
     * Checks whether an existing employee is the stock admin account.
     */
    private function is_stock_admin(int $employee_id): bool
    {
        return ($this->get_info($employee_id)->username ?? null) === 'admin';
    }

    /**
     * Checks whether requested grants include the administrator capability.
     *
     * @param array<int, array<string, mixed>> $grants_data Requested grant rows.
     */
    private function requested_administrator_capability(array $grants_data): bool
    {
        return $this->requested_grant($grants_data, 'config');
    }

    /**
     * Checks whether requested grants include a permission.
     *
     * @param array<int, array<string, mixed>> $grants_data Requested grant rows.
     */
    private function requested_grant(array $grants_data, string $permission_id): bool
    {
        foreach ($grants_data as $grant) {
            if (($grant['permission_id'] ?? null) === $permission_id) {
                return true;
            }
        }

        return false;
    }

    /**
     * Gets the safe fields kept for an employee audit line; password data is never selected.
     *
     * @return array<string, mixed>|null
     */
    private function employee_audit_snapshot(int $employee_id): ?array
    {
        $employee = $this->db->table('employees')
            ->select('employees.username, people.first_name, people.last_name')
            ->join('people', 'people.person_id = employees.person_id')
            ->where('employees.person_id', $employee_id)
            ->get()
            ->getRowArray();
        if ($employee === null) {
            return null;
        }

        return [
            'name'     => html_entity_decode(trim($employee['first_name'] . ' ' . $employee['last_name']), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'username' => (string) $employee['username'],
            'grants'   => array_values(array_column($this->db->table('grants')
                ->select('permission_id')
                ->where('person_id', $employee_id)
                ->orderBy('permission_id')
                ->get()
                ->getResultArray(), 'permission_id')),
        ];
    }

    /**
     * Writes an employee audit line with grant IDs and a password-changed flag only.
     */
    private function write_employee_audit(?array $old_values, ?array $new_values, string $action, int $employee_id, bool $password_changed = false): bool
    {
        $actor_id = (int) ($this->session->get('person_id') ?? 0);
        if ($actor_id < 1) {
            return true;
        }

        $old = [];
        $new = [];
        if ($old_values === null && $new_values !== null) {
            $new = ['name' => $new_values['name'], 'username' => $new_values['username']];
            if ($new_values['grants'] !== []) {
                $new['grants_added'] = $new_values['grants'];
            }
            if ($password_changed) {
                $new['password_changed'] = true;
            }
        } elseif ($new_values === null && $old_values !== null) {
            $old = ['name' => $old_values['name'], 'username' => $old_values['username']];
            if ($old_values['grants'] !== []) {
                $old['grants_removed'] = $old_values['grants'];
            }
        } elseif ($old_values !== null && $new_values !== null) {
            foreach (['name', 'username'] as $field) {
                if ($old_values[$field] !== $new_values[$field]) {
                    $old[$field] = $old_values[$field];
                    $new[$field] = $new_values[$field];
                }
            }
            $added   = array_values(array_diff($new_values['grants'], $old_values['grants']));
            $removed = array_values(array_diff($old_values['grants'], $new_values['grants']));
            if ($added !== []) {
                $new['grants_added'] = $added;
            }
            if ($removed !== []) {
                $new['grants_removed'] = $removed;
            }
            if ($password_changed) {
                $new['password_changed'] = true;
            }
        }

        if ($old === [] && $new === []) {
            return true;
        }

        return (new Audit_log($this->db))->insert([
            'employee_id' => $actor_id,
            'action'      => $action,
            'record_type' => 'employee',
            'record_id'   => $employee_id,
            'old_values'  => $old === [] ? null : $old,
            'new_values'  => $new === [] ? null : $new,
        ]);
    }

    /**
     * Checks whether another active employee holds a protected capability.
     */
    private function has_other_active_holder(string $permission_id, int $employee_id): bool
    {
        return $this->db->table('employees AS employees')
            ->join('grants AS grants', 'grants.person_id = employees.person_id')
            ->where('employees.deleted', 0)
            ->where('grants.permission_id', $permission_id)
            ->where('grants.person_id !=', $employee_id)
            ->countAllResults() > 0;
    }

    /**
     * Checks whether deleting the given employees would remove every active administrator.
     *
     * @param array<int, int> $person_ids Employee identifiers to delete.
     */
    private function deleting_last_administrator(array $person_ids): bool
    {
        $active_administrators = $this->db->table('employees AS employees')
            ->join('grants AS grants', 'grants.person_id = employees.person_id')
            ->where('employees.deleted', 0)
            ->where('grants.permission_id', 'config')
            ->countAllResults();

        if ($active_administrators === 0) {
            return false;
        }

        $administrators_to_delete = $this->db->table('employees AS employees')
            ->join('grants AS grants', 'grants.person_id = employees.person_id')
            ->where('employees.deleted', 0)
            ->where('grants.permission_id', 'config')
            ->whereIn('employees.person_id', $person_ids)
            ->countAllResults();

        return $administrators_to_delete === $active_administrators;
    }

    /**
     * Builds the standard cashier grants, including active stock-location grants.
     *
     * @return list<array<string, string>>
     */
    private function standard_cashier_grants(): array
    {
        $permission_ids = ShopLockdown::STANDARD_CASHIER_GRANTS;
        $stock_rows     = $this->db->table('stock_locations')
            ->select('location_name')
            ->where('deleted', 0)
            ->get()
            ->getResultArray();

        foreach ($stock_rows as $stock_row) {
            $location_name    = str_replace(' ', '_', $stock_row['location_name']);
            $permission_ids[] = 'items_' . $location_name;
            $permission_ids[] = 'sales_' . $location_name;
        }

        $grants_data = [];

        foreach (array_unique($permission_ids) as $permission_id) {
            $grants_data[] = [
                'permission_id' => $permission_id,
                'menu_group'    => ShopLockdown::menu_group($permission_id),
            ];
        }

        return $this->prepare_grants($grants_data);
    }

    /**
     * Drops unknown, repeated and removed-module grants and assigns each module-level menu group.
     *
     * @param array<int, array<string, mixed>> $grants_data Requested grant rows.
     *
     * @return list<array<string, string>>
     */
    private function prepare_grants(array $grants_data): array
    {
        $permission_rows = $this->db->table('permissions')
            ->select('permission_id, module_id')
            ->get()
            ->getResultArray();
        $permissions = [];

        foreach ($permission_rows as $permission_row) {
            $permissions[$permission_row['permission_id']] = $permission_row['module_id'];
        }

        $prepared = [];
        $seen     = [];

        foreach ($grants_data as $grant) {
            $permission_id = (string) ($grant['permission_id'] ?? '');
            if ($permission_id === '' || ! isset($permissions[$permission_id]) || isset($seen[$permission_id])) {
                continue;
            }

            $module_id = $permissions[$permission_id];
            if (in_array($module_id, ShopLockdown::REMOVED_MODULES, true)) {
                continue;
            }

            $seen[$permission_id] = true;
            $menu_group           = $permission_id === $module_id
                ? ShopLockdown::menu_group($permission_id)
                : '--';

            $prepared[] = [
                'permission_id' => $permission_id,
                'menu_group'    => $menu_group,
            ];
        }

        return $prepared;
    }

    /**
     * Soft-deletes one employee unless that employee is the last active administrator.
     *
     * @param mixed|null $employee_id Employee identifier to delete.
     */
    public function delete($employee_id = null, bool $purge = false): bool
    {
        $success                   = false;
        $this->save_failure_reason = null;

        // Don't let employees delete themselves
        if ($employee_id == $this->get_logged_in_employee_info()->person_id) {
            return false;
        }

        $actor_id = (int) ($this->session->get('person_id') ?? 0);
        if (! ($actor_id > 0 && $this->has_administrator_capability($actor_id)) && $this->has_administrator_capability((int) $employee_id)) {
            $this->save_failure_reason = 'cannot_edit_settings_employee';

            return false;
        }

        if ($this->deleting_last_administrator([(int) $employee_id])) {
            return false;
        }

        $old_audit_values = $this->employee_audit_snapshot((int) $employee_id);

        // Run these queries as a transaction, we want to make sure we do all or nothing
        $this->db->transStart();

        // Delete permissions
        $builder = $this->db->table('grants');

        if ($builder->delete(['person_id' => $employee_id])) {
            $builder = $this->db->table('employees');
            $builder->where('person_id', $employee_id);
            $success = $builder->update(['deleted' => 1]);
        }

        if ($success) {
            $success = $this->write_employee_audit($old_audit_values, null, 'delete', (int) $employee_id);
        }

        if ($success) {
            $this->db->transComplete();
            $success = $this->db->transStatus();
        } else {
            $this->db->transRollback();
        }

        return $success;
    }

    /**
     * Soft-deletes a list of employees unless it removes every active administrator.
     *
     * @param array<int, int> $person_ids Employee identifiers to delete.
     */
    public function delete_list(array $person_ids): bool
    {
        $success                   = false;
        $this->save_failure_reason = null;

        // Don't let employees delete themselves
        if (in_array($this->get_logged_in_employee_info()->person_id, $person_ids)) {
            return false;
        }

        $actor_id        = (int) ($this->session->get('person_id') ?? 0);
        $actor_is_admin  = $actor_id > 0 && $this->has_administrator_capability($actor_id);
        $audit_snapshots = [];

        foreach ($person_ids as $person_id) {
            if (! $actor_is_admin && $this->has_administrator_capability((int) $person_id)) {
                $this->save_failure_reason = 'cannot_edit_settings_employee';

                return false;
            }
            $audit_snapshots[(int) $person_id] = $this->employee_audit_snapshot((int) $person_id);
        }

        if ($this->deleting_last_administrator($person_ids)) {
            return false;
        }

        // Run these queries as a transaction, we want to make sure we do all or nothing
        $this->db->transStart();

        $builder = $this->db->table('grants');
        $builder->whereIn('person_id', $person_ids);
        // Delete permissions
        if ($builder->delete()) {
            // Delete from employee table
            $builder = $this->db->table('employees');
            $builder->whereIn('person_id', $person_ids);
            $success = $builder->update(['deleted' => 1]);
        }

        foreach ($audit_snapshots as $person_id => $audit_snapshot) {
            if ($success && ! $this->write_employee_audit($audit_snapshot, null, 'delete', (int) $person_id)) {
                $success = false;
                break;
            }
        }

        if ($success) {
            $this->db->transComplete();
            $success = $this->db->transStatus();
        } else {
            $this->db->transRollback();
        }

        return $success;
    }

    /**
     * Get search suggestions to find employees, with names and phone numbers as typed.
     */
    public function get_search_suggestions(string $search, int $limit = 25, bool $unique = false): array
    {
        $suggestions = [];

        $builder = $this->db->table('employees');
        $builder->join('people', 'employees.person_id = people.person_id');
        $builder->groupStart();
        $builder->like('first_name', $search);
        $builder->orLike('last_name', $search);
        $builder->orLike('CONCAT(first_name, " ", last_name)', $search);
        $builder->groupEnd();

        if (! $unique) {
            $builder->where('deleted', 0);
        }

        $builder->orderBy('last_name', 'asc');

        foreach ($builder->get()->getResult() as $row) {
            $suggestions[] = ['value' => $row->person_id, 'label' => html_entity_decode($row->first_name . ' ' . $row->last_name, ENT_QUOTES | ENT_HTML5, 'UTF-8')];
        }

        $builder = $this->db->table('employees');
        $builder->join('people', 'employees.person_id = people.person_id');

        if (! $unique) {
            $builder->where('deleted', 0);
        }

        $builder->like('email', $search);
        $builder->orderBy('email', 'asc');

        foreach ($builder->get()->getResult() as $row) {
            $suggestions[] = ['value' => $row->person_id, 'label' => $row->email];
        }

        $builder = $this->db->table('employees');
        $builder->join('people', 'employees.person_id = people.person_id');

        if (! $unique) {
            $builder->where('deleted', 0);
        }

        $builder->like('username', $search);
        $builder->orderBy('username', 'asc');

        foreach ($builder->get()->getResult() as $row) {
            $suggestions[] = ['value' => $row->person_id, 'label' => html_entity_decode((string) $row->username, ENT_QUOTES | ENT_HTML5, 'UTF-8')];
        }

        $builder = $this->db->table('employees');
        $builder->join('people', 'employees.person_id = people.person_id');

        if (! $unique) {
            $builder->where('deleted', 0);
        }

        $builder->like('phone_number', $search);
        $builder->orderBy('phone_number', 'asc');

        foreach ($builder->get()->getResult() as $row) {
            $suggestions[] = ['value' => $row->person_id, 'label' => html_entity_decode((string) $row->phone_number, ENT_QUOTES | ENT_HTML5, 'UTF-8')];
        }

        // Only return $limit suggestions
        if (count($suggestions) > $limit) {
            $suggestions = array_slice($suggestions, 0, $limit);
        }

        return $suggestions;
    }

    /**
     * Gets rows
     */
    public function get_found_rows(string $search): int
    {
        return $this->search($search, 0, 0, 'last_name', 'asc', true);
    }

    /**
     * Performs a search on employees
     */
    public function search(string $search, ?int $rows = 0, ?int $limit_from = 0, ?string $sort = 'last_name', ?string $order = 'asc', ?bool $count_only = false)
    {
        // Set default values
        if ($rows == null) {
            $rows = 0;
        }
        if ($limit_from == null) {
            $limit_from = 0;
        }
        if ($sort == null) {
            $sort = 'last_name';
        }
        if ($order == null) {
            $order = 'asc';
        }
        if ($count_only == null) {
            $count_only = false;
        }

        $builder = $this->db->table('employees AS employees');

        // get_found_rows case
        if ($count_only) {
            $builder->select('COUNT(employees.person_id) as count');
        }

        $builder->join('people', 'employees.person_id = people.person_id');
        $builder->groupStart();
        $builder->like('first_name', $search);
        $builder->orLike('last_name', $search);
        $builder->orLike('email', $search);
        $builder->orLike('phone_number', $search);
        $builder->orLike('username', $search);
        $builder->orLike('CONCAT(first_name, " ", last_name)', $search);
        $builder->groupEnd();
        $builder->where('deleted', 0);

        // get_found_rows case
        if ($count_only) {
            return $builder->get()->getRow()->count;
        }

        $builder->orderBy($sort, $order);

        if ($rows > 0) {
            $builder->limit($rows, $limit_from);
        }

        return $builder->get();
    }

    /**
     * Checks an employee's credentials without opening an authenticated session.
     */
    public function check_login(string $username, string $password): bool
    {
        $query = $this->db->table('employees')
            ->select('password, hash_version')
            ->getWhere(['username' => $username, 'deleted' => 0], 1);

        if ($query->getNumRows() !== 1) {
            return false;
        }

        $row = $query->getRow();

        return ($row->hash_version === '1' && $row->password === md5($password))
            || ($row->hash_version === '2' && password_verify($password, $row->password));
    }

    /**
     * Returns an employee ID after verifying credentials and upgrading an old password hash.
     */
    public function employee_id_for_login(string $username, string $password): ?int
    {
        $query = $this->db->table('employees')
            ->select('person_id, password, hash_version')
            ->getWhere(['username' => $username, 'deleted' => 0], 1);

        if ($query->getNumRows() !== 1) {
            return null;
        }

        $row = $query->getRow();
        if ($row->hash_version === '1' && $row->password === md5($password)) {
            $updated = $this->db->table('employees')
                ->where('person_id', $row->person_id)
                ->where('hash_version', 1)
                ->update([
                    'hash_version' => 2,
                    'password'     => password_hash($password, PASSWORD_DEFAULT),
                ]);

            if ($updated && $this->db->affectedRows() === 1) {
                return (int) $row->person_id;
            }

            return $updated && $this->check_login($username, $password) ? (int) $row->person_id : null;
        }

        if ($row->hash_version === '2' && password_verify($password, $row->password)) {
            return (int) $row->person_id;
        }

        return null;
    }

    /**
     * Claims an employee login unless a recent login already owns it.
     *
     * @return 'invalid'|'opened'|'takeover'
     */
    public function open_login(int $person_id): string
    {
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $row = $this->active_login_row($person_id);
            if ($row === null) {
                return 'invalid';
            }

            $old_value = $row['active_login'];
            if ($this->active_login_is_open($old_value)) {
                return 'takeover';
            }

            $token   = bin2hex(random_bytes(32));
            $value   = $token . '|' . time();
            $builder = $this->db->table('employees')
                ->where('person_id', $person_id)
                ->where('deleted', 0);

            if ($old_value === null) {
                $builder->where('active_login', null);
            } else {
                $builder->where('active_login', $old_value);
            }

            $builder->update(['active_login' => $value]);

            if ($this->db->affectedRows() === 1) {
                $this->start_authenticated_session($person_id, $token);

                return 'opened';
            }
        }

        return $this->active_login_row($person_id) === null ? 'invalid' : 'takeover';
    }

    /**
     * Replaces the current employee login after the user confirms the takeover.
     */
    public function take_over_login(int $person_id): bool
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $row = $this->active_login_row($person_id);
            if ($row === null) {
                return false;
            }

            $old_value = $row['active_login'];
            $token     = bin2hex(random_bytes(32));
            $value     = $token . '|' . time();
            $builder   = $this->db->table('employees')
                ->where('person_id', $person_id)
                ->where('deleted', 0);

            if ($old_value === null) {
                $builder->where('active_login', null);
            } else {
                $builder->where('active_login', $old_value);
            }

            $builder->update(['active_login' => $value]);

            if ($this->db->affectedRows() === 1) {
                $this->start_authenticated_session($person_id, $token);

                return true;
            }
        }

        return false;
    }

    /**
     * Confirms that a session still owns its login and refreshes its timestamp once a minute.
     */
    public function validate_active_login(int $person_id, string $token): bool
    {
        $row = $this->active_login_row($person_id);
        if ($row === null) {
            return false;
        }

        $old_value = $row['active_login'];
        $parts     = $this->parse_active_login($old_value);

        if ($parts === null || ! hash_equals($parts['token'], $token)) {
            return false;
        }

        if (time() - $parts['last_seen'] >= 60) {
            $this->db->table('employees')
                ->where('person_id', $person_id)
                ->where('deleted', 0)
                ->where('active_login', $old_value)
                ->update(['active_login' => $token . '|' . time()]);

            if ($this->db->affectedRows() !== 1) {
                $fresh   = $this->active_login_row($person_id);
                $current = $fresh === null ? null : $this->parse_active_login($fresh['active_login']);

                return $current !== null && hash_equals($current['token'], $token);
            }
        }

        return true;
    }

    /**
     * Clears this session's active login without changing a newer login token.
     */
    public function clear_active_login(): void
    {
        $this->release_active_login();
        $this->expire_login_cookie();
        $this->session->destroy();
    }

    /**
     * Releases this session's active login token without destroying its open work.
     */
    public function release_active_login(): void
    {
        $person_id = (int) $this->session->get('person_id');
        $token     = $this->session->get(self::SESSION_TOKEN_KEY);

        if ($person_id > 0 && is_string($token) && $token !== '' && $this->db->fieldExists('active_login', 'employees')) {
            $row   = $this->active_login_row($person_id);
            $parts = $row === null ? null : $this->parse_active_login($row['active_login']);

            if ($parts !== null && hash_equals($parts['token'], $token)) {
                $this->db->table('employees')
                    ->where('person_id', $person_id)
                    ->where('active_login', $row['active_login'])
                    ->update(['active_login' => null]);
            }
        }
    }

    /**
     * Returns other employees who still count as signed in and their whole idle minutes.
     */
    public function get_other_active_logins(int $current_person_id): array
    {
        if (! $this->db->fieldExists('active_login', 'employees')) {
            return [];
        }

        $rows = $this->db->table('employees')
            ->select('employees.active_login, people.first_name, people.last_name')
            ->join('people', 'people.person_id = employees.person_id')
            ->where('employees.deleted', 0)
            ->where('employees.person_id !=', $current_person_id)
            ->orderBy('people.last_name', 'asc')
            ->orderBy('people.first_name', 'asc')
            ->get()
            ->getResultArray();

        $now    = time();
        $others = [];

        foreach ($rows as $row) {
            $parts = $this->parse_active_login($row['active_login']);
            if ($parts === null || ! $this->active_login_is_open($row['active_login'])) {
                continue;
            }

            $others[] = [
                'name'    => trim($row['first_name'] . ' ' . $row['last_name']),
                'minutes' => intdiv(max(0, $now - $parts['last_seen']), 60),
            ];
        }

        return $others;
    }

    /**
     * Reads the active employee row when the login column is available.
     *
     * @return array<string, mixed>|null
     */
    private function active_login_row(int $person_id): ?array
    {
        if (! $this->db->fieldExists('active_login', 'employees')) {
            return null;
        }

        $row = $this->db->table('employees')
            ->select('person_id, deleted, active_login')
            ->where('person_id', $person_id)
            ->where('deleted', 0)
            ->get()
            ->getRowArray();

        return $row ?: null;
    }

    /**
     * Determines whether the stored login timestamp is still inside the session lifetime.
     */
    private function active_login_is_open(?string $value): bool
    {
        $parts = $this->parse_active_login($value);
        if ($parts === null) {
            return false;
        }

        return time() - $parts['last_seen'] <= self::idle_sign_out_minutes() * 60 + 60;
    }

    /**
     * Parses the token and last-seen timestamp stored in employees.active_login.
     *
     * @return array{token: string, last_seen: int}|null
     */
    private function parse_active_login(?string $value): ?array
    {
        if ($value === null || ! preg_match('/^([a-f0-9]{64})\|(\d+)$/', $value, $matches)) {
            return null;
        }

        return ['token' => $matches[1], 'last_seen' => (int) $matches[2]];
    }

    /**
     * Removes old user state and starts a fresh authenticated browser session.
     */
    private function start_authenticated_session(int $person_id, string $token): void
    {
        $keys = array_unique(array_merge(
            array_keys($this->session->get()),
            array_keys($this->session->getFlashdata()),
            array_keys($this->session->getTempdata()),
        ));
        $keys = array_values(array_filter($keys, static fn ($key): bool => in_array($key, self::LOGIN_SESSION_KEYS, true) || str_starts_with((string) $key, 'signed_out_')));
        if ($keys !== []) {
            $this->session->remove($keys);
        }

        $this->session->regenerate(true);
        $login_cookie = bin2hex(random_bytes(32));
        $this->session->set([
            'person_id'             => $person_id,
            self::SESSION_TOKEN_KEY => $token,
            'last_use'              => time(),
            'login_cookie'          => $login_cookie,
        ]);
        $cookie = config('Cookie');
        service('response')->setCookie('ospos_login', $login_cookie, 0, $cookie->domain, $cookie->path, '', $cookie->secure, true, 'Lax');
    }

    /**
     * Returns the validated shared idle sign-out limit in minutes.
     */
    public static function idle_sign_out_minutes(): int
    {
        $settings = config(\Config\OSPOS::class)->settings;
        $minutes  = self::validated_idle_sign_out_minutes($settings['idle_sign_out_minutes'] ?? null);

        return $minutes ?? 10;
    }

    /**
     * Accepts only whole minute values within the supported setting range.
     *
     * @param mixed $value
     */
    public static function validated_idle_sign_out_minutes($value): ?int
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }

        $minutes = filter_var((string) $value, FILTER_VALIDATE_INT);

        return $minutes !== false && $minutes >= 1 && $minutes <= 480 ? $minutes : null;
    }

    /**
     * Expires the browser-session cookie used to validate the active login.
     */
    public function expire_login_cookie(): void
    {
        $cookie = config('Cookie');
        service('response')->deleteCookie('ospos_login', $cookie->domain, $cookie->path);
    }

    /**
     * Logs out a user by destroying all session data and redirect to log in
     */
    public function logout(): void
    {
        $this->clear_active_login();
    }

    /**
     * Determines if an employee is logged in
     */
    public function is_logged_in(): bool
    {
        return $this->session->get('person_id') != false;
    }

    /**
     * Gets information about the currently logged in employee.
     */
    public function get_logged_in_employee_info()
    {
        if ($this->is_logged_in()) {
            return $this->get_info($this->session->get('person_id'));
        }

        return false;
    }

    /**
     * Determines whether the employee has access to at least one submodule.
     *
     * Counts the grant for the permission itself and grants for its child permissions,
     * so another module whose name starts with the same text (Expense categories for
     * Expenses) does not open it.
     */
    public function has_module_grant(string $permission_id, int $person_id): bool
    {
        $builder = $this->db->table('grants');
        $builder->join('permissions', 'permissions.permission_id = grants.permission_id');
        $builder->groupStart()
            ->where('grants.permission_id', $permission_id)
            ->orGroupStart()
            ->like('grants.permission_id', $permission_id . '_', 'after')
            ->where('permissions.module_id', $permission_id)
            ->groupEnd()
            ->groupEnd();
        if ($permission_id === 'sales') {
            $builder->whereNotIn('grants.permission_id', ['sales_return_items', 'sales_return_no_receipt', 'sales_give_discount', 'sales_unlimited_discount']);
        }
        $builder->where('grants.person_id', $person_id);
        $result_count = $builder->get()->getNumRows();

        if ($result_count != 1) {
            return $result_count != 0;
        }

        return $this->has_subpermissions($permission_id);
    }

    /**
     * Checks whether the module has any child permissions.
     */
    public function has_subpermissions(string $permission_id): bool
    {
        $builder = $this->db->table('permissions');
        $builder->like('permission_id', $permission_id . '_', 'after');
        $builder->where('module_id', $permission_id);
        if ($permission_id === 'sales') {
            $builder->whereNotIn('permission_id', ['sales_return_items', 'sales_return_no_receipt', 'sales_give_discount', 'sales_unlimited_discount']);
        }

        return $builder->get()->getNumRows() == 0;    // TODO: ===
    }

    /**
     * Determines whether the employee specified employee has access the specific module.
     */
    public function has_grant(?string $permission_id, ?int $person_id): bool
    {
        // If no module_id is null, allow access
        if ($permission_id == null) {
            return true;
        }
        if ($person_id == null) {
            return false;
        }

        $builder = $this->db->table('grants');
        $query   = $builder->getWhere(['person_id' => $person_id, 'permission_id' => $permission_id], 1);

        return $query->getNumRows() == 1;    // TODO: ===
    }

    /**
     * Returns the fixed menu group assigned to a module by the shop policy.
     * The employee ID is retained for the upstream method signature but does
     * not affect placement.
     *
     * @param string   $permission_id Module or permission ID.
     * @param int|null $person_id     Unused employee ID retained for callers.
     */
    public function get_menu_group(string $permission_id, ?int $person_id): string
    {
        return ShopLockdown::menu_group($permission_id);
    }

    /**
     * Gets employee permission grants
     */
    public function get_employee_grants(int $person_id): array
    {
        $builder = $this->db->table('grants');
        $builder->where('person_id', $person_id);

        return $builder->get()->getResultArray();
    }

    /**
     * Attempts to log in employee and set session. Returns boolean based on outcome.
     */
    public function check_password(string $username, string $password): bool
    {
        $builder = $this->db->table('employees');
        $query   = $builder->getWhere(['username' => $username, 'deleted' => 0], 1);

        if ($query->getNumRows() == 1) {    // TODO: ===
            $row = $query->getRow();

            if (password_verify($password, $row->password)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Change password for the employee
     *
     * @param mixed $employee_id
     */
    public function change_password(array $employee_data, $employee_id = false): bool
    {
        $success = false;

        $this->save_failure_reason = null;
        $actor_id                  = (int) ($this->session->get('person_id') ?? 0);
        if ($employee_id === false || ! $this->exists((int) $employee_id)) {
            return false;
        }
        if (! ($actor_id > 0 && $this->has_administrator_capability($actor_id)) && $this->has_administrator_capability((int) $employee_id)) {
            $this->save_failure_reason = 'cannot_edit_settings_employee';

            return false;
        }

        if (ENVIRONMENT != 'testing') {
            $old_audit_values = $this->employee_audit_snapshot((int) $employee_id);
            $this->db->transStart();

            $builder = $this->db->table('employees');
            $builder->where('person_id', $employee_id);
            $success = $builder->update($employee_data);

            if ($success) {
                $success = $this->write_employee_audit(
                    $old_audit_values,
                    $this->employee_audit_snapshot((int) $employee_id),
                    'edit',
                    (int) $employee_id,
                    array_key_exists('password', $employee_data),
                );
            }

            if ($success) {
                $this->db->transComplete();
                $success = $this->db->transStatus();
            } else {
                $this->db->transRollback();
            }
        }

        return $success;
    }
}
