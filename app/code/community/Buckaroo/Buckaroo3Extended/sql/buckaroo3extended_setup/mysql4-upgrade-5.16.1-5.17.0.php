<?php
/**
 * Stores the secret key encrypted for every scope. Keys that are already encrypted are left alone.
 */
$installer = $this;

$installer->startSetup();
$conn   = $installer->getConnection();
$table  = $installer->getTable('core_config_data');
$helper = Mage::helper('buckaroo3extended');
$rows   = $conn->fetchAll(
    "SELECT config_id, value FROM {$table} WHERE path = ?",
    array('buckaroo/buckaroo3extended/digital_signature')
);

foreach ($rows as $row) {
    $encrypted = $helper->encryptSecretKey($row['value']);

    //only replace the key when it can be read back
    if ($encrypted === (string) $row['value'] || $helper->decryptSecretKey($encrypted) !== $row['value']) {
        continue;
    }

    $conn->update($table, array('value' => $encrypted), array('config_id = ?' => $row['config_id']));
}

$installer->endSetup();
