<?php
declare(strict_types=1);
require __DIR__.'/../bin/bootstrap.php';
require __DIR__.'/../bin/paper/Chrome.php';
require __DIR__.'/../bin/paper/TrendScanPanel.php';
require __DIR__.'/../bin/paper/TrendComparisonPanel.php';

function expectTrend(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
    echo "PASS $message\n";
}

$sample = [];
foreach ([[3,3],[8,0.01],[2.999,2],[8.001,2],[5,0],[5,3.001],[6,1,true]] as $v) {
    $sample[] = ['review_stop_width'=>$v[0], 'distance'=>$v[1], 'confirmed'=>$v[2] ?? false];
}
$groups = TrendResearch::groups($sample);
expectTrend(count($groups['baseline']) === 6 && $groups['research'] === array_slice($sample,0,2), 'raw bounds, exclude inside and confirmed');

$dir = sys_get_temp_dir().'/trend-'.bin2hex(random_bytes(8));
putenv('PAPER_STATE_DIR='.$dir);
$dir = TrendResearch::folder();
$day = '2026-12-10';
$now = strtotime('2026-12-17 20:00 Asia/Seoul');
$days = ['2026-12-11','2026-12-14','2026-12-15','2026-12-16','2026-12-17'];
$rows = $audit = [];
$plan = ['context'=>['daily'=>'up','weekly'=>'range'], 'status'=>'await_confirmation','ready'=>false,
    'candidate'=>['low'=>97,'high'=>100,'stop'=>95,'target'=>110]];
foreach ([100,101,102,103,104] as $i=>$quote) {
    $s = '00000'.$i.'.KS';
    $rows[] = ['name'=>'<stock>', 'yahoo'=>$s, 'amount_rank'=>$i+1, 'price'=>150,'naver_price'=>$quote,
        'ok'=>true,'trend_context'=>$plan['context'],'analysis_mode'=>'completed','entry_status'=>$plan['status'],
        'entry_candidate'=>$plan['candidate']];
    $audit[$s] = ['session'=>strtotime($day.' 15:30 Asia/Seoul'),'input_hash'=>'fixture','analysis'=>['plan'=>$plan]];
}
$scan = ['ok'=>true,'fetched_at'=>$day.' 20:21:00','rows'=>$rows];
$selection = TrendResearch::selection($scan,$audit,$day);
expectTrend($selection['groups']['baseline'] === ['000000.KS','000001.KS','000002.KS']
    && $selection['groups']['research'] === ['000001.KS','000002.KS','000003.KS'], 'order, overlap and scheduled quote');
expectTrend(TrendResearch::selection($scan,$audit,$days[0])===null, 'no stale cohort');
foreach ($scan['rows'] as &$row) $row['price']=$row['naver_price'];
unset($row);
$scan['rows'] = ChartEntryLab\ScanEntryView::rows($scan['rows']);
ob_start(); trend_scan_panel($scan,''); $html=ob_get_clean();
expectTrend(!file_exists($dir) && str_contains($html,'연구 후보 3개') && str_contains($html,'관찰 후보 5개')
    && str_contains($html,'검토 기준 5.00%') && !str_contains($html,'<stock>'), 'read only, separate escaped list');
TrendStore::register($dir,$selection);
$file = $dir.'/'.$day.'.json';
$before = hash_file('sha256',$file);
$changed=$selection;
$changed['groups']['research']=[];
expectTrend(TrendStore::register($dir,$changed)['status']==='unchanged' && hash_file('sha256',$file)===$before, 'immutable ranks on retry');
$bar = ['open'=>101,'high'=>105,'low'=>99,'close'=>103];
$raw = [];
foreach ([$day,...$days,'2026-12-18'] as $d) {
    $raw[] = $bar + ['time'=>strtotime($d.' 09:00 Asia/Seoul'),'is_complete'=>true];
}
$raw[2]['is_complete']=false;
$snap=['day'=>end($days),'days'=>[$day,...$days],'prices'=>['000000.KS'=>$raw]];
$calls=[];
$fetch=static function ($symbol) use (&$calls,$raw,$now) {
    $calls[]=$symbol;
    return TrendStore::quotes($symbol,$raw,$now);
};
$summary=TrendStore::advance($dir,$snap,$now,$fetch);
$data=TrendStore::load($file);
expectTrend(count($calls)===4 && $summary['missing']===4 && $summary['new_bars']===16
    && $data['days']===$days && !isset($data['bars']['000000.KS'][$day]), 'dedupe, sessions, no replacement or future bars');
expectTrend(TrendResearch::outcome($plan['candidate'],$days,$data['bars']['000000.KS'])['status']==='미확정','incomplete path');
$fill=array_fill_keys($days,$bar);
$fill[$days[0]]['close']=100;
$result=TrendStore::advance($dir,$snap,$now,static fn()=> $fill);
$data=TrendStore::load($file);
expectTrend($result['new_bars']===4 && $data['bars']['000000.KS'][$days[0]]['close']===103,'only repair missing days');
$before=hash_file('sha256',$file);
ob_start(); trend_comparison_panel($dir); $html=ob_get_clean();
expectTrend(substr_count($html,'(3건)')===2 && str_contains($html,'5/5거래일') && hash_file('sha256',$file)===$before,'group totals and read-only view');
$p=$plan['candidate'];
$simulate=static fn($first)=>TrendResearch::outcome($p,$days,[$days[0]=>array_replace($bar,$first)]+$fill);
expectTrend($simulate([])['status']==='기간 종료' && abs($simulate([])['net']-100*(103*.9995*.99785/(100*1.00015)-1))<1e-8,'fees, slippage, tax');
expectTrend($simulate(['low'=>94])['status']==='손절' && $simulate(['open'=>99,'high'=>111])['status']==='목표','stop and target');
expectTrend($simulate(['high'=>111])['status']==='순서 불명' && $simulate(['open'=>92,'low'=>90])['status']==='미진입','ambiguous high and invalid open');
expectTrend(TrendResearch::outcome($p,array_slice($days,0,4),$fill)['status']==='관찰 중','five full sessions required');
file_put_contents($file,'{');
try { TrendStore::register($dir,$changed); throw new RuntimeException('corrupt file accepted'); }
catch (JsonException $e) { expectTrend(file_get_contents($file)==='{','preserve corrupt records'); }
unlink($file); unlink($dir.'/update.lock'); rmdir($dir); rmdir(dirname($dir));
