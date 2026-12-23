<?php
/**  ____________  _     _ _ ________  ___  _ _  _______   ___  ___  _  _ _ ___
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

class Buckaroo_Buckaroo3Extended_Model_PaymentMethods_PaymentMethod extends Mage_Payment_Model_Method_Abstract
{
    public $allowedCurrencies = array();

    protected $_isGateway               = true;
    protected $_canAuthorize            = true;
    protected $_canCapture              = true;
    protected $_canCapturePartial       = true;
    protected $_canRefund               = true;
    protected $_canRefundInvoicePartial = true;
    protected $_canVoid                 = true;
    protected $_canUseInternal          = false;
    protected $_canUseCheckout          = true;
    protected $_canUseForMultishipping  = false;
    protected $_canSaveCc               = false;
    protected $_orderMailStatusses      = array( Buckaroo_Buckaroo3Extended_Model_Response_Abstract::BUCKAROO_SUCCESS);

    protected $_payment;

    public function setPayment($payment)
    {
        $this->_payment = $payment;
    }

    public function getPayment()
    {
        return $this->_payment;
    }

    public function getAllowedCurrencies()
    {
        return $this->allowedCurrencies;
    }

    public function setAllowedCurrencies($allowedCurrencies)
    {
        $this->allowedCurrencies = $allowedCurrencies;
    }

    public function getOrderPlaceRedirectUrl()
    {
        return Mage::getUrl('buckaroo3extended/checkout/checkout', array('_secure' => true, 'method' => $this->_code));
    }

    public function getTitle()
    {
        return parent::getTitle();
        
        if(Mage::helper('buckaroo3extended')->getIsKlarnaEnabled()) {
            return parent::getTitle();
        }

        if (!Mage::helper('buckaroo3extended')->isOneStepCheckout()) {
            return parent::getTitle();
        }

        $block = Mage::app()
                     ->getLayout()
                     ->createBlock('buckaroo3extended/paymentMethods_ideal_checkout_form')
                     ->setMethod($this);

        $title = parent::getTitle() . ' ' . $block->getMethodLabelAfterHtml(false);

        return $title;
    }

    public function refund(Varien_Object $payment, $amount)
    {
        if (!$this->canRefund() || !$this->isRefundAvailable($payment)) {
            Mage::throwException($this->_getHelper()->__('Refund action is not available.'));
        }

        $refundRequest = Mage::getModel(
            'buckaroo3extended/refund_request_abstract',
            array(
                'payment' => $payment,
                'amount' => $amount
            )
        );

        try {
            $refundRequest->sendRefundRequest();
            $this->setPayment($refundRequest->getPayment());
        } catch (Exception $e) {
            Mage::helper('buckaroo3extended')->logException($e);
            Mage::throwException($e->getMessage());
        }

        return $this;
    }

    public function isRefundAvailable($payment)
    {
        if (!$payment->getOrder()->getTransactionKey()) {
            Mage::getSingleton('adminhtml/session')
                ->addError(
                    Mage::helper('buckaroo3extended')->__(
                        'The order is missing a transaction key. Possibly this order was created using an older version of the Buckaroo module that did not yet support refunding.'
                    )
                );
            throw new Exception('The order is missing a transaction key. Possibly this order was created using an older version of the Buckaroo module that did not yet support refunding.');
            return false;
        }

        if (!Mage::getStoreConfig('buckaroo/buckaroo3extended_refund/active', Mage::app()->getStore()->getStoreId())) {
            Mage::getSingleton('adminhtml/session')
                ->addError(
                    Mage::helper('buckaroo3extended')->__(
                        'Buckaroo refunding is currently disabled in the configuration menu.'
                    )
                );
            throw new Exception('Buckaroo refunding is currently disabled in the configuration menu.');
            return false;
        }

        return true;
    }

    public function isAvailable($quote = null)
    {
        $storeId = Mage::app()->getStore()->getId();

        // Check if quote is null, and try to look it up based on adminhtml session
        if (!$quote && Mage::helper('buckaroo3extended')->isAdmin()) {
            $quote = Mage::getSingleton('adminhtml/session_quote');
        }

        // If quote is not null, set storeId to quote storeId
        if ($quote) {
            $storeId = $quote->getStoreId();
        }

        // Check if the module is set to enabled
        if (!Mage::getStoreConfig('buckaroo/' . $this->_code . '/active', $storeId)) {
            return false;
        }

        // Check if the country specified in the billing address is allowed to use this payment method
        if ($quote
            && Mage::getStoreConfigFlag('buckaroo/' . $this->_code . '/allowspecific', $storeId)
            && $quote->getBillingAddress()->getCountry()
        ) {
            $allowedCountries = explode(',', Mage::getStoreConfig('buckaroo/' . $this->_code . '/specificcountry', $storeId));
            $country = $quote->getBillingAddress()->getCountry();

            if (!in_array($country, $allowedCountries)) {
                return false;
            }
        }

        $areaAllowed = null;
        if ($this->canUseInternal()) {
            $areaAllowed = Mage::getStoreConfig('buckaroo/' . $this->_code . '/area', $storeId);
        }

        // Check if the paymentmethod is available in the current shop area (frontend or backend)
        if ($areaAllowed == 'backend'
            && !Mage::helper('buckaroo3extended')->isAdmin()
        ) {
            return false;
        } elseif ($areaAllowed == 'frontend'
            && Mage::helper('buckaroo3extended')->isAdmin()
        ) {
            return false;
        }

        // Check if max amount for the issued PaymentMethod is set and if the quote basegrandtotal exceeds that
        $maxAmount = Mage::getStoreConfig('buckaroo/' . $this->_code . '/max_amount', $storeId);
        if ($quote
            && !empty($maxAmount)
            && $quote->getBaseGrandTotal() > $maxAmount
        ) {
            return false;
        }

        // check if min amount for the issued PaymentMethod is set and if the quote basegrandtotal is less than that
        $minAmount = Mage::getStoreConfig('buckaroo/' . $this->_code . '/min_amount', $storeId);
        if ($quote
            && !empty($minAmount)
            && $quote->getBaseGrandTotal() < $minAmount
        ) {
            return false;
        }

        // Check limit by ip
        if (Mage::getStoreConfig('dev/restrict/allow_ips')
            && Mage::getStoreConfig('buckaroo/' . $this->_code . '/limit_by_ip')
        ) {
            $allowedIp = explode(',', mage::getStoreConfig('dev/restrict/allow_ips'));
            if (!in_array(Mage::helper('core/http')->getRemoteAddr(), $allowedIp)) {
                return false;
            }
        }

        // get current currency code
        if ($quote) {
            $currency = $quote->getQuoteCurrencyCode();
        }

        if (!$currency) {
            $currency = Mage::app()->getStore()->getBaseCurrencyCode();
        }

        /**
         * Currency is not available for this module.
         * Check for both the Method allowed currencies & the config's allowed currencies.
         */
        $configCurrencies = explode(',', Mage::getStoreConfig('buckaroo/' . $this->getCode() . '/allowed_currencies'));
        if (!in_array($currency, $this->allowedCurrencies) || !in_array($currency, $configCurrencies)) {
            return false;
        }

        if(!Buckaroo_Buckaroo3Extended_Model_Request_Availability::canUseBuckaroo($quote)){
            return false;
        }

        if ($this->hideForPosPayment()) {
            return false;
        }

        if ($quote && $this->_hideForRemainder($quote)) {
            return false;
        }

        return parent::isAvailable($quote);

    }

    public function filterAccount($accountNumber)
    {
        $filteredAccount = str_replace('.', '', $accountNumber);

        return $filteredAccount;
    }

    public function saveAdditionalData($response)
    {
        // child modules will be able to save response info into the serialized additional_data array

        return $this;
    }

    public function shouldSendOrderConfirmEmailForStatus($status)
    {
        return in_array($status, $this->_orderMailStatusses);
    }

    public function getConfigData($field, $storeId = null)
    {
        if (null === $storeId) {
            $storeId = $this->getStore();
        }

        switch ($field) {
            case 'payment_action':
                $pathStart = 'buckaroo';
                break;
            default:
                $pathStart = 'payment';
                break;
        }

        $path = $pathStart.'/'.$this->getCode().'/'.$field;
        return Mage::getStoreConfig($path, $storeId);
    }

    /**
     * Whether a part of the cart is paid with a giftcard and this method can't be used for the remaining amount.
     *
     * @param Mage_Sales_Model_Quote $quote
     *
     * @return bool
     */
    protected function _hideForRemainder($quote)
    {
        if (!in_array($this->getCode(), Mage::helper('buckaroo3extended')->getMethodsWithoutRemainder())) {
            return false;
        }

        $orderId = $quote->getReservedOrderId();

        return $orderId && Mage::getModel('buckaroo3extended/paymentMethods_giftcards_process')
            ->getOriginalTransactionKey($orderId);
    }

    /**
     * @return bool
     * @throws Zend_Controller_Request_Exception
     */
    public function hideForPosPayment()
    {
        $terminalId = $this->getPosPaymentTerminalId();

        if (strlen($terminalId) > 0 && $this->getCode() != 'buckaroo3extended_pospayment') {
            return true;
        }

        return false;
    }

    /**
     * Rejects an impossible date of birth before the order is placed, for every method that asks for one.
     *
     * @return $this
     * @throws Mage_Core_Exception
     */
    public function validate()
    {
        $post = Mage::app()->getRequest()->getPost();

        if (isset($post['payment'][$this->_code]) && is_array($post['payment'][$this->_code])
            && (isset($post['payment'][$this->_code]['day'])
                || isset($post['payment'][$this->_code]['month'])
                || isset($post['payment'][$this->_code]['year']))
        ) {
            $this->_getBirthDate($post['payment'][$this->_code]);
        }

        return parent::validate();
    }

    /**
     * Turns the date of birth fields of the checkout into a date string. Returns null when nothing was entered and
     * throws an exception for a date that does not exist.
     *
     * @param array  $data   with the keys year, month and day
     * @param string $format date() format of the result
     *
     * @return string|null
     * @throws Mage_Core_Exception
     */
    protected function _getBirthDate($data, $format = 'Y-m-d')
    {
        $year  = isset($data['year'])  ? trim((string) $data['year'])  : '';
        $month = isset($data['month']) ? trim((string) $data['month']) : '';
        $day   = isset($data['day'])   ? trim((string) $data['day'])   : '';

        if ($year === '' && $month === '' && $day === '') {
            return null;
        }

        if (!ctype_digit($year) || !ctype_digit($month) || !ctype_digit($day)
            || !checkdate((int) $month, (int) $day, (int) $year)
            || (int) $year < 1900 || (int) $year > (int) date('Y')
        ) {
            Mage::throwException(Mage::helper('buckaroo3extended')->__('Please enter a valid date of birth.'));
        }

        return date($format, mktime(0, 0, 0, (int) $month, (int) $day, (int) $year));
    }

    /**
     * @return false|string
     */
    public function getPosPaymentTerminalId()
    {
        $request = Mage::app()->getRequest();

        $cookieName = Buckaroo_Buckaroo3Extended_Model_PaymentMethods_Pospayment_PaymentMethod::POSPAYMENT_COOKIE;
        $value = $request->getCookie($cookieName);

        if (!$value || strlen($value) <= 0) {
            $xHeaderName = Buckaroo_Buckaroo3Extended_Model_PaymentMethods_Pospayment_PaymentMethod::POSPAYMENT_XHEADER;
            $value = $request->getHeader($xHeaderName);
        }

        return $value;
    }

    /**
     * @param $responsedData
     *
     * @return bool
     */
    public function getRejectedMessage($responsedData)
    {
        return false;
    }

    /**
     * @param $responseData
     *
     * @return bool
     */
    public function canPushInvoice($responseData)
    {
        if ($this->getConfigPaymentAction() == Mage_Payment_Model_Method_Abstract::ACTION_AUTHORIZE) {
            return false;
        }

        return true;
    }
}
