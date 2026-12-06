<?php
// dishnet-shopbot-bridge — scheduled run (UISP → Plugins → this plugin → Execution period, e.g. every 5 minutes; or
// "execute manually"): rebuilds the phone index of every client, which ShopBot's lookups read. PHP 7.4.
declare(strict_types=1);

require __DIR__ . '/src/Bridge.php';
require __DIR__ . '/src/Ucrm.php';

$ucrm = new DishNet\ShopBotBridge\Ucrm(__DIR__);
$idx = $ucrm->rebuildIndex();
echo $idx
    ? 'Phone index: ' . $idx['clients'] . ' clients, ' . count($idx['map']) . ' phone numbers' . ($idx['complete'] ? '' : ' (incomplete)') . PHP_EOL
    : 'UISP did not answer: phone index not rebuilt.' . PHP_EOL;
