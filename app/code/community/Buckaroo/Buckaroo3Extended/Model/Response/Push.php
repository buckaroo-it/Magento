<?php
class Buckaroo_Buckaroo3Extended_Model_Response_Push extends Buckaroo_Buckaroo3Extended_Model_Response_Abstract
{
    const PAYMENTCODE = 'buckaroo3extended';
    const BUCK_PUSH_ACCEPT_AUTHORIZE_TYPE = 'I013';

    /**
     * @var Mage_Sales_Model_Order
     */
    protected $_order = '';

    protected $_postArray = '';
    protected $_debugEmail = '';
    protected $_method = '';

    protected $creditCardMethods = array(
        'mastercard',
        'visa'
    );

    public function setCurrentOrder($order)
    {
        $this->_order = $order;
    }

    public function getCurrentOrder()
    {
        return $this->_order;
    }

    public function setPostArray($array)
    {
        $this->_postArray = $array;
    }

    public function getPostArray()
    {
        return $this->_postArray;
    }

    public function setMethod($method)
    {
        $this->_method = $method;
    }

    public function getMethod()
    {
        return $this->_method;
    }

    public function setDebugEmail($debugEmail)
    {
        $this->_debugEmail = $debugEmail;
    }

    public function getDebugEmail()
    {
        return $this->_debugEmail;
    }

    public function __construct($data = array())
    {
        if (!empty($data['order'])) {
            $this->setCurrentOrder($data['order']);
        }

        if (!empty($data['postArray'])) {
            $this->setPostArray($data['postArray']);
        }

        if (!empty($data['debugEmail'])) {
            $this->setDebugEmail($data['debugEmail']);
        }

        if (!empty($data['method'])) {
            $this->setMethod($data['method']);
        }
    }

    /**
     * Processes 'pushes' receives from Buckaroo with the purpose of updating an order or payment.
     *
     * @return bool
     */
    public function processPush()
    {
        $response = $this->_parsePostResponse($this->_postArray['brq_statuscode']);

        Mage::helper('buckaroo3extended')->devLog(__METHOD__, 1, $this->_postArray);

        //check if the push is valid and if the order can be updated
        list($canProcess, $canUpdate) = $this->_canProcessPush(false, $response);

        $this->_debugEmail .= "Can the order be processed? " . $canProcess . "\n"."Can the order be updated? " . $canUpdate . "\n";

        if (!$canProcess) {
            return false;
        }

        if ($this->_isStalePush()) {
            $this->_debugEmail .= "This push is older than one that was already processed and is ignored. \n";
            return false;
        }

        if ($canProcess && !$canUpdate) {

            // related transactions can be blocked when group transaction is sent.
            // still add transaction to transactionManager
            if (isset($this->_postArray['brq_relatedtransaction_partialpayment'])) {
                $payment = $this->_order->getPayment();
                $transactions = $payment->getAdditionalInformation('transactions');

                /** @var $transactionManager Buckaroo_Buckaroo3Extended_Model_TransactionManager */
                $transactionManager = Mage::getModel('buckaroo3extended/transactionManager');
                $transactionManager->setTransactionArray($transactions);

                $transactionKey = $this->_postArray['brq_transactions'];
                $amount = $this->_postArray['brq_amount'];
                $method = $this->_postArray['brq_transaction_method'];

                $transactions = $transactionManager->addDebitTransaction($transactionKey, $amount, $method);

                $payment->setAdditionalInformation('transactions', $transactions);
                $payment->save();
            }

            //if the order cant be updated, try to add a notification to the status history instead
            $response = $this->_parsePostResponse($this->_postArray['brq_statuscode']);
            $this->_addNote($response['message'], $this->_method);
            return false;
        }

        $paymentMethod = $this->_order->getPayment()->getMethod();

        if ($paymentMethod == 'buckaroo3extended_giftcards') {
            Mage::dispatchEvent('buckaroo3extended_push_custom_processing', array('push' => $this, 'order' => $this->getCurrentOrder()));

            if ($this->getCustomResponseProcessing()) {
                return true;
            }
        }

        $newStates = $this->getNewStates($response['status']);

        $this->_debugEmail .= "Response received: " . var_export($response, true) . "\n\n";
        $this->_debugEmail .= "Current state: " . $this->_order->getState() . "\nCurrent status: " . $this->_order->getStatus() . "\n";
        $this->_debugEmail .= "New state: " . $newStates[0] . "\nNew status: " . $newStates[1] . "\n\n";

        Mage::dispatchEvent('buckaroo3extended_push_custom_processing', array(
            'push' => $this,
            'order' => $this->getCurrentOrder(),
            'response' => $response,
            'responseobject' => $this->_postArray,
        ));

        if ($this->getCustomResponseProcessing()) {
            return true;
        }

        switch ($response['status'])
        {
            case self::BUCKAROO_ERROR:
            case self::BUCKAROO_FAILED:               $updatedFailed = $this->_processFailed($newStates, $response['message']);
                break;
            case self::BUCKAROO_SUCCESS:           $updatedSuccess = $this->_processSuccess($newStates, $response['message']);
                break;
            case self::BUCKAROO_NEUTRAL:           $this->_addNote($response['message']);
                break;
            case self::BUCKAROO_PENDING_PAYMENT:   $updatedPendingPayment = $this->_processPendingPayment($newStates, $response['message']);
                break;
            case self::BUCKAROO_INCORRECT_PAYMENT: $updatedIncorrectPayment = $this->_processIncorrectPayment($newStates);
                break;
        }

        //revert the original status in order complete the whole process like it should.
        if (isset($originalResponseStatus)) {
            if($response['status'] == self::BUCKAROO_NEUTRAL){
                $response['status'] = $originalResponseStatus;
            }
        }

        Mage::dispatchEvent(
            'buckaroo3extended_push_custom_processing_after',
            array(
                'push' => $this,
                'order' => $this->getCurrentOrder(),
                'response' => $response
            )
        );

        if (isset($updatedFailed) && $updatedFailed) {
            $this->_debugEmail .= "Successfully updated 'failed' state and status \n";
        } elseif (isset($updatedSuccess) && $updatedSuccess) {
            $this->_debugEmail .= "Successfully updated 'success' state and status \n";
        } elseif (isset($updatedPendingPayment) && $updatedPendingPayment) {
            $this->_debugEmail .= "Successfully updated pending payment \n";
        } elseif (isset($updatedIncorrectPayment) && $updatedIncorrectPayment) {
            $this->_debugEmail .= "Successfully updated incorrect payment \n";
        } else {
            $this->_debugEmail .= "Order was not updated \n";
        }

        return true;
    }

    /**
     * @return bool
     * @throws Zend_Currency_Exception
     */
    public function processPartialTransferMessage()
    {
        $response = $this->_parsePostResponse($this->_postArray['brq_statuscode']);

        $description = Mage::helper('buckaroo3extended')->__($response['message']);
        $description .= " (#{$this->_postArray['brq_statuscode']})<br>";

        if ($this->_postArray['brq_currency'] == $this->_order->getBaseCurrencyCode()) {
            $currencyCode = $this->_order->getBaseCurrencyCode();
        } else {
            $currencyCode = $this->_order->getOrderCurrencyCode();
        }

        $brqAmount = Mage::app()->getLocale()->currency($currencyCode)->toCurrency($this->_postArray['brq_amount']);

        $description .= 'Partial amount of ' . $brqAmount . ' has been paid';

        $this->_order->addStatusHistoryComment($description)->save();

        return true;
    }

    /**
     * Whether the posted data carries a valid signature.
     *
     * @return bool
     */
    public function isAuthentic()
    {
        if (!$this->_fieldFormatIsValid()) {
            return false;
        }

        $received = isset($this->_postArray['brq_signature']) ? $this->_postArray['brq_signature'] : null;

        if ($this->_signatureMatches($this->_calculateSignature(), $received)) {
            return true;
        }

        //refund pushes are verified further on with every value url-decoded
        return isset($this->_postArray['brq_amount_credit'])
            && $this->_signatureMatches($this->_calculateRefundSignature(), $received);
    }

    /**
     * Checks the format of the fields that are used to update the order.
     *
     * @return bool
     */
    protected function _fieldFormatIsValid()
    {
        if (!$this->_postIsFlat()) {
            return false;
        }

        $fields = array(
            'brq_invoicenumber',
            'brq_statuscode',
            'brq_amount',
            'brq_amount_credit',
            'brq_currency',
            'brq_transactions',
            'brq_datarequest',
            'brq_transaction_method',
            'brq_transaction_type',
            'brq_primary_service',
            'brq_mutationtype',
        );

        foreach ($this->_postArray as $key => $value) {
            $key = strtolower($key);

            if ((in_array($key, $fields, true) || strpos($key, 'brq_relatedtransaction_') === 0)
                && urldecode($value) !== (string) $value
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return string
     */
    protected function _calculateRefundSignature()
    {
        $secret = Mage::helper('buckaroo3extended')->getSecretKey($this->_order->getStoreId());
        if ($secret === '' || !$this->_postIsFlat() || !$this->_postFieldsAreValid($this->_order->getStoreId())) {
            return '';
        }

        $origArray = $this->_postArray;
        unset($origArray['brq_signature']);

        $signatureString = '';
        foreach ($this->buckarooSort($origArray) as $key => $value) {
            $signatureString .= $key . '=' . urldecode($value);
        }

        return SHA1($signatureString . $secret);
    }

    /**
     * Checks if the post received is valid by checking its signature field.
     * This field is unique for every payment and every store.
     * Also calls method that checks if an order is able to be updated further.
     * Canceled, completed, holded etc. orders are not able to be updated
     *
     * @param bool $isReturn
     * @param array $response
     * @return array
     */
    protected function _canProcessPush($isReturn = false, $response = array())
    {
        $correctSignature = false;
        $canUpdate        = false;
        $signature        = $this->_calculateSignature();
        if ($this->_signatureMatches($signature, isset($this->_postArray['brq_signature']) ? $this->_postArray['brq_signature'] : null)) {
            $correctSignature = true;
        }

        //check if the order can receive further status updates
        if ($correctSignature === true) {
            $canUpdate = $this->_canUpdate($response);
        }

        $return = array(
            (bool) $correctSignature,
            (bool) $canUpdate,
        );
        return $return;
    }

    /**
     * Checks if the order can be updated by checking if its state and status is not
     * complete, closed, cancelled or holded and the order can be invoiced
     *
     * @param array $response
     *
     * @return boolean
     */
    protected function _canUpdate($response = array())
    {

        // Get successful state and status
        $completedStateAndStatus  = array('complete', 'complete');
        $cancelledStateAndStatus  = array('canceled', 'canceled');
        $holdedStateAndStatus     = array('holded', 'holded');
        $closedStateAndStatus     = array ('closed','closed');

        $currentStateAndStatus    = array($this->_order->getState(), $this->_order->getStatus());

        //prevent completed orders from recieving further updates
        if($completedStateAndStatus != $currentStateAndStatus
            // && $cancelledStateAndStatus != $currentStateAndStatus
            // && $holdedStateAndStatus    != $currentStateAndStatus
            // && $closedStateAndStatus    != $currentStateAndStatus
            // && $this->_order->canInvoice()
        ){
            return true;
        }

        //when payperemail is used and the order has the status other then success, and current pushed status is success; send email to shopowner
        if(!empty($response)
            && $response['status']                      == self::BUCKAROO_SUCCESS
            && $this->_order->getPayment()->getMethod() == 'buckaroo3extended_payperemail'
            && (
                $currentStateAndStatus    == $completedStateAndStatus
                || $currentStateAndStatus == $cancelledStateAndStatus
                || $currentStateAndStatus == $holdedStateAndStatus
                || $currentStateAndStatus == $closedStateAndStatus
               )
        ){
            $this->_sendDoubleTransactionEmail();
        }

        $this->_debugEmail .= "order already has succes, complete, closed, or holded state or can't be invoiced \n\n";


        return false;
    }

    /**
     * Send the shop owner and subscribers to the debug-email an email with the message that there is a double transaction
     */
    protected function _sendDoubleTransactionEmail()
    {

        $helper             = Mage::helper('buckaroo3extended');
        $orderId            = $this->_order->getIncrementId();
        $currentOrderStatus = $this->_order->getStatus();

        $recipients         = explode(',', Mage::getStoreConfig('buckaroo/buckaroo3extended_advanced/debug_email', $this->getStoreId()));
        $recipients[]       = Mage::getStoreConfig('trans_email/ident_general/email');

        $mailText           = $helper->__('Status Success received for order %s while the order currently the status %s has.', $orderId, $currentOrderStatus);

        foreach (array_unique(array_filter(array_map('trim', $recipients))) as $recipient) {
            try {
                $mail = new Zend_Mail('utf-8');
                $mail->addTo($recipient);
                $mail->setSubject('Dubbele transactie voor dezelfde order');
                $mail->setBodyText($mailText);
                $mail->send();
            } catch (Exception $e) {
                Mage::logException($e);
            }
        }
    }

    /**
     * Uses setState to add a comment to the order status history without changing the state nor status. Purpose of the comment
     * is to inform the user of an attempted status upsate after the order has already received complete, canceled, closed or holded states
     * or the order can't be invoiced. Returns false if the config has disabled this feature.
     *
     * @param string $description
     */
    protected function _addNote($description)
    {
        $helper = Mage::helper('buckaroo3extended');

        $note = $helper->__('Buckaroo attempted to update this order after it already had ')
            . '<b>'
            . strtoupper($this->_order->getState())
            . '</b>'
            . $helper->__(' state, by sending the following: ')
            . '<br/>--------------------------------------------------------------------------------------------------------------------------------<br/>'
            . $description
            . ' ('
            . $this->_postArray['brq_statuscode']
            . ')';
        $this->_order->addStatusHistoryComment($note)
                     ->save();
    }

    /**
     * @param $description
     */
    public function addNote($description)
    {
        $this->_addNote($description);
    }

    /**
     * Process a successful order. Sets its new state and status, sends an order confirmation email
     * and creates an invoice if set in config.
     *
     * @param $newStates
     * @param bool $description
     * @return bool
     */
    protected function _processSuccess($newStates, $description = false)
    {
        if (!$this->_isPaidAmountSufficient()) {
            $this->_order->addStatusHistoryComment(
                Mage::helper('buckaroo3extended')->__(
                    'Buckaroo reported a payment of %s %s, which is less than the order total. The order has not been marked as paid.',
                    $this->_postArray['brq_amount'],
                    $this->_postArray['brq_currency']
                )
            )->save();

            return false;
        }

        $this->_restoreCanceledOrder($newStates);

        if (!empty($this->_postArray['brq_transactions'])) {
            $this->_order->getPayment()
                ->setAdditionalInformation('buckaroo_paid_transaction', $this->_postArray['brq_transactions'])
                ->save();
        }

        //send new order email if it hasnt already been sent
        if(!$this->_order->getEmailSent())
        {
            $this->sendNewOrderEmail();
        }

        $this->_autoInvoice();

        $description = Mage::helper('buckaroo3extended')->__($description);
        $description .= " (#{$this->_postArray['brq_statuscode']})<br>";

        $paymentMethod = $this->_order->getPayment()->getMethodInstance();

        if ($this->_postArray['brq_currency'] == $this->_order->getBaseCurrencyCode()) {
            $currencyCode = $this->_order->getBaseCurrencyCode();
        } else {
            $currencyCode = $this->_order->getOrderCurrencyCode();
        }

        $amountToCurrency = $this->_postArray['brq_amount'];
        if (!isset($this->_postArray['brq_amount']) || $this->_postArray['brq_amount'] <= 0) {
            $amountToCurrency = $this->_order->getGrandTotal();
        }

        $brqAmount = Mage::app()->getLocale()->currency($currencyCode)->toCurrency($amountToCurrency);

        if ($paymentMethod->canPushInvoice($this->getPostArray())) {
            $description .= 'Total amount of ' . $brqAmount . ' has been paid';
        } else {
            $description .= 'Total amount of ' . $brqAmount . ' has been authorized. Please create an invoice to capture the authorized amount.';
        }

        //sets the transaction key if its defined ($trx)
        //will retrieve it from the response array, if response actually is an array
        if (!$this->_order->getTransactionKey() && array_key_exists('brq_transactions', $this->_postArray)) {
            $this->_order->setTransactionKey($this->_postArray['brq_transactions']);
            $this->_order->save();
        }

        if ($this->_order->getState() == Mage_Sales_Model_Order::STATE_PROCESSING) {
            $this->_order->addStatusHistoryComment($description, $newStates[1])
                         ->save();

            $this->_order->setStatus($newStates[1])->save();
        } elseif (in_array($this->_order->getState() ,[Mage_Sales_Model_Order::STATE_CANCELED])) {
            $this->_order->addStatusHistoryComment($description, $newStates[1])
                         ->save();

            $this->_order->setStatus($newStates[1])->save();
        } else {
            $this->_order->addStatusHistoryComment($description)
                         ->save();
        }


        return true;
    }

    /**
     * Restores an order that was canceled after an earlier payment attempt and is paid after all, so it can be invoiced
     * and shipped. An order that was canceled after it had been paid stays canceled.
     *
     * @param array $newStates
     */
    protected function _restoreCanceledOrder($newStates)
    {
        $payment = $this->_order->getPayment();

        if ($this->_order->getState() != Mage_Sales_Model_Order::STATE_CANCELED
            || $this->_order->hasInvoices()
            || $payment->getAdditionalInformation('buckaroo_paid_transaction')
            || !$payment->getMethodInstance()->canPushInvoice($this->_postArray)
        ) {
            return;
        }

        foreach ($this->_order->getAllItems() as $item) {
            $item->setQtyCanceled(0)
                ->setTaxCanceled(0)
                ->setHiddenTaxCanceled(0);

            //canceling the order has put the products back in stock
            if ($item->getProductId() && !$item->getChildrenItems()) {
                $this->_subtractStock($item->getProductId(), $item->getQtyOrdered());
            }
        }

        foreach (array('subtotal', 'tax', 'shipping', 'discount', 'total') as $total) {
            $this->_order->setData($total . '_canceled', 0);
            $this->_order->setData('base_' . $total . '_canceled', 0);
        }

        $this->_order->setState(
            Mage_Sales_Model_Order::STATE_PROCESSING,
            $newStates[1],
            Mage::helper('buckaroo3extended')->__('The canceled order has been restored, because it is paid after all.')
        );
        $this->_order->save();
    }

    /**
     * The order is already paid, so the stock is also lowered when there is not enough left.
     *
     * @param int   $productId
     * @param float $qty
     */
    protected function _subtractStock($productId, $qty)
    {
        $stockItem = Mage::getModel('cataloginventory/stock_item')->loadByProduct($productId);

        if ($stockItem->getId() && Mage::helper('cataloginventory')->isQty($stockItem->getTypeId())) {
            $stockItem->subtractQty($qty)->save();
        }
    }

    /**
     * Process a failed order. Sets its new state and status and cancels the order
     * if set in config.
     *
     * @param $newStates
     * @param bool $description
     * @return bool
     */
    protected function _processFailed($newStates, $description = false)
    {
        $description = Mage::helper('buckaroo3extended')->__($description);
        $description .= " (#{$this->_postArray['brq_statuscode']})";

        //sets the transaction key if its defined ('brq_transactions')
        //will retrieve it from the response array, if response actually is an array
        if (!$this->_order->getTransactionKey() && array_key_exists('brq_transactions', $this->_postArray)) {
            $this->_order->setTransactionKey($this->_postArray['brq_transactions']);
        }

        if (Mage::getStoreConfig('buckaroo/buckaroo3extended_advanced/cancel_on_failed', $this->_order->getStoreId())
            && $this->_order->canCancel()
        ) {
            /* Do not cancel order on a failed authorize, because it will send a cancel authorize /cancel reservation
             * message to Buckaroo, this is not needed/correct.
             * brq_transaction_type = Afterpay
             * brq_datarequest = Klarna
             */
            if ($this->_postArray['brq_transaction_type'] == self::BUCK_PUSH_ACCEPT_AUTHORIZE_TYPE ||
                (isset($this->_postArray['brq_datarequest']) && $this->_postArray['brq_datarequest'] != '')
                ) {
                $payment = $this->_order->getPayment();
                $payment->setAdditionalInformation('buckaroo_failed_authorize', 1);
                $payment->save();
            }

            $this->_order->cancel();
        }

        if ($this->_order->getState() == Mage_Sales_Model_Order::STATE_CANCELED) {
            $this->_order->addStatusHistoryComment($description, $newStates[1])
                ->save();

            $this->_order->setStatus($newStates[1])->save();
        } else {
            $this->_order->addStatusHistoryComment($description)
                ->save();
        }

        return true;
    }

    /**
     * Processes an order for which an incorrect amount has been paid (can only happen with Transfer)
     *
     * @param $newStates
     * @return bool
     */
    protected function _processIncorrectPayment($newStates)
    {
        //determine whether too much or not enough has been paid and determine the status history copmment accordingly
        $amount = round($this->_order->getBaseGrandTotal()*100, 0);

        $setStatus = $newStates[1];

        if ($this->_postArray['brq_currency'] == $this->_order->getBaseCurrencyCode()) {
            $currencyCode = $this->_order->getBaseCurrencyCode();
            $orderAmount = $this->_order->getBaseGrandTotal();
        } else {
            $currencyCode = $this->_order->getOrderCurrencyCode();
            $orderAmount = $this->_order->getGrandTotal();
        }

        if ($amount > $this->_postArray['brq_amount']) {
            $description = Mage::helper('buckaroo3extended')->__(
                'Not enough paid: %s has been transfered. Order grand total was: %s.',
                Mage::app()->getLocale()->currency($currencyCode)->toCurrency($this->_postArray['brq_amount']),
                Mage::app()->getLocale()->currency($currencyCode)->toCurrency($orderAmount)
            );
        } elseif ($amount < $this->_postArray['brq_amount']) {
            $description = Mage::helper('buckaroo3extended')->__(
                'Too much paid: %s has been transfered. Order grand total was: %s.',
                Mage::app()->getLocale()->currency($currencyCode)->toCurrency($this->_postArray['brq_amount']),
                Mage::app()->getLocale()->currency($currencyCode)->toCurrency($orderAmount)
            );
        } else {
            //the correct amount was actually paid, so return false
            return false;
        }

        //hold the order
        $this->_order->hold()
                     ->save()
                     ->setStatus($setStatus)
                     ->save()
                     ->addStatusHistoryComment(Mage::helper('buckaroo3extended')->__($description), $setStatus)
                     ->save();

        return true;
    }

    /**
     * processes an order awaiting payment. Sets its new state and status.
     *
     * @param $newStates
     * @param bool $description
     * @return bool
     */
    protected function _processPendingPayment($newStates, $description = false)
    {
        $description = Mage::helper('buckaroo3extended')->__($description);
        $description .= " (#{$this->_postArray['brq_statuscode']})";

        //sets the transaction key if its defined ($trx)
        //will retrieve it from the response array, if response actually is an array
        if (!$this->_order->getTransactionKey() && array_key_exists('brq_transactions', $this->_postArray)) {
            $this->_order->setTransactionKey($this->_postArray['brq_transactions']);
        }


        if ($this->_order->getState() == Mage_Sales_Model_Order::STATE_NEW) {
            $this->_order->addStatusHistoryComment($description, $newStates[1])
                         ->save();

            $this->_order->setStatus($newStates[1])->save();
        } else {
            $this->_order->addStatusHistoryComment($description)
                         ->save();
        }

        return true;
    }

    /**
     * @param $code
     * @return array
     */
    public function getNewStates($code)
    {
        return Mage::helper('buckaroo3extended')->getNewStates($code, $this->getOrder(), $this->_method);
    }

    /**
     * @param $newStates
     * @param bool $description
     * @return bool
     */
    public function processPendingPayment($newStates, $description = false)
    {
        return $this->_processPendingPayment($newStates, $description);
    }

    /**
     * @param $newStates
     * @param bool $description
     * @return bool
     */
    public function processSuccess($newStates, $description = false)
    {
        return $this->_processSuccess($newStates, $description);
    }

    /**
     * @param $newStates
     * @param bool $description
     * @return bool
     */
    public function processFailed($newStates, $description = false)
    {
        return $this->_processFailed($newStates, $description);
    }

    /**
     * @param $newStates
     * @return bool
     */
    public function processIncorrectPayment($newStates)
    {
        return $this->_processIncorrectPayment($newStates);
    }

    /**
     * Creates an invoice for the order if the module is configured to do so.
     *
     * @return bool
     */
    protected function _autoInvoice()
    {
        //check if the module is configured to create invoice on success
        if (!Mage::getStoreConfig('buckaroo/buckaroo3extended_advanced/auto_invoice', $this->_order->getStoreId())) {
            return false;
        }

        //Check if the method has to be authorized first before an invoice can be made
        $paymentMethod = $this->_order->getPayment()->getMethodInstance();
        if (!$paymentMethod->canPushInvoice($this->getPostArray())) {
            return false;
        }

        //returns true if invoice has been made, else false
        $invoiceSaved = $this->_saveInvoice();

        if($invoiceSaved && Mage::getStoreConfig('buckaroo/buckaroo3extended_advanced/invoice_mail', $this->_order->getStoreId())) {
            $this->sendInvoiceEmail();
        }
    }

    /**
     * Emails the invoice of the latest invoice of the current transaction
     */
    private function sendInvoiceEmail()
    {
        // We can't send an invoice if we don't know the current transaction
        if (!isset($this->_postArray['brq_transactions'])) {
            return;
        }

        /** @var Mage_Sales_Model_Resource_Order_Invoice_Collection $invoiceCollection */
        $invoiceCollection = $this->_order->getInvoiceCollection()
            ->addFieldToFilter('transaction_id', array('eq' => $this->_postArray['brq_transactions']))
            ->setOrder('entity_id', Mage_Sales_Model_Resource_Order_Invoice_Collection::SORT_ORDER_DESC);

        /** @var Mage_Sales_Model_Order_Invoice $invoice */
        $invoice = $invoiceCollection->getFirstItem();

        if ($invoice->getId() && !$invoice->getEmailSent()) {
            $comment = $this->getNewestInvoiceComment($invoice);

            $invoice->sendEmail(true, $comment)
                ->setEmailSent(true)
                ->save();
        }
    }

    /**
     * Obtain the latest invoice of the invoice
     *
     * @param Mage_Sales_Model_Order_Invoice $invoice
     *
     * @return string
     */
    private function getNewestInvoiceComment($invoice)
    {
        /** @var Mage_Sales_Model_Resource_Order_Invoice_Comment_Collection $commentsCollection */
        $commentsCollection = $invoice->getCommentsCollection();

        /** @var Mage_Sales_Model_Order_Invoice_Comment $commentItem */
        $commentItem = $commentsCollection->getFirstItem();
        $commentText = '';

        if ($commentItem->getId()) {
            $commentText = $commentItem->getComment();
        }

        return $commentText;
    }

    /**
     * Saves an invoice and sets total-paid for the order
     *
     * @return bool
     */
    protected function _saveInvoice()
    {
        if ($this->_order->canInvoice() && !$this->_order->hasInvoices()) {
            $payment = $this->_order->getPayment();

            //the Buckaroo transaction key is stored as the transaction of the payment, so the capture shows up
            //on the Transactions tab of the order. Without a transaction id Magento does not create one.
            if (!empty($this->_postArray['brq_transactions']) && is_string($this->_postArray['brq_transactions'])) {
                $payment->setTransactionId($this->_postArray['brq_transactions']);
            }

            $payment->registerCaptureNotification($this->_order->getBaseGrandTotal());

            $this->_order->save();
            $this->_debugEmail .= 'Invoice created and saved. \n';

            //sets the invoice's transaction ID as the Buckaroo TRX. This is to allow the order to be refunded using Buckaroo later on.
            foreach($this->_order->getInvoiceCollection() as $invoice)
            {
                if (!isset($this->_postArray['brq_transactions'])) {
                    continue;
                }

                $invoice->setTransactionId($this->_postArray['brq_transactions'])
                        ->save();
            }

            $response = $this->_parsePostResponse($this->_postArray['brq_statuscode']);
            Mage::dispatchEvent(
                'buckaroo3extended_push_custom_save_invoice_after',
                array(
                    'push' => $this,
                    'order' => $this->getCurrentOrder(),
                    'response' => $response
                )
            );

            return true;
        }

        return false;
    }

    /**
     * Determines the signature using array sorting and the SHA1 hash algorithm
     *
     * @return string $signature
     */
    protected function _calculateSignature()
    {
        if (!$this->_postIsFlat() || !$this->_postFieldsAreValid($this->_order->getStoreId())) {
            return '';
        }

        $origArray = $this->_postArray;
        unset($origArray['brq_signature']);

        //sort the array
        $sortableArray = $this->buckarooSort($origArray);

        //turn into string and add the secret key to the end
        $signatureString = '';
        foreach($sortableArray as $key => $value) {
            $value = $this->decodePushValue($key, $value);
            $signatureString .= $key . '=' . $value;
        }

        $secret = Mage::helper('buckaroo3extended')->getSecretKey($this->_order->getStoreId());
        if ($secret === '') {
            return '';
        }

        //return the SHA1 encoded string for comparison
        return SHA1($signatureString . $secret);
    }

    /**
     * @param $brqKey
     * @param $brqValue
     *
     * @return string
     */
    private function decodePushValue($brqKey, $brqValue)
    {
        //Only pushes need to be decoded, not responses
        if (get_class($this) == 'Buckaroo_Buckaroo3Extended_Model_Response_Return') {
            return $brqValue;
        }

        switch ($brqKey) {
            case 'brq_customer_name':
            case 'brq_SERVICE_ideal_consumerName':
            case 'brq_SERVICE_transfer_consumerName':
            case 'brq_SERVICE_payconiq_PayconiqAndroidUrl':
            case 'brq_SERVICE_payconiq_PayconiqIosUrl':
            case 'brq_SERVICE_payconiq_PayconiqUrl':
            case 'brq_SERVICE_payconiq_QrUrl':
            case 'brq_SERVICE_masterpass_CustomerPhoneNumber':
            case 'brq_SERVICE_masterpass_ShippingRecipientPhoneNumber':
            case 'brq_InvoiceDate':
            case 'brq_DueDate':
            case 'brq_PreviousStepDateTime':
            case 'brq_EventDateTime':
                $decodedValue = $brqValue;
                break;
            default:
                $decodedValue = urldecode($brqValue);
        }

        return $decodedValue;
    }

    /**
     * Check if the BPE 3.0 Plaza setting "Enable double encoding of redirect data" is checked
     * Timestamp will contain an "+"
     *
     * @param $postFieldTimestamp
     *
     * @return bool
     */
    protected function _checkDoubleEncoding($postFieldTimestamp)
    {
        $hasDoubleEncoding = false;
        if (strpos($postFieldTimestamp, '+') !== false) {
            $hasDoubleEncoding = true;
        }

        return $hasDoubleEncoding;
    }

    /**
     * @param $method
     *
     * @return bool
     */
    protected function _checkPaymentMethodIsCreditCard($method)
    {
        $isCreditCard = false;
        if (in_array($method, $this->creditCardMethods)) {
            $isCreditCard = true;
        }

        return $isCreditCard;
    }

    /**
     * Checks if the correct amount has been paid.
     */
    protected function _checkCorrectAmount()
    {
        return true;
    }

    /**
     * Whether the pushed amount covers the order total, used before a successful push is booked as paid.
     * The order total is already lowered by the amount that is paid with giftcards.
     * Pushes without an amount (for example Klarna reservations) are left as they were.
     *
     * @return bool
     */
    protected function _isPaidAmountSufficient()
    {
        if (!isset($this->_postArray['brq_amount']) || $this->_postArray['brq_amount'] === '') {
            return true;
        }

        if (!is_numeric($this->_postArray['brq_amount'])) {
            return false;
        }

        if ((float) $this->_postArray['brq_amount'] <= 0 || empty($this->_postArray['brq_currency'])) {
            return true;
        }

        if ($this->_postArray['brq_currency'] == $this->_order->getOrderCurrencyCode()) {
            $expected = (float) $this->_order->getGrandTotal();
        } elseif ($this->_postArray['brq_currency'] == $this->_order->getBaseCurrencyCode()) {
            $expected = (float) $this->_order->getBaseGrandTotal();
        } else {
            return false;
        }

        //take refunded parts into account
        $refundedParts = Mage::helper('buckaroo3extended')->getRefundedPartsAmount($this->_order);
        if ($refundedParts > 0 && $this->_postArray['brq_currency'] != $this->_order->getBaseCurrencyCode()) {
            $refundedParts *= (float) $this->_order->getBaseToOrderRate();
        }

        return (float) $this->_postArray['brq_amount'] >= $expected + $refundedParts - 0.01;
    }

    /**
     * @return bool
     */
    public function isPaidAmountSufficient()
    {
        return $this->_isPaidAmountSufficient();
    }

    /**
     * A push that is older than the newest one already handled for the same transaction is ignored.
     * Otherwise, the newest push timestamp is remembered.
     *
     * @return bool true when the push is older than one that was already processed
     */
    protected function _isStalePush()
    {
        if (empty($this->_postArray['brq_timestamp']) || empty($this->_postArray['brq_transactions'])) {
            return false;
        }

        $timestamp = strtotime(urldecode($this->_postArray['brq_timestamp']) . ' UTC');
        if ($timestamp === false) {
            return false;
        }

        $payment = $this->_order->getPayment();
        $seen = $payment->getAdditionalInformation('buckaroo_push_timestamps');
        $seen = is_array($seen) ? $seen : array();
        $key = (string) $this->_postArray['brq_transactions'];

        if (isset($seen[$key]) && $seen[$key] > $timestamp) {
            return true;
        }

        $seen[$key] = $timestamp;
        $payment->setAdditionalInformation('buckaroo_push_timestamps', $seen);
        $payment->save();

        return false;
    }
}
