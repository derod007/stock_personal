<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__.'/bootstrap.php';
foreach (['Tracker','Charts','Store'] as $part) require __DIR__.'/type1/'.$part.'.php';

use ChartEntryLab\{LeaderMarket,LeaderUniverse};
use ChartEntryLab\Type1Scan\Store;

try {
    $folder = Store::folder();
    $state = Store::load($folder);
    $day = gmdate('Y-m-d',time()+32400);
    if (isset(getopt('', ['latest'])['latest'])) $day = $state['last_day'] ?? $day;
    $feed = new LeaderMarket(LeaderUniverse::folder().'/market');
    echo json_encode(LeaderUniverse::save($folder,$state,$day,$feed), JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR,$e->getMessage().PHP_EOL);
    exit(1);
}
