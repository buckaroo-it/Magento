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
class Buckaroo_Buckaroo3Extended_Model_Adminhtml_System_Config_Backend_Buckaroo_SecretKey
    extends Mage_Core_Model_Config_Data
{
    /**
     * @return $this
     */
    protected function _afterLoad()
    {
        $this->setValue(Mage::helper('buckaroo3extended')->decryptSecretKey($this->getValue()));

        return $this;
    }

    /**
     * Stores the key encrypted. The form shows asterisks instead of the key; when those are posted the key is unchanged.
     *
     * @return $this
     */
    protected function _beforeSave()
    {
        $value = trim((string) $this->getValue());

        if (preg_match('/^\*+$/', $value)) {
            $value = $this->getOldValue();
        }

        $this->setValue(Mage::helper('buckaroo3extended')->encryptSecretKey($value));

        return $this;
    }
}
