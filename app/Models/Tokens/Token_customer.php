<?php

namespace App\Models\Tokens;

use App\Libraries\Sale_lib;
use App\Models\Customer;

/**
 * Token_customer class
 */
class Token_customer extends Token
{
    private array $customer_info;
    private Sale_lib $sale_lib;

    /**
     * @param array $customer_info Customer of a saved sale. Without it the customer of the open sale is used.
     */
    public function __construct(array $customer_info = [])
    {
        parent::__construct();
        $this->customer_info = $customer_info;
        $this->sale_lib      = new Sale_lib();
    }

    public function token_id(): string
    {
        return 'CU';
    }

    public function get_value(): string
    {
        // A saved sale brings its own customer, who may not be the customer of the sale open on the till.
        if (! empty($this->customer_info)) {
            return trim(($this->customer_info['first_name'] ?? '') . ' ' . ($this->customer_info['last_name'] ?? ''));
        }

        // Substitute customer info
        $customer_id = $this->sale_lib->get_customer();
        if ($customer_id != NEW_ITEM) {
            $customer      = model(Customer::class);
            $customer_info = $customer->get_info($customer_id);

            if ($customer_info != '') {
                return trim($customer_info->first_name . ' ' . $customer_info->last_name);
            }
        }

        return '';
    }
}
