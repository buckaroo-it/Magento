<?php
/**
 * NOTICE OF LICENSE
 *
 * This source file is subject to the MIT License
 * It is available through the world-wide-web at this URL:
 * https://tldrlegal.com/license/mit-license
 * If you are unable to obtain it through the world-wide-web, please send an email
 * to support@buckaroo.nl so we can send you a copy immediately.
 *
 * DISCLAIMER
 *
 * Do not edit or add to this file if you wish to upgrade this module to newer
 * versions in the future. If you wish to customize this module for your
 * needs please contact support@buckaroo.nl for more information.
 *
 * @copyright Copyright (c) Buckaroo B.V.
 * @license   https://tldrlegal.com/license/mit-license
 */
class Buckaroo_Buckaroo3Extended_Test_Unit_Model_Response_ReturnTest
    extends Buckaroo_Buckaroo3Extended_Test_Framework_Buckaroo_Test_TestCase
{
    /**
     * @return array
     */
    public function orderProvider()
    {
        return array(
            'new'                    => array('new', false, false, true),
            'canceled'               => array('canceled', false, false, true),
            'processing'             => array('processing', false, false, false),
            'new with an invoice'    => array('new', true, false, false),
            'new, payment is booked' => array('new', false, true, false),
        );
    }

    /**
     * @param string $state
     * @param bool   $hasInvoices
     * @param bool   $isPaid
     * @param bool   $expected
     *
     * @dataProvider orderProvider
     */
    public function testIsOrderUnpaid($state, $hasInvoices, $isPaid, $expected)
    {
        $payment = Mage::getModel('sales/order_payment');
        if ($isPaid) {
            $payment->setAdditionalInformation('buckaroo_paid_transaction', 'KEY');
        }

        $order = $this->getMockBuilder('Mage_Sales_Model_Order')
            ->setMethods(array('getPayment', 'hasInvoices'))
            ->getMock();
        $order->method('getPayment')->willReturn($payment);
        $order->method('hasInvoices')->willReturn($hasInvoices);
        $order->setData('state', $state);

        $instance = Mage::getModel('buckaroo3extended/response_return', array('order' => $order));

        $this->assertSame($expected, $this->invokeMethod($instance, '_isOrderUnpaid'));
    }
}
