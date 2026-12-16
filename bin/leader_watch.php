<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__.'/bootstrap.php';
foreach (['Tracker','Charts','Store'] as $part) require __DIR__.'/type1/'.$part.'.php';

use ChartEntryLab\{LeaderBoard,LeaderQuotes,YahooChartClient};
use ChartEntryLab\Type1Scan\Store;

try {
    $folder = Store::folder();
    $state = Store::load($folder);
    $day = gmdate('Y-m-d',time()+32400);
    if (isset(getopt('', ['latest'])['latest'])) $day = $state['last_day'] ?? $day;
    $fetch = static function (string $symbol) use ($day): array {
        static $client;
        $client ??= new LeaderQuotes(new YahooChartClient(LeaderBoard::folder().'/prices'));
        return $client->daily($symbol,$day);
    };
    echo json_encode(LeaderBoard::save($folder,$state,$day,$fetch), JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR,$e->getMessage().PHP_EOL);
    exit(1);
}
