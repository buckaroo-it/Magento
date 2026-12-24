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
class Buckaroo_Buckaroo3Extended_Test_Unit_NotifyControllerTest
    extends Buckaroo_Buckaroo3Extended_Test_Framework_Buckaroo_Test_TestCase
{
    const ORDER_KEY = 'ORDERKEY';
    const GROUP_KEY = 'GROUPKEY';

    public static function setUpBeforeClass()
    {
        // Controller classes aren't loaded through autoload, so they need to be loaded manually
        // @codingStandardsIgnoreLine
        require_once(__DIR__ . '/../../../controllers/NotifyController.php');
    }

    /**
     * @param string $method
     * @param bool   $isPaid
     *
     * @return Mage_Sales_Model_Order
     */
    protected function _getOrder($method, $isPaid)
    {
        $payment = Mage::getModel('sales/order_payment');
        $payment->setMethod($method);
        if ($isPaid) {
            $payment->setAdditionalInformation('buckaroo_paid_transaction', self::ORDER_KEY);
        }

        $order = $this->getMockBuilder('Mage_Sales_Model_Order')
            ->setMethods(array('getPayment', 'hasInvoices', 'canCancel', 'save'))
            ->getMock();
        $order->method('getPayment')->willReturn($payment);
        $order->method('hasInvoices')->willReturn(false);
        $order->method('canCancel')->willReturn(false);
        $order->method('save')->willReturnSelf();
        $order->setTransactionKey(self::ORDER_KEY);

        return $order;
    }

    /**
     * @return array
     */
    public function groupPushProvider()
    {
        $giftcards = 'buckaroo3extended_giftcards';

        return array(
            'successful'                 => array($giftcards, '190', false, true, true, self::GROUP_KEY),
            'successful, amount too low' => array($giftcards, '190', false, false, true, self::ORDER_KEY),
            'pending'                    => array($giftcards, '792', false, true, false, self::ORDER_KEY),
            'failed'                     => array($giftcards, '490', false, true, false, self::ORDER_KEY),
            'order is already paid'      => array($giftcards, '190', true, true, false, self::ORDER_KEY),
            'other payment method'       => array(
                'buckaroo3extended_ideal', '190', false, true, false, self::ORDER_KEY
            ),
        );
    }

    /**
     * A push of a group of payments, while the order has another transaction key.
     *
     * @param string $method
     * @param string $status
     * @param bool   $isPaid
     * @param bool   $isAmountSufficient
     * @param bool   $isProcessed
     * @param string $expectedKey
     *
     * @dataProvider groupPushProvider
     */
    public function testGroupPush($method, $status, $isPaid, $isAmountSufficient, $isProcessed, $expectedKey)
    {
        $push = $this->getMockBuilder('Buckaroo_Buckaroo3Extended_Model_Response_Push')
            ->disableOriginalConstructor()
            ->setMethods(array('isPaidAmountSufficient', 'processPush'))
            ->getMock();
        $push->method('isPaidAmountSufficient')->willReturn($isAmountSufficient);
        $push->expects($isProcessed ? $this->once() : $this->never())->method('processPush')->willReturn(true);
        $this->setModelMock('buckaroo3extended/response_push', $push);

        $order    = $this->_getOrder($method, $isPaid);
        $instance = $this->getMockBuilder('Buckaroo_Buckaroo3Extended_NotifyController')
            ->disableOriginalConstructor()
            ->setMethods(array('getAbstractModule'))
            ->getMock();
        $this->setProperty('_order', $order, $instance);
        $this->setProperty(
            '_postArray',
            array(
                'brq_amount'             => '155.00',
                'brq_currency'           => 'EUR',
                'brq_invoicenumber'      => '100000001',
                'brq_statuscode'         => $status,
                'brq_transaction_method' => '',
                'brq_transaction_type'   => 'I150',
                'brq_transactions'       => self::GROUP_KEY,
            ),
            $instance
        );

        list(, $processed) = $this->invokeMethod($instance, '_processPushAccordingToType');

        $this->assertTrue($processed);
        $this->assertEquals($expectedKey, $order->getTransactionKey());
    }
}
