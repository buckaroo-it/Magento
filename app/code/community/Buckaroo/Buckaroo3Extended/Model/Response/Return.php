<?php
class Buckaroo_Buckaroo3Extended_Model_Response_Return extends Buckaroo_Buckaroo3Extended_Model_Response_Push
{
    public function processReturn()
    {
        Mage::helper('buckaroo3extended')->devLog(__METHOD__, 1, $this->_postArray);

        //check if the push is valid and if the order can be updated
        list($canProcess, $canUpdate) = $this->_canProcessPush(true);

        $this->_debugEmail .= "can the order be processed? " . $canProcess . "\ncan the order be updated? " . $canUpdate . "\n";

        if (!$canProcess) {
            $this->_verifyError();
            return false;
        }

        Mage::dispatchEvent('buckaroo3extended_return_custom_processing', array('return' => $this, 'order' => $this->getCurrentOrder(), 'post_array' => $this->_postArray));

        if ($this->getCustomResponseProcessing()) {
            return true;
        }

        $parsedResponse = $this->_parsePostResponse($this->_postArray['brq_statuscode']);

        $this->_requiredAction($parsedResponse);
    }

    /**
     * Handles a shopper that returns without payment data, for example with the back button of the payment page.
     * Only the cart is restored, the order itself is updated by the push.
     */
    public function processReturnWithoutData()
    {
        $session = Mage::getSingleton('core/session');

        if ($this->_isOrderUnpaid()) {
            //a new cart that already has products is kept
            $quote = Mage::getSingleton('checkout/session')->getQuote();
            if ($quote->getId() == $this->_order->getQuoteId() || !$quote->hasItems()) {
                $this->restoreQuote();
            }

            $session->addError($this->_getCorrectFailureMessage('Cancelled by consumer'));
            $redirect = 'failure_redirect';
        } else {
            $session->addSuccess(
                Mage::helper('buckaroo3extended')->__('Your order has been placed successfully.')
            );
            $redirect = 'success_redirect';
        }

        $returnLocation = Mage::getStoreConfig(
            'buckaroo/buckaroo3extended_advanced/' . $redirect,
            $this->_order->getStoreId()
        );
        Mage::app()->getResponse()->setRedirect(Mage::getUrl($returnLocation, array('_secure' => true)));
    }

    /**
     * @return bool
     */
    protected function _isOrderUnpaid()
    {
        $unpaidStates = array(
            Mage_Sales_Model_Order::STATE_NEW,
            Mage_Sales_Model_Order::STATE_PENDING_PAYMENT,
            Mage_Sales_Model_Order::STATE_CANCELED,
        );

        return in_array($this->_order->getState(), $unpaidStates)
            && !$this->_order->hasInvoices()
            && !$this->_order->getPayment()->getAdditionalInformation('buckaroo_paid_transaction');
    }

    /**
     * Sends the shopper away without processing the posted data.
     */
    public function rejectReturn()
    {
        $this->_verifyError();
    }

    /**
     * Not needed for a return.
     *
     * @return bool
     */
    protected function _fieldFormatIsValid()
    {
        return true;
    }

    public function customSuccess()
    {
        if ($this->getCustomResponseProcessing()) {
            $this->_success();
        }
    }

    public function customFailed()
    {
        if ($this->getCustomResponseProcessing()) {
            $this->_failed();
        }
    }
}
