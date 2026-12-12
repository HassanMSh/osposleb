<?php

namespace App\Filters;

use App\Models\Employee;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Database;

/**
 * Keeps one live browser session per employee account.
 */
class ActiveLoginFilter implements FilterInterface
{
    public const RESPONSE_HEADER = 'X-OSPOS-Login-Required';

    /**
     * Checks each authenticated request against the employee's current login token.
     *
     * @param list<string>|null $arguments
     *
     * @return ResponseInterface|string|null
     */
    public function before(RequestInterface $request, $arguments = null)
    {
        $session   = session();
        $person_id = (int) $session->get('person_id');
        $is_ajax   = $request instanceof IncomingRequest
            && $request->getHeaderLine('X-Requested-With') === 'XMLHttpRequest';

        if ($person_id < 1) {
            return $is_ajax ? $this->unauthorized() : null;
        }

        $token = $session->get(Employee::SESSION_TOKEN_KEY);
        if (! is_string($token) || $token === '') {
            $this->clear_session(false);

            return $is_ajax ? $this->unauthorized() : redirect()->to('login');
        }

        $db = Database::connect();
        if (! $db->fieldExists('active_login', 'employees')) {
            $this->clear_session(false);

            return $is_ajax ? $this->unauthorized() : redirect()->to('login');
        }

        $employee = model(Employee::class);
        if (! $employee->validate_active_login($person_id, $token)) {
            // A deleted employee is signed out too, but not because of another PC.
            $this->clear_session((int) ($employee->get_info($person_id)->deleted ?? 1) === 0);

            return $is_ajax ? $this->unauthorized() : redirect()->to('login');
        }

        return null;
    }

    /**
     * Leaves responses unchanged after the controller runs.
     *
     * @param list<string>|null $arguments
     */
    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return null;
    }

    /**
     * Clears every session value while optionally preserving the takeover message marker.
     */
    private function clear_session(bool $signed_out_elsewhere): void
    {
        $session = session();
        $keys    = array_unique(array_merge(
            array_keys($session->get()),
            array_keys($session->getFlashdata()),
            array_keys($session->getTempdata()),
            ['__ci_vars'],
        ));

        if ($keys !== []) {
            $session->remove($keys);
        }

        if ($signed_out_elsewhere) {
            $session->set('signed_out_elsewhere', true);
        }
    }

    /**
     * Returns a compact response for background requests so callers never receive login HTML.
     */
    private function unauthorized(): ResponseInterface
    {
        return service('response')
            ->setStatusCode(401)
            ->setHeader(self::RESPONSE_HEADER, '1')
            ->setJSON(['message' => 'login_required']);
    }
}
