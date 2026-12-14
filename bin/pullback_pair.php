<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__.'/paper/PullbackPair.php';

use ChartEntryLab\YahooChartClient;

function runPair(): array
{
    $journal = PullbackPair::journal();
    $now = time();
    $day = gmdate('Y-m-d',$now+32400);
    if (isset(getopt('', ['init'])['init'])) {
        PullbackPair::initialize($journal,$now);
        return ['status'=>'initialized','day'=>$day];
    }
    $dir = PullbackPair::folder();
    $base = dirname($dir);
    $calendar = $base.'/type1-observations/snapshot-'.$day.'.json';
    if (!is_file($calendar)) return ['status'=>'skipped','reason'=>'no_close','day'=>$day];
    $existing = $journal->read();
    if (!isset($existing['state'])) throw new RuntimeException('Comparison not initialized');
    if (isset($existing['state']['days'][$day])) return ['status'=>'unchanged','day'=>$day];
    unset($existing);
    $input = json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
    $path = realpath($input['audit']);
    $allowed = realpath($base.'/rr-audit/'.PullbackPair::SOURCE);
    if (!$path || !$allowed || dirname($path)!==$allowed || !preg_match('/^\d{8}-\d{6}-[a-f0-9]{12}\.json$/D',basename($path))) {
        throw new RuntimeException('Invalid audit path');
    }
    $bytes = file_get_contents($path);
    $scan = json_decode($bytes,true,512,JSON_THROW_ON_ERROR);
    $snapshot = PaperRecoveryCloseAccount::read($calendar);
    $digest = ['file'=>basename($path),'audit'=>hash('sha256',$bytes),'calendar'=>hash_file('sha256',$calendar)];
    unset($bytes);
    return PullbackPair::advance($journal,$scan,$input['sectors'],$snapshot,$now,static function ($symbol) use ($dir) {
        return (new YahooChartClient($dir.'/prices'))->fetch($symbol,'2y','1d',useCache:false);
    },$digest);
}
try {
    echo json_encode(runPair(),JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR,$e->getMessage().PHP_EOL);
    exit(1);
}
