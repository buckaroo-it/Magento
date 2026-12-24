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
class Buckaroo_Buckaroo3Extended_Test_Unit_Model_Adminhtml_System_Config_Backend_Buckaroo_SecretKeyTest
    extends Buckaroo_Buckaroo3Extended_Test_Framework_Buckaroo_Test_TestCase
{
    /**
     * Returns the value that is stored when the posted value is saved.
     *
     * @param string $posted
     * @param string $oldValue
     *
     * @return string
     */
    protected function _save($posted, $oldValue)
    {
        $model = $this->getMockBuilder('Buckaroo_Buckaroo3Extended_Model_Adminhtml_System_Config_Backend_Buckaroo_SecretKey')
            ->setMethods(array('getOldValue'))
            ->getMock();
        $model->expects($this->any())->method('getOldValue')->willReturn($oldValue);
        $model->setValue($posted);
        $this->invokeMethod($model, '_beforeSave');

        return $model->getValue();
    }

    public function testNewKeyIsStoredEncrypted()
    {
        $stored = $this->_save(' NewKey456 ', 'OldKey123');

        $this->assertNotEquals('NewKey456', $stored);
        $this->assertSame('NewKey456', Mage::helper('buckaroo3extended')->decryptSecretKey($stored));
    }

    public function testUnchangedFieldKeepsTheKey()
    {
        $helper    = Mage::helper('buckaroo3extended');
        $encrypted = $helper->encryptSecretKey('OldKey123');

        $this->assertSame($encrypted, $this->_save('******', $encrypted));
        $this->assertSame('OldKey123', $helper->decryptSecretKey($this->_save('******', 'OldKey123')));
    }

    public function testEmptyFieldRemovesTheKey()
    {
        $this->assertSame('', $this->_save('', 'OldKey123'));
    }

    public function testKeyIsDecryptedForTheForm()
    {
        $model = Mage::getModel('buckaroo3extended/adminhtml_system_config_backend_buckaroo_secretKey');
        $model->setValue(Mage::helper('buckaroo3extended')->encryptSecretKey('OldKey123'));
        $model->afterLoad();

        $this->assertSame('OldKey123', $model->getValue());
    }
}
