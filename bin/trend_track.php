<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__.'/bootstrap.php';
require __DIR__.'/paper/TrendStore.php';

use ChartEntryLab\YahooChartClient;

$root = getenv('PAPER_STATE_DIR') ?: dirname(__DIR__, 2).'/stock-personal-paper';
$dir = TrendResearch::folder();
$now = time();
$day = gmdate('Y-m-d', $now + 32400);
$file = $root.'/type1-observations/snapshot-'.$day.'.json';
if (!is_file($file) || !TrendStore::files($dir)) {
    echo json_encode(['status'=>'skipped','day'=>$day,'reason'=>is_file($file) ? 'no_selection' : 'no_close']);
    exit;
}
try {
    $snapshot = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    $result = TrendStore::advance($dir, $snapshot, $now, static function ($symbol, $days) use ($root, $dir, $now) {
        $prices = [];
        foreach ([$root.'/followup/'.TrendResearch::ACCOUNT.'/prices', dirname(__DIR__).'/data/ohlcv'] as $cache) {
            $path = $cache.'/'.$symbol.'_2y_1d_closed_v2.json';
            if (!is_file($path)) continue;
            $raw = json_decode(file_get_contents($path), true);
            if (is_array($raw)) $prices += TrendStore::quotes($symbol, $raw, $now);
            if (!array_diff($days, array_keys($prices))) return $prices;
        }
        // A stock can leave both TOP100 and the ordinary follow-up universe.
        $client = new YahooChartClient($dir.'/cache');
        $prices += TrendStore::quotes($symbol, $client->fetch($symbol, '2y', '1d', useCache:false), $now);
        return $prices;
    });
    echo json_encode($result, JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    echo json_encode(['status'=>'failed', 'reason'=>$e->getMessage()], JSON_INVALID_UTF8_SUBSTITUTE);
    exit(1);
}
