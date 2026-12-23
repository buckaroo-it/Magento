<?php
class Buckaroo_Buckaroo3Extended_Model_PaymentMethods_Giftcards_Observer extends Buckaroo_Buckaroo3Extended_Model_Observer_Abstract
{
    protected $_code = 'buckaroo3extended_giftcards';
    protected $_method = 'giftcards';

    public function buckaroo3extended_request_addservices(Varien_Event_Observer $observer)
    {
        if($this->_isChosenMethod($observer) === false) {
            return $this;
        }

        $request = $observer->getRequest();

        $vars = $request->getVars();

        $array = array();
        if (Mage::getStoreConfig('buckaroo/buckaroo3extended_' .  $this->_method . '/use_creditmanagement', Mage::app()->getStore()->getStoreId())) {
            $array['creditmanagement'] = array(
                    'action'    => 'Invoice',
                    'version'   => 1,
            );
        }

        if (array_key_exists('services', $vars) && is_array($vars['services'])) {
            $vars['services'] = array_merge($vars['services'], $array);
        } else {
            $vars['services'] = $array;
        }

        $request->setVars($vars);

        return $this;
    }

    public function buckaroo3extended_request_addcustomvars(Varien_Event_Observer $observer)
    {
        if($this->_isChosenMethod($observer) === false) {
            return $this;
        }

        $request = $observer->getRequest();
        $vars = $request->getVars();

        if (Mage::getStoreConfig('buckaroo/buckaroo3extended_' . $this->_method . '/use_creditmanagement', Mage::app()->getStore()->getStoreId())) {
            $this->_addCustomerVariables($vars);
            $this->_addCreditManagement($vars);
            $this->_addAdditionalCreditManagementVariables($vars);
        }

        $availableCards = Mage::getStoreConfig('buckaroo/buckaroo3extended_giftcards/cards_allowed', Mage::app()->getStore()->getId());
        if (empty($availableCards)) {
            Mage::throwException('no giftcards available');
        }

        $availableCards .= ',ideal';

        $parameters_array = [];
        $order = $observer->getOrder();
        $payment = $order->getPayment();
      
        if($currentgiftcard = $payment->getAdditionalInformation('currentgiftcard')){
            $availableCards = $currentgiftcard;
            $parameters_array = [
                'IntersolveCardnumber' => $payment->getAdditionalInformation('IntersolveCardnumber'),
                'IntersolvePin' => $payment->getAdditionalInformation('IntersolvePin'),
            ];
        }

        $array = array(
            'servicesSelectableByClient' => $availableCards,
            'continueOnImcomplete'       => 'RedirectToHTML'
        );

        $array = array_merge($array, $parameters_array);

        if (array_key_exists('customVars', $vars)) {
            $vars['customVars'] = array_merge($vars['customVars'], $array);
        } else {
            $vars['customVars'] = $array;
        }

        $request->setVars($vars);

        if($alreadyPaid = Mage::getModel('buckaroo3extended/paymentMethods_giftcards_process')->getAlreadyPaid($order->getIncrementId())){
            if ($alreadyPaid > 0 && $alreadyPaid < (float) $order->getBaseGrandTotal() - 0.01) {
                //the giftcards do not cover the order; do not book it as paid
                Mage::throwException(
                    Mage::helper('buckaroo3extended')->__(
                        'The giftcards do not cover the total amount. Please choose a payment method for the remaining amount.'
                    )
                );
            }

            if($alreadyPaid > 0){
                $returnLocation = Mage::getStoreConfig('buckaroo/buckaroo3extended_advanced/success_redirect', $order->getStoreId());
                $returnUrl = Mage::getUrl($returnLocation, array('_secure' => true));
                Mage::app()->getResponse()->setRedirect($returnUrl)->sendResponse(); die();
            }
        }
        
        return $this;
    }

    public function buckaroo3extended_request_setmethod(Varien_Event_Observer $observer)
    {
        if($this->_isChosenMethod($observer) === false) {
            return $this;
        }

        $request = $observer->getRequest();

        $codeBits = explode('_', $this->_code);
        $code = end($codeBits);
        $request->setMethod($code);

        return $this;
    }

    protected function _isChosenMethod($observer)
    {
        $ret = false;

        if (null === $observer->getOrder()) {
            return false;
        }

        $chosenMethod = $observer->getOrder()->getPayment()->getMethod();

        if ($chosenMethod === $this->_code) {
            $ret = true;
        }

        return $ret;
    }

    public function buckaroo3extended_push_custom_processing($observer)
    {
        if($this->_isChosenMethod($observer) === false) {
            return $this;
        }

        $push = $observer->getPush();
        $postData = $push->getPostArray();
        $order = $observer->getOrder();

        // Add transaction to transactionManager for managing (partial) refunds
        // with different payment methods
        //The part that is paid with a giftcard arrives as 'Processing'. The part that is paid for the remaining amount
        //(for example iDEAL) arrives as a successful 'Collecting' push that belongs to the partial payment. The push
        //of the combined transaction has no payment method and is not a payment of its own.
        $isGiftcardPart = !empty($postData['brq_mutationtype']) && $postData['brq_mutationtype'] == 'Processing';
        $isRemainingPart = !empty($postData['brq_mutationtype'])
            && $postData['brq_mutationtype'] == 'Collecting'
            && !empty($postData['brq_relatedtransaction_partialpayment'])
            && !empty($postData['brq_transaction_method'])
            && isset($postData['brq_statuscode'])
            && $postData['brq_statuscode'] == '190';

        if ($isGiftcardPart || $isRemainingPart) {
            $payment = $order->getPayment();
            $transactions = $payment->getAdditionalInformation('transactions');

            /** @var $transactionManager Buckaroo_Buckaroo3Extended_Model_TransactionManager */
            $transactionManager = Mage::getModel('buckaroo3extended/transactionManager');
            $transactionManager->setTransactionArray($transactions);

            $transactionKey = $postData['brq_transactions'];
            $amount = $postData['brq_amount'];
            $method = $postData['brq_transaction_method'];

            $transactions = $transactionManager->addDebitTransaction($transactionKey, $amount, $method);

            $payment->setAdditionalInformation('transactions', $transactions);
            $payment->save();
        }

        //Partial payment
        if (!empty($postData['brq_relatedtransaction_partialpayment'])) {
            if ($postData['brq_amount'] < $order->getGrandTotal()) {

                $order->setTransactionKey($postData['brq_relatedtransaction_partialpayment']);

                $processingPaymentStatus  = Mage::getStoreConfig('buckaroo/buckaroo3extended_giftcards/order_status_giftcard', $order->getStoreId());
                //an order that is already paid keeps its status
                $isPaid = $order->hasInvoices()
                    || $order->getPayment()->getAdditionalInformation('buckaroo_paid_transaction');
                if (!empty($processingPaymentStatus) && !$isPaid) {
                    $order->setStatus($processingPaymentStatus);
                }

                $order->save();
                $push->setCustomResponseProcessing(true);
            }
        }
    }


    public function buckaroo3extended_return_custom_processing($observer)
    {
        if($this->_isChosenMethod($observer) === false) {
            return $this;
        }

        $return = $observer->getReturn();
        $postData = $return->getPostArray();
        $order = $observer->getOrder();
        $code = $order->getPayment()->getMethodInstance()->getCode();
        if ($code == 'buckaroo3extended_giftcards' && $postData['brq_statuscode'] == 190 && $postData['brq_amount'] < $order->getGrandTotal()){
            $return->setCustomResponseProcessing(true);
            $return->customSuccess();
        }

        if ($code == 'buckaroo3extended_giftcards' && $postData['brq_statuscode'] == 890 && $postData['brq_amount'] < $order->getGrandTotal()) {
            $return->setCustomResponseProcessing(true);
            $return->customFailed();
        }
    }

    public function buckaroo3extended_refund_request_setmethod(Varien_Event_Observer $observer)
    {
        if($this->_isChosenMethod($observer) === false) {
            return $this;
        }

        $request = $observer->getRequest();

        $codeBits = explode('_', $this->_code);
        $code = end($codeBits);
        $request->setMethod($code);

        return $this;
    }

    /**
     * @param Varien_Event_Observer $observer
     *
     * @return $this
     */
    public function buckaroo3extended_refund_request_addservices(Varien_Event_Observer $observer)
    {
        if ($this->_isChosenMethod($observer) === false) {
            return $this;
        }

        $request = $observer->getRequest();
        $this->_order = $request->getOrder();
        $vars = $request->getVars();
        $_method = $this->getMethod();


        $array = array(
            'action' => 'Refund',
            'version' => 1
        );

        if (array_key_exists('services', $vars) && is_array($vars['services'][$_method])) {
            $vars['services'][$_method] = array_merge($vars['services'][$_method], $array);
        } else {
            $vars['services'][$_method] = $array;
        }

        $request->setVars($vars);

        return $this;
    }

    /**
     * @param Varien_Event_Observer $observer
     *
     * @return $this
     */
    public function buckaroo3extended_refund_request_addcustomvars(Varien_Event_Observer $observer)
    {
        return $this;
    }
}
