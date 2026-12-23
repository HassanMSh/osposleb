<?php

namespace App\Controllers;

use App\Libraries\MY_Migration;
use App\Models\Employee;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\Model;
use Config\OSPOS;
use Config\Services;

/**
 * @property Employee employee
 */
class Login extends BaseController
{
    public Model $employee;

    public function index(): RedirectResponse|string
    {
        $this->employee = model(Employee::class);
        if (! $this->employee->is_logged_in()) {
            $migration = new MY_Migration(config('Migrations'));
            $config    = config(OSPOS::class)->settings;

            $gcaptcha_enabled = array_key_exists('gcaptcha_enable', $config)
                ? $config['gcaptcha_enable']
                : false;

            $migration->migrate_to_ci4();

            $validation = Services::validation();

            $data = [
                'has_errors'       => false,
                'is_latest'        => $migration->is_latest(),
                'latest_version'   => $migration->get_latest_migration(),
                'gcaptcha_enabled' => $gcaptcha_enabled,
                'config'           => $config,
                'validation'       => $validation,
                'pending_login'    => $this->valid_pending_login(),
                'signed_out'       => session()->get('signed_out_elsewhere') === true,
                'signed_out_idle'  => session()->get('signed_out_idle'),
                'login_error'      => null,
            ];
            session()->remove('signed_out_idle');

            if ($this->request->getMethod() !== 'POST') {
                return view('login', $data);
            }

            $login_action = $this->request->getPost('login_action');
            if ($login_action === 'cancel') {
                session()->remove('pending_login');
                $data['pending_login'] = null;

                return view('login', $data);
            }

            if ($login_action === 'continue') {
                $pending = $data['pending_login'];
                session()->remove('pending_login');
                $data['pending_login'] = null;

                if ($pending !== null && $this->employee->take_over_login((int) $pending['person_id'])) {
                    return $this->redirect_after_login();
                }

                return view('login', $data);
            }

            $rules    = ['username' => 'required|login_check[data]'];
            $messages = [
                'username' => [
                    'required'    => lang('Login.required_username'),
                    'login_check' => lang('Login.invalid_username_and_password'),
                ],
            ];

            if (! $this->validate($rules, $messages)) {
                $data['has_errors'] = ! empty($validation->getErrors());

                return view('login', $data);
            }

            if (! $data['is_latest']) {
                set_time_limit(3600);

                $migration->setNamespace('App')->latest();

                return redirect()->to('login');
            }

            $person_id = $this->employee->employee_id_for_login(
                (string) $this->request->getPost('username'),
                (string) $this->request->getPost('password'),
            );

            if ($person_id === null) {
                $data['login_error'] = lang('Login.invalid_username_and_password');

                return view('login', $data);
            }

            $result = $this->employee->open_login($person_id);
            if ($result === 'opened') {
                return $this->redirect_after_login();
            }

            if ($result === 'takeover') {
                session()->set('pending_login', [
                    'person_id'  => $person_id,
                    'expires_at' => time() + 300,
                ]);
                $data['pending_login'] = $this->valid_pending_login();

                return view('login', $data);
            }

            $data['login_error'] = lang('Login.invalid_username_and_password');

            return view('login', $data);
        }

        return redirect()->to('home');
    }

    /**
     * Adds the browser-session login cookie to the redirect that starts the authenticated session.
     */
    private function redirect_after_login(): RedirectResponse
    {
        $cookie = config('Cookie');

        return redirect()->to('home')->setCookie(
            'ospos_login',
            (string) session()->get('login_cookie'),
            0,
            $cookie->domain,
            $cookie->path,
            '',
            $cookie->secure,
            true,
            'Lax',
        );
    }

    /**
     * Returns an unexpired login takeover request, removing stale pending data.
     *
     * @return array{person_id: int, expires_at: int}|null
     */
    private function valid_pending_login(): ?array
    {
        $pending = session()->get('pending_login');
        if (! is_array($pending)
            || ! isset($pending['person_id'], $pending['expires_at'])
            || (int) $pending['expires_at'] <= time()) {
            session()->remove('pending_login');

            return null;
        }

        return [
            'person_id'  => (int) $pending['person_id'],
            'expires_at' => (int) $pending['expires_at'],
        ];
    }
}
