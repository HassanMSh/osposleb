<?php

namespace App\Models;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\HTTP\IncomingRequest;
use JsonException;

/**
 * Inserts immutable audit records on the caller's database connection.
 */
class Audit_log
{
    /**
     * Uses the caller's database connection so inserts join its transaction.
     */
    public function __construct(private BaseConnection $db)
    {
    }

    /**
     * Inserts one audit line and returns false if the row or JSON cannot be saved.
     *
     * Keeps the address of the PC that sent the request, so the owner can tell registers apart.
     *
     * @param array{employee_id:int, action:string, record_type:string, record_id:int, old_values?:array|null, new_values?:array|null, ip_address?:string|null} $line
     */
    public function insert(array $line): bool
    {
        try {
            $employee = $this->db->table('people')
                ->select('first_name, last_name')
                ->where('person_id', $line['employee_id'])
                ->get()
                ->getRowArray();

            if ($employee === null) {
                return false;
            }

            // The address of the PC that sent the web request; none for the command line.
            $request    = is_cli() ? null : service('request');
            $ip_address = array_key_exists('ip_address', $line)
                ? $line['ip_address']
                : ($request instanceof IncomingRequest ? substr($request->getIPAddress(), 0, 45) : null);

            $old_values = array_key_exists('old_values', $line) && $line['old_values'] !== null
                ? json_encode($line['old_values'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)
                : null;
            $new_values = array_key_exists('new_values', $line) && $line['new_values'] !== null
                ? json_encode($line['new_values'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)
                : null;

            return (bool) $this->db->table('audit_log')->insert([
                'created_at'    => date('Y-m-d H:i:s'),
                'employee_id'   => $line['employee_id'],
                'employee_name' => html_entity_decode(trim($employee['first_name'] . ' ' . $employee['last_name']), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'ip_address'    => $ip_address,
                'action'        => $line['action'],
                'record_type'   => $line['record_type'],
                'record_id'     => $line['record_id'],
                'old_values'    => $old_values,
                'new_values'    => $new_values,
            ]);
        } catch (JsonException $exception) {
            log_message('error', 'The audit line could not be encoded: ' . $exception->getMessage());

            return false;
        } catch (DatabaseException $exception) {
            // With database debugging on (outside production) a failed insert throws; the caller must still get false.
            log_message('error', 'The audit line could not be written: ' . $exception->getMessage());

            return false;
        }
    }
}
