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
class Buckaroo_Buckaroo3Extended_Test_Unit_Model_Refund_Request_AbstractTest
    extends Buckaroo_Buckaroo3Extended_Test_Framework_Buckaroo_Test_TestCase
{
    /**
     * @return array
     */
    public function refundProvider()
    {
        return array(
            'full'                    => array(24.95, array('IDEAL' => 14.95, 'CARD' => 10.0)),
            'only the remaining part' => array(14.95, array('IDEAL' => 14.95)),
            'a part of the giftcard'  => array(20.0, array('IDEAL' => 14.95, 'CARD' => 5.05)),
            'too much'                => array(25.0, false),
        );
    }

    /**
     * @param float       $amount
     * @param array|false $expected
     *
     * @dataProvider refundProvider
     */
    public function testRefundIsSplitOverTheGiftcardAndTheRemainingAmount($amount, $expected)
    {
        $invoice = $this->getMockBuilder('Mage_Sales_Model_Order_Invoice')->setMethods(array('load'))->getMock();
        $invoice->method('load')->willReturnSelf();
        $invoice->setTransactionId('IDEAL');
        $this->setModelMock('sales/order_invoice', $invoice);

        $payment = Mage::getModel('sales/order_payment');
        $payment->setAdditionalInformation(
            'buckaroo_giftcard_payments', array('CARD' => array('amount' => 10.0, 'type' => 'vvvgiftcard'))
        );
        $order = Mage::getModel('sales/order');
        $order->setBaseGrandTotal(14.95);

        $instance = $this->getMockBuilder('Buckaroo_Buckaroo3Extended_Model_Refund_Request_Abstract')
            ->disableOriginalConstructor()
            ->setMethods(null)
            ->getMock();
        $instance->setPayment($payment);
        $instance->setMethod('ideal');
        $this->setProperty('_order', $order, $instance);

        $transactionManager = Mage::getModel('buckaroo3extended/transactionManager');
        $this->invokeMethod($instance, '_addPartialPayments', array($transactionManager));
        $result = $transactionManager->refundTransaction($amount);

        if ($expected === false) {
            $this->assertFalse($result);
            return;
        }

        $this->assertEquals(array_keys($expected), array_keys($result));
        foreach ($expected as $key => $part) {
            $this->assertEqualsWithDelta($part, $result[$key], 0.001);
        }
    }
}
