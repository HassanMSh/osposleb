<?php

namespace App\Controllers;

use App\Models\Module;
use Config\ShopLockdown;

/**
 * @property Module module
 */
class Employees extends Persons
{
    public function __construct()
    {
        parent::__construct('employees');

        $this->module = model('Module');
    }

    /**
     * Returns employee table data rows. This will be called with AJAX.
     */
    public function getSearch(): void
    {
        $search = $this->request->getGet('search');
        $limit  = $this->request->getGet('limit', FILTER_SANITIZE_NUMBER_INT);
        $offset = $this->request->getGet('offset', FILTER_SANITIZE_NUMBER_INT);
        $sort   = $this->sanitizeSortColumn(person_headers(), $this->request->getGet('sort', FILTER_SANITIZE_FULL_SPECIAL_CHARS), 'people.person_id');
        $order  = $this->request->getGet('order', FILTER_SANITIZE_FULL_SPECIAL_CHARS);

        $employees  = $this->employee->search($search, $limit, $offset, $sort, $order);
        $total_rows = $this->employee->get_found_rows($search);

        $data_rows = [];

        foreach ($employees->getResult() as $person) {
            $data_rows[] = get_person_data_row($person);
        }

        $this->response->setContentType('application/json');
        echo json_encode(['total' => $total_rows, 'rows' => $data_rows]);
    }

    /**
     * AJAX called function gives search suggestions based on what is being searched for.
     */
    public function getSuggest(): void
    {
        $search      = $this->request->getGet('term');
        $suggestions = $this->employee->get_search_suggestions($search, 25, true);

        $this->response->setContentType('application/json');
        echo json_encode($suggestions);
    }

    public function suggest_search(): void
    {
        $search      = $this->request->getPost('term');
        $suggestions = $this->employee->get_search_suggestions($search);

        $this->response->setContentType('application/json');
        echo json_encode($suggestions);
    }

    /**
     * Loads an employee form with administrative grants available to the actor.
     */
    public function getView(int $employee_id = NEW_ENTRY): void
    {
        $person_info = $this->employee->get_info($employee_id);

        foreach (get_object_vars($person_info) as $property => $value) {
            $person_info->{$property} = $value;
        }
        $data['person_info'] = $person_info;
        $data['employee_id'] = $employee_id;

        $grantable_administrative_permissions = $this->employee->grantable_administrative_permissions($employee_id);
        $modules                              = [];

        foreach ($this->module->get_all_modules()->getResult() as $module) {
            if (in_array($module->module_id, ShopLockdown::ADMINISTRATIVE_GRANTS, true)
                && ! in_array($module->module_id, $grantable_administrative_permissions, true)) {
                continue;
            }

            $module->grant = $this->employee->has_grant($module->module_id, $person_info->person_id);

            $modules[] = $module;
        }
        $data['all_modules'] = $modules;
        // The form has no Employees box for someone who cannot give it, but the save keeps the permission.
        $data['keeps_employees'] = $grantable_administrative_permissions === [] && $this->employee->has_grant('employees', $person_info->person_id);

        $permissions = [];

        foreach ($this->module->get_all_subpermissions()->getResult() as $permission) {    // TODO: subpermissions does not follow naming standards.
            $permission->permission_id = str_replace(' ', '_', $permission->permission_id);
            $permission->grant         = $this->employee->has_grant($permission->permission_id, $person_info->person_id);

            $permissions[] = $permission;
        }
        $data['all_subpermissions'] = $permissions;

        echo view('employees/form', $data);
    }

    /**
     * Saves an employee and returns a translated result for permission refusals.
     */
    public function postSave(int $employee_id = NEW_ENTRY): void
    {
        $first_name = $this->request->getPost('first_name', FILTER_SANITIZE_FULL_SPECIAL_CHARS);    // TODO: duplicated code
        $last_name  = $this->request->getPost('last_name', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $email      = strtolower($this->request->getPost('email', FILTER_SANITIZE_EMAIL));

        // format first and last name properly
        $first_name = $this->nameize($first_name);
        $last_name  = $this->nameize($last_name);

        $person_data = [
            'first_name'   => $first_name,
            'last_name'    => $last_name,
            'gender'       => $this->request->getPost('gender', FILTER_SANITIZE_NUMBER_INT),
            'email'        => $email,
            'phone_number' => $this->request->getPost('phone_number', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
            'address_1'    => $this->request->getPost('address_1', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
            'address_2'    => $this->request->getPost('address_2', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
            'city'         => $this->request->getPost('city', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
            'state'        => $this->request->getPost('state', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
            'zip'          => $this->request->getPost('zip', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
            'country'      => $this->request->getPost('country', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
            'comments'     => $this->request->getPost('comments', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
        ];

        $grants_array = [];

        foreach ($this->module->get_all_permissions()->getResult() as $permission) {
            $grants = [];
            $grant  = $this->request->getPost('grant_' . $permission->permission_id) != null ? $this->request->getPost('grant_' . $permission->permission_id, FILTER_SANITIZE_FULL_SPECIAL_CHARS) : '';

            if ($grant == $permission->permission_id) {
                $grants['permission_id'] = $permission->permission_id;
                $grants_array[]          = $grants;
            }
        }

        // Password has been changed OR first time password set
        if (! empty($this->request->getPost('password')) && ENVIRONMENT != 'testing') {
            $exploded      = explode(':', $this->request->getPost('language', FILTER_SANITIZE_FULL_SPECIAL_CHARS));
            $employee_data = [
                'username'      => $this->request->getPost('username', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
                'password'      => password_hash($this->request->getPost('password'), PASSWORD_DEFAULT),
                'hash_version'  => 2,
                'language_code' => $exploded[0],
                'language'      => $exploded[1],
            ];
        } else { // Password not changed
            $exploded      = explode(':', $this->request->getPost('language', FILTER_SANITIZE_FULL_SPECIAL_CHARS));
            $employee_data = [
                'username'      => $this->request->getPost('username', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
                'language_code' => $exploded[0],
                'language'      => $exploded[1],
            ];
        }

        if ($this->employee->save_employee($person_data, $employee_data, $grants_array, $employee_id)) {
            // New employee
            if ($employee_id == NEW_ENTRY) {
                echo json_encode([
                    'success' => true,
                    'message' => lang('Employees.successful_adding') . ' ' . $first_name . ' ' . $last_name,
                    'id'      => $employee_data['person_id'],
                ]);
            } else { // Existing employee
                echo json_encode([
                    'success' => true,
                    'message' => lang('Employees.successful_updating') . ' ' . $first_name . ' ' . $last_name,
                    'id'      => $employee_id,
                ]);
            }
        } else { // Failure
            $failure_reason = $this->employee->get_save_failure_reason();
            $message        = match ($failure_reason) {
                'last_administrator'            => lang('Employees.cannot_remove_last_administrator'),
                'cannot_edit_settings_employee' => lang('Employees.cannot_edit_settings_employee'),
                'cannot_give_permission'        => lang('Employees.cannot_give_permission'),
                default                         => lang('Employees.error_adding_updating') . ' ' . $first_name . ' ' . $last_name,
            };

            echo json_encode([
                'success' => false,
                'message' => $message,
                'id'      => NEW_ENTRY,
            ]);
        }
    }

    /**
     * This deletes employees from the employees table
     */
    public function postDelete(): void
    {
        $employees_to_delete = $this->request->getPost('ids', FILTER_SANITIZE_FULL_SPECIAL_CHARS);

        if ($this->employee->delete_list($employees_to_delete)) {    // TODO: this is passing a string, but delete_list expects an array
            echo json_encode([
                'success' => true,
                'message' => lang('Employees.successful_deleted') . ' ' . count($employees_to_delete) . ' ' . lang('Employees.one_or_multiple'),
            ]);
        } else {
            $message = $this->employee->get_save_failure_reason() === 'cannot_edit_settings_employee'
                ? lang('Employees.cannot_edit_settings_employee')
                : lang('Employees.cannot_be_deleted');
            echo json_encode(['success' => false, 'message' => $message]);
        }
    }

    /**
     * Checks an employee username against the database. Used in app\Views\employees\form.php
     *
     * @noinspection PhpUnused
     *
     * @param mixed $employee_id
     */
    public function getCheckUsername($employee_id): void
    {
        $exists = $this->employee->username_exists($employee_id, $this->request->getGet('username'));
        echo ! $exists ? 'true' : 'false';
    }
}
