<?php

namespace App\Controllers;

use App\Models\Employee;
use App\Models\Module;
use Config\OSPOS;

/**
 * Part of the grants mechanism to restrict access to modules that the user doesn't have permission for.
 * Instantiated in the views.
 *
 * @property Module module
 */
class No_access extends BaseController
{
    private Module $module;

    public function __construct()
    {
        $this->module = model(Module::class);
    }

    /**
     * @return \CodeIgniter\HTTP\RedirectResponse|null
     */
    public function getIndex(string $module_id = '', string $permission_id = '')
    {
        $employee = model(Employee::class);
        if (! $employee->is_logged_in()) {
            return redirect()->to(site_url('login'));
        }

        $user_info      = $employee->get_logged_in_employee_info();
        $person_id      = (int) $user_info->person_id;
        $can_open_sales = $employee->has_module_grant('sales', $person_id);
        $data           = [
            'allowed_modules' => $this->module->get_allowed_home_modules($person_id)->getResult(),
            'user_info'       => $user_info,
            'controller_name' => 'no_access',
            'config'          => config(OSPOS::class)->settings,
            'module_name'     => $this->module->get_module_name($module_id),
            'back_url'        => $can_open_sales ? 'sales' : 'home',
            'back_label'      => $can_open_sales ? lang('Error.back_to_till') : lang('Error.back_to_home'),
        ];

        echo view('no_access_page', $data);
    }
}
