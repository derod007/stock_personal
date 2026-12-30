<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require __DIR__.'/bootstrap.php';
require __DIR__.'/type1/Store.php';
require __DIR__.'/type1/Tracker.php';

use ChartEntryLab\LeaderPaperStore;
use ChartEntryLab\Type1Scan\Store;

require __DIR__.'/leader_minutes_provider.php';

try {
    $state=Store::load(Store::folder());
    $day=gmdate('Y-m-d',time()+32400);
    if (isset(getopt('', ['latest'])['latest'])) $day=$state['last_day']??$day;
    $result=LeaderPaperStore::update($day,$state,'leaderMinutes');
    echo json_encode($result,JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR,$e->getMessage().PHP_EOL);
    exit(1);
}
