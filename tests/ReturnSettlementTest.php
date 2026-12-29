<?php

namespace Tests;

use App\Libraries\Return_settlement;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Covers pure decimal settlement and integer LBP allocation arithmetic.
 *
 * @internal
 */
final class ReturnSettlementTest extends CIUnitTestCase
{
    /**
     * Returns the exact remaining dollar amount on the final part and stays stable when the cart is set again.
     */
    public function testFinishingPartUsesTheRemainingAmountIdempotently(): void
    {
        $cart = [
            1 => [
                'item_id'             => 7,
                'return_sale_id'      => 21,
                'return_line'         => 3,
                'quantity'            => '-1.00000000',
                'discounted_total'    => '-2.55',
                'sale_discount_share' => '0.00',
                'return_settlement'   => [
                    'remaining_quantity'           => '1.00000000',
                    'remaining_net'                => '2.54',
                    'remaining_taxes'              => [],
                    'fingerprint'                  => 'receipt-state',
                    'receipt_remaining_net'        => '2.54',
                    'receipt_remaining_quantities' => [3 => '1.00000000', 4 => '1'],
                ],
            ],
        ];

        $cart = Return_settlement::applyToCart($cart);
        $this->assertSame('-0.01', $cart[1]['sale_discount_share']);

        $cart = Return_settlement::applyToCart($cart);
        $this->assertSame('-0.01', $cart[1]['sale_discount_share']);
    }

    /**
     * Restores the ordinary part share after a finishing quantity is edited down and caps a part at zero or less.
     */
    public function testChangingFromFinishingToPartialRestoresNormalShareAndCapsTheBalance(): void
    {
        $cart = [
            1 => [
                'item_id'             => 7,
                'return_sale_id'      => 21,
                'return_line'         => 3,
                'quantity'            => '-3.00000000',
                'discounted_total'    => '-7.65',
                'sale_discount_share' => '0.00',
                'return_settlement'   => [
                    'remaining_quantity'           => '3.00000000',
                    'remaining_net'                => '7.64',
                    'remaining_taxes'              => [],
                    'fingerprint'                  => 'receipt-state',
                    'receipt_remaining_net'        => '7.64',
                    'receipt_remaining_quantities' => [3 => '3.00000000', 4 => '1'],
                ],
            ],
        ];

        $cart = Return_settlement::applyToCart($cart);
        $this->assertSame('-0.01', $cart[1]['sale_discount_share']);

        $cart[1]['quantity']            = '-1.00000000';
        $cart[1]['discounted_total']    = '-2.55';
        $cart[1]['sale_discount_share'] = '0.00';
        $cart                           = Return_settlement::applyToCart($cart);
        $this->assertSame('0.00', $cart[1]['sale_discount_share']);

        $cart[1]['return_settlement']['remaining_net'] = '1.00';
        $cart                                          = Return_settlement::applyToCart($cart);
        $this->assertSame('-1.55', $cart[1]['sale_discount_share']);
    }

    /**
     * Allocates integer thousand-LL reduction steps by largest remainder and returns every step.
     */
    public function testLargestRemainderAllocationKeepsTheWholeAmount(): void
    {
        $allocation = Return_settlement::allocateLargestRemainder(7, [1 => '5', 2 => '3', 3 => '2']);

        $this->assertSame([1 => 4, 2 => 2, 3 => 1], $allocation);
        $this->assertSame(7, array_sum($allocation));
    }
}
