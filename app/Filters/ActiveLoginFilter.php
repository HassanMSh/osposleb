<?php

namespace App\Filters;

use App\Models\Employee;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RedirectResponse;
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

        $login_cookie   = $session->get('login_cookie');
        $browser_cookie = $request instanceof IncomingRequest ? $request->getCookie('ospos_login') : null;
        if (! is_string($login_cookie)
            || $login_cookie === ''
            || ! is_string($browser_cookie)
            || ! hash_equals($login_cookie, $browser_cookie)
        ) {
            $this->sign_out_keeping_work();

            return $is_ajax ? $this->unauthorized() : $this->redirect_to_login();
        }

        $token = $session->get(Employee::SESSION_TOKEN_KEY);
        if (! is_string($token) || $token === '') {
            $this->sign_out_keeping_work();

            return $is_ajax ? $this->unauthorized() : $this->redirect_to_login();
        }

        $db = Database::connect();
        if (! $db->fieldExists('active_login', 'employees')) {
            $this->sign_out_keeping_work();

            return $is_ajax ? $this->unauthorized() : $this->redirect_to_login();
        }

        $employee = model(Employee::class);
        if (! $employee->validate_active_login($person_id, $token)) {
            // A deleted employee is signed out too, but not because of another PC.
            $this->clear_session((int) ($employee->get_info($person_id)->deleted ?? 1) === 0);

            return $is_ajax ? $this->unauthorized() : $this->redirect_to_login();
        }

        $now           = time();
        $last_use      = $session->get('last_use');
        $idle_limit    = Employee::idle_sign_out_minutes() * 60;
        $last_use      = is_numeric($last_use) ? (int) $last_use : 0;
        $is_idle_check = $request instanceof IncomingRequest && preg_match('~(?:^|/)home/idleCheck/?$~', $request->getUri()->getPath()) === 1;
        $accepts_html  = $request instanceof IncomingRequest && stripos($request->getHeaderLine('Accept'), 'text/html') !== false;

        // A page navigation can refresh a live session, but cannot revive one that has expired.
        // The idle check is never a page opened by the user, so it only counts through its header.
        $is_navigation = ! $is_ajax && $accepts_html && ! $is_idle_check;
        if ($is_navigation && $now - $last_use > $idle_limit) {
            $this->sign_out_keeping_work(true);

            return redirect()->to('login');
        }

        // The header reports the seconds since the last click, key or scan, so a background
        // request or an idle check never moves last_use past the real input.
        if ($is_ajax && $request instanceof IncomingRequest) {
            $idle_header  = $request->getHeaderLine('X-OSPOS-Idle');
            $idle_seconds = filter_var($idle_header, FILTER_VALIDATE_INT);
            if ($idle_seconds !== false && $idle_seconds >= 0) {
                $candidate = $now - $idle_seconds;
                if ($candidate - $last_use <= $idle_limit) {
                    $last_use = max($last_use, $candidate);
                    $session->set('last_use', $last_use);
                }
            }
        } elseif ($is_navigation) {
            $last_use = $now;
            $session->set('last_use', $last_use);
        }

        if ($now - $last_use > $idle_limit) {
            $this->sign_out_keeping_work(true);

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
     * Releases this login and its login-only session values while keeping open work.
     */
    private function sign_out_keeping_work(bool $signed_out_idle = false): void
    {
        model(Employee::class)->release_active_login();
        session()->remove(Employee::LOGIN_SESSION_KEYS);
        model(Employee::class)->expire_login_cookie();

        if ($signed_out_idle) {
            session()->set('signed_out_idle', Employee::idle_sign_out_minutes());
        }
    }

    /**
     * Redirects to login and removes the browser-session login cookie on that response.
     */
    private function redirect_to_login(): RedirectResponse
    {
        $cookie   = config('Cookie');
        $response = redirect()->to('login');
        $response->deleteCookie('ospos_login', $cookie->domain, $cookie->path);

        return $response;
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
