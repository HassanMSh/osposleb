<?php

namespace App\Controllers;

use App\Models\Employee;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;

class Home extends Secure_Controller
{
    public function __construct()
    {
        parent::__construct('home', null, 'home');
    }

    public function getIndex(): void
    {
        $logged_in = $this->employee->is_logged_in();
        echo view('home/home');
    }

    /**
     * Logs the currently logged in employee out of the system.  Used in app/Views/partial/header.php
     *
     * @noinspection PhpUnused
     */
    public function getLogout(): RedirectResponse
    {
        $this->employee->logout();

        $cookie   = config('Cookie');
        $response = redirect()->to('login');
        $response->deleteCookie('ospos_login', $cookie->domain, $cookie->path);

        return $response;
    }

    /**
     * Returns the server-side idle time remaining without refreshing last use.
     */
    public function getIdleCheck(): ResponseInterface
    {
        $last_use  = (int) session()->get('last_use');
        $remaining = max(0, Employee::idle_sign_out_minutes() * 60 - (time() - $last_use));

        return $this->response->setJSON(['remaining' => $remaining]);
    }

    /**
     * Load "change employee password" form
     *
     * @noinspection PhpUnused
     */
    public function getChangePassword(int $employee_id = -1): void    // TODO: Replace -1 with a constant
    {
        $person_info = $this->employee->get_info($employee_id);

        foreach (get_object_vars($person_info) as $property => $value) {
            $person_info->{$property} = $value;
        }
        $data['person_info'] = $person_info;

        echo view('home/form_change_password', $data);
    }

    /**
     * Change employee password
     */
    public function postSave(int $employee_id = -1): void    // TODO: Replace -1 with a constant
    {
        if (! empty($this->request->getPost('current_password')) && $employee_id != -1) {
            if ($this->employee->check_password($this->request->getPost('username', FILTER_SANITIZE_FULL_SPECIAL_CHARS), $this->request->getPost('current_password'))) {
                $employee_data = [
                    'username'     => $this->request->getPost('username', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
                    'password'     => password_hash($this->request->getPost('password'), PASSWORD_DEFAULT),
                    'hash_version' => 2,
                ];

                if ($this->employee->change_password($employee_data, $employee_id)) {
                    echo json_encode([
                        'success' => true,
                        'message' => lang('Employees.successful_change_password'),
                        'id'      => $employee_id,
                    ]);
                } else { // Failure    // TODO: Replace -1 with constant
                    $message = $this->employee->get_save_failure_reason() === 'cannot_edit_settings_employee'
                        ? lang('Employees.cannot_edit_settings_employee')
                        : lang('Employees.unsuccessful_change_password');
                    echo json_encode([
                        'success' => false,
                        'message' => $message,
                        'id'      => -1,
                    ]);
                }
            } else {    // TODO: Replace -1 with constant
                echo json_encode([
                    'success' => false,
                    'message' => lang('Employees.current_password_invalid'),
                    'id'      => -1,
                ]);
            }
        } else {    // TODO: Replace -1 with constant
            echo json_encode([
                'success' => false,
                'message' => lang('Employees.current_password_invalid'),
                'id'      => -1,
            ]);
        }
    }
}
