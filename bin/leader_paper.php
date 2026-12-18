<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require __DIR__.'/bootstrap.php';
require __DIR__.'/type1/Store.php';
require __DIR__.'/type1/Tracker.php';

use ChartEntryLab\LeaderPaperStore;
use ChartEntryLab\Type1Scan\Store;

function leaderMinutes(string $day, array $symbols): array
{
    $python=getenv('LEADER_PYTHON') ?: dirname(__DIR__).'/.venv/Scripts/python.exe';
    $proc=proc_open([$python,'-B',__DIR__.'/leader_minutes.py'],
        [['pipe','r'],['pipe','w'],['pipe','w']],$pipes);
    if (!$proc) throw new RuntimeException('Minute provider did not start');
    fwrite($pipes[0],json_encode(compact('day','symbols'),JSON_THROW_ON_ERROR));
    fclose($pipes[0]);
    $body=stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit=proc_close($proc);
    $result=json_decode($body,true);
    if ($exit!==0 || ($result['status']??null)!=='ok') {
        return ['status'=>($result['status']??null)==='credentials'?'credentials':'unavailable','bars'=>[]];
    }
    return $result;
}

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
