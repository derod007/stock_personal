<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require __DIR__.'/bootstrap.php';
require __DIR__.'/type1/Store.php';
require __DIR__.'/type1/Tracker.php';

use ChartEntryLab\{LeaderIndustryStore,LeaderIndustryFeed,LeaderRecovery};
use ChartEntryLab\Type1Scan\Store;

try {
    $state=Store::load(Store::folder());
    $day=gmdate('Y-m-d',time()+32400);
    if (isset(getopt('', ['latest'])['latest'])) $day=$state['last_day']??$day;
    $r=isset(getopt('', ['recover'])['recover'])
        ? ['industry'=>LeaderRecovery::sectors($state,[new LeaderIndustryFeed,'collect'])]
        : LeaderIndustryStore::update($day,$state,[new LeaderIndustryFeed,'collect']);
    echo json_encode($r,JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR,'Industry close failed: '.$e->getMessage().PHP_EOL);
    exit(1);
}
