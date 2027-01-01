<?php

namespace App\Controllers;

use CodeIgniter\HTTP\ResponseInterface;

/** Serves the authenticated shop shutdown checks and request. */
class Shop_power extends Secure_Controller
{
    /**
     * Applies login security without requiring a module grant or changing the current menu.
     */
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Returns the names and whole idle minutes for other active employee logins, and the token that the shutdown request must send back.
     */
    public function getOthers(): ResponseInterface
    {
        $employee = $this->employee->get_logged_in_employee_info();
        $others   = $this->employee->get_other_active_logins((int) $employee->person_id);

        return $this->response->setHeader('Cache-Control', 'no-store')->setJSON(['others' => $others, 'token' => csrf_hash()]);
    }

    /**
     * Refuses HTTPS and atomically writes a request built only from the server clock.
     */
    public function postShutdown(): ResponseInterface
    {
        if (config('App')->https_on) {
            return $this->response->setStatusCode(403)->setJSON(['success' => false]);
        }

        if (! $this->writeShutdownRequest()) {
            return $this->response->setStatusCode(500)->setJSON(['success' => false]);
        }

        return $this->response->setHeader('Cache-Control', 'no-store')->setJSON(['success' => true]);
    }

    /**
     * Writes one fresh request through a temporary file in the same directory.
     */
    private function writeShutdownRequest(): bool
    {
        $directory = realpath(WRITEPATH . 'cache');
        if ($directory === false || ! is_writable($directory)) {
            return false;
        }

        $temporary = @tempnam($directory, '.shop-request-');
        if ($temporary === false || dirname($temporary) !== $directory) {
            if ($temporary !== false) {
                @unlink($temporary);
            }

            return false;
        }

        $contents = 'shutdown ' . time() . "\n";
        $written  = @file_put_contents($temporary, $contents, LOCK_EX);
        if ($written !== strlen($contents)) {
            @unlink($temporary);

            return false;
        }

        if (! @rename($temporary, $directory . DIRECTORY_SEPARATOR . 'shop-request')) {
            @unlink($temporary);

            return false;
        }

        return true;
    }
}
