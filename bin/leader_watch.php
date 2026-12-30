<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__.'/bootstrap.php';
foreach (['Tracker','Charts','Store'] as $part) require __DIR__.'/type1/'.$part.'.php';

use ChartEntryLab\{LeaderMarket,LeaderUniverse,LeaderRecovery};
use ChartEntryLab\Type1Scan\Store;
require __DIR__.'/leader_minutes_provider.php';

try {
    $folder = Store::folder();
    $state = Store::load($folder);
    $day = gmdate('Y-m-d',time()+32400);
    $options=getopt('', ['latest','recover']);
    if (isset($options['latest'])) $day = $state['last_day'] ?? $day;
    $feed = new LeaderMarket(LeaderUniverse::folder().'/market');
    $todayClose=$day===($state['last_day']??null);
    $all=isset($options['recover']);
    $result=LeaderRecovery::run($state,$feed,'leaderMinutes',$all || !$todayClose);
    if (!$all && !$todayClose) {
        $result=['status'=>'skipped','reason'=>'no_close','recovery'=>$result];
    } elseif (!$all && !isset($result['day'])) {
        $result=LeaderUniverse::save($folder,$state,$day,$feed)+['recovered'=>$result['recovered']??[]];
    }
    echo json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR,$e->getMessage().PHP_EOL);
    exit(1);
}
