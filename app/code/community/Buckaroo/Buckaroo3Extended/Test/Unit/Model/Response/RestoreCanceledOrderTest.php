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
class Buckaroo_Buckaroo3Extended_Test_Unit_Model_Response_RestoreCanceledOrderTest
    extends Buckaroo_Buckaroo3Extended_Test_Framework_Buckaroo_Test_TestCase
{
    /**
     * @return array
     */
    public function orderProvider()
    {
        return array(
            'canceled and unpaid'        => array('canceled', false, true, true),
            'canceled after it was paid' => array('canceled', true, true, false),
            'only authorized'            => array('canceled', false, false, false),
            'not canceled'               => array('new', false, true, false),
        );
    }

    /**
     * @param string $state
     * @param bool   $isPaid
     * @param bool   $canPushInvoice
     * @param bool   $isRestored
     *
     * @dataProvider orderProvider
     */
    public function testRestoreCanceledOrder($state, $isPaid, $canPushInvoice, $isRestored)
    {
        $method = $this->getMockBuilder('Buckaroo_Buckaroo3Extended_Model_PaymentMethods_Ideal_PaymentMethod')
            ->disableOriginalConstructor()
            ->setMethods(array('canPushInvoice'))
            ->getMock();
        $method->method('canPushInvoice')->willReturn($canPushInvoice);

        $payment = $this->getMockBuilder('Mage_Sales_Model_Order_Payment')
            ->setMethods(array('getMethodInstance'))
            ->getMock();
        $payment->method('getMethodInstance')->willReturn($method);
        if ($isPaid) {
            $payment->setAdditionalInformation('buckaroo_paid_transaction', 'KEY');
        }

        $item = $this->getMockBuilder('Mage_Sales_Model_Order_Item')->setMethods(array('getChildrenItems'))->getMock();
        $item->method('getChildrenItems')->willReturn(array());
        $item->setProductId(1)->setQtyOrdered(2)->setQtyCanceled(2);

        $order = $this->getMockBuilder('Mage_Sales_Model_Order')
            ->setMethods(array('getPayment', 'hasInvoices', 'getAllItems', 'save', 'addStatusHistoryComment'))
            ->getMock();
        $order->method('getPayment')->willReturn($payment);
        $order->method('hasInvoices')->willReturn(false);
        $order->method('getAllItems')->willReturn(array($item));
        $order->method('save')->willReturnSelf();
        $order->method('addStatusHistoryComment')->willReturn(new Varien_Object());
        $order->setData('state', $state)->setTotalCanceled(20);

        $push = $this->getMockBuilder('Buckaroo_Buckaroo3Extended_Model_Response_Push')
            ->disableOriginalConstructor()
            ->setMethods(array('_subtractStock'))
            ->getMock();
        $push->expects($isRestored ? $this->once() : $this->never())->method('_subtractStock')->with(1, 2);
        $push->setCurrentOrder($order);
        $push->setPostArray(array());

        $this->invokeMethod($push, '_restoreCanceledOrder', array(array('processing', 'processing')));

        $this->assertEquals($isRestored ? 'processing' : $state, $order->getState());
        $this->assertEquals($isRestored ? 0 : 2, $item->getQtyCanceled());
        $this->assertEquals($isRestored ? 0 : 20, $order->getTotalCanceled());
    }
}
