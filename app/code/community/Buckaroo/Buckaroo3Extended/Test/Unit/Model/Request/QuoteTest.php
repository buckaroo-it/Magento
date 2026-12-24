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
class Buckaroo_Buckaroo3Extended_Test_Unit_Model_Request_QuoteTest
    extends Buckaroo_Buckaroo3Extended_Test_Framework_Buckaroo_Test_TestCase
{
    /**
     * @param string $class
     *
     * @return Buckaroo_Buckaroo3Extended_Model_Request_Abstract
     */
    protected function _getRequest($class)
    {
        return $this->getMockBuilder($class)
            ->disableOriginalConstructor()
            ->setMethods(null)
            ->getMock();
    }

    /**
     * @return array
     */
    protected function _getVars()
    {
        return array(
            'description' => 'first\nsecond',
            'services'    => array('masterpass' => array('version' => 1)),
            'customVars'  => array(
                'masterpass' => array(
                    'Articles' => array(array('Name' => array('value' => 'a\r\nb', 'group' => 'Article')))
                )
            )
        );
    }

    public function testCleanArrayForSoapKeepsNestedArrays()
    {
        $request = $this->_getRequest('Buckaroo_Buckaroo3Extended_Model_Request_Abstract');
        $result  = $request->_cleanArrayForSoap($this->_getVars());

        $this->assertEquals('first second', $result['description']);
        $this->assertEquals(array('version' => 1), $result['services']['masterpass']);
        $this->assertEquals(
            array('value' => 'a  b', 'group' => 'Article'),
            $result['customVars']['masterpass']['Articles'][0]['Name']
        );
    }

    public function testCleanArrayForSoapAddsTheCheckoutVariablesOnce()
    {
        $request = $this->_getRequest('Buckaroo_Buckaroo3Extended_Model_Request_Quote');
        $result  = $request->_cleanArrayForSoap($this->_getVars());

        $this->assertEquals(
            array('version' => 1, 'action' => 'InitializeCheckout'), $result['services']['masterpass']
        );
        $this->assertEquals('true', $result['customVars']['masterpass']['LightboxRequest']);
        $this->assertEquals('a  b', $result['customVars']['masterpass']['Articles'][0]['Name']['value']);
        $this->assertArrayNotHasKey('customVars', $result['customVars']);
        $this->assertArrayNotHasKey('customVars', $result['services']);
    }
}
