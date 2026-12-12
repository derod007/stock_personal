<?php
declare(strict_types=1);
require __DIR__.'/../bin/bootstrap.php';
use ChartEntryLab\ScanEntryView;
function sv(bool $ok,string $text):void{if(!$ok)throw new RuntimeException($text);echo "PASS $text\n";}
$hana=['symbol'=>'067310.KQ','price'=>53400,'score'=>66,'amount_rank'=>1,'analysis_mode'=>'completed','entry_status'=>'wait_pullback','order_ready'=>false,
    'entry_candidate'=>['low'=>39173,'high'=>41301,'stop'=>35018,'target'=>51200]];
$h=ScanEntryView::decorate($hana);sv(!$h['entry_view']['confirmed']&&$h['entry_view']['target_exceeded'],'Hana target exceeded never confirmed');
sv(abs($h['entry_view']['distance_pct']-22.6573033707865)<1e-8,'distance uses current price and nearest zone boundary');
$near=$hana;$near['symbol']='near';$near['price']=42000;$near['score']=40;
$far=$near;$far['symbol']='far';$far['price']=49000;$far['score']=95;
$ready=$near;$ready['symbol']='ready';$ready['entry_status']='ready';$ready['order_ready']=true;$ready['order_plan']=['ready'=>true,'status'=>'ready','entry'=>42000,'stop'=>35018,'target'=>51200,'reward_risk'=>1.318];
$live=$ready;$live['symbol']='live';$live['analysis_mode']='intraday';$live['entry_status']='intraday_preview';
$fallback=$ready;$fallback['symbol']='fallback';$fallback['analysis_mode']='completed_fallback';
$broken=$ready;$broken['symbol']='broken';$broken['price']=35018;
$missing=$ready;$missing['symbol']='missing';unset($missing['price']);
$rows=ScanEntryView::rows([$hana,$far,$near,$fallback,$live,$broken,$missing,$ready]);
sv($rows[0]['symbol']==='ready','confirmed plan above observations');
$ids=array_column($rows,'symbol');sv(array_search('near',$ids)<array_search('far',$ids)&&array_search('far',$ids)<array_search('067310.KQ',$ids),'distance precedes score, target exceeded below waiting');
foreach([$fallback,$live,$broken,$missing] as $r)sv(!ScanEntryView::decorate($r)['entry_view']['confirmed'],'not confirmed: '.$r['symbol']);
$blocked=$ready;$blocked['entry_status']='risk_blocked';sv(!ScanEntryView::decorate($blocked)['entry_view']['confirmed'],'risk flag cannot be overridden by order_ready');
sv($hana['score']===66&&$hana['entry_candidate']['target']===51200,'display classification preserves score and levels');
foreach($rows as $i=>$r)sv($r['entry_view']['sort_order']===$i,'browser restores server order '.$i);
sv(str_contains(ScanEntryView::modeLabel('completed_fallback'),'대체'),'fallback has visible distinct label');
$client=new ChartEntryLab\CurrentQuoteClient(fn($url)=>[]);
sv($client->daily('005930.KS',1791258000)===null,'missing live input remains missing');
sv(str_contains($client->dailyFailureReason(),'Daum:')&&str_contains($client->dailyFailureReason(),'Yahoo:'),'both provider failures are recorded');
$ui=file_get_contents(__DIR__.'/../index.php');sv(str_contains($ui,'data-entry-order')&&!str_contains($ui,'const entryTier'),'no divergent browser tier logic');
$data=json_decode(file_get_contents(__DIR__.'/../docs/spike-dump-20261006/evening-rr-audit-20261006-2023.json'),true);
$record=array_values(array_filter($data['records'],fn($r)=>$r['name']==='삼성E&A'))[0];
$plan=$record['analysis']['plan'];
$samsung=['price'=>48050,'score'=>24,'analysis_mode'=>'completed','entry_status'=>'ready','order_ready'=>true,'entry_candidate'=>$plan['candidate'],'order_plan'=>$plan];
$v=ScanEntryView::decorate($samsung)['entry_view'];
sv($v['confirmed']&&$v['order_distance_pct']==0.0,'Samsung actual limit equals price despite being below candidate band');
sv(str_contains($v['note'],'관심 구간 아래')&&!str_contains($v['note'],'회복 필요'),'zone position does not invent recovery gate');
sv(str_contains($v['order_note'],'48,050')&&str_contains($v['order_note'],'3.994')&&str_contains($v['order_note'],'실제 주문·체결 상태 아님'),'actual levels RR and lifecycle limitation shown');
$noPlan=$samsung;unset($noPlan['order_plan']);sv(!ScanEntryView::decorate($noPlan)['entry_view']['confirmed'],'ready flag alone cannot imply executable plan');
$invalid=$samsung;$invalid['order_plan']['stop']=48050;sv(!ScanEntryView::decorate($invalid)['entry_view']['confirmed'],'invalid actual plan rejected');
$farOrder=$samsung;$farOrder['symbol']='far_order';$farOrder['price']=49500;$farOrder['score']=99;
$samsung['symbol']='samsung';$ranked=ScanEntryView::rows([$farOrder,$samsung]);
sv($ranked[0]['symbol']==='samsung','ready plans sort by actual limit distance, not candidate zone or score');
foreach([46260,55200] as $px){$bad=$samsung;$bad['price']=$px;sv(!ScanEntryView::decorate($bad)['entry_view']['confirmed'],'actual stop/target boundary demotes display');}
sv($samsung['order_plan']===$plan,'display never mutates operational plan');
echo "SCAN_ENTRY_VIEW_PASS\n";

require_once __DIR__.'/../bin/paper/Chrome.php';
require_once __DIR__.'/../bin/paper/TrendScanPanel.php';
$up = ['daily'=>'up','weekly'=>'range','label'=>'주봉 횡보 / 일봉 상승'];
$make = static fn(array $row, array $overrides=[]): array =>
    array_replace($row, ['ok'=>true, 'trend_context'=>$up, 'name'=>'<&>'], $overrides);
$trendRows = ScanEntryView::rows([
    $make($near),
    $make($ready),
    $make($fallback),
    $make($blocked),
    $make($hana),
    $make($ready, ['trend_context'=>['daily'=>'up','weekly'=>'down']]),
    $make($ready, ['trend_context'=>['daily'=>'range','weekly'=>'up']]),
    $make($ready, ['ok'=>false]),
]);
$picks = trend_scan_rows($trendRows);
sv(count($picks)===2 && $picks[0]['confirmed'] && !$picks[1]['confirmed'], 'trend scan keeps confirmed and waiting, excluding blocked, failed, and non-up rows');
sv($picks[0]['low']===42000 && $picks[1]['low']===39173, 'trend scan displays actual limit and candidate band separately');
ob_start();
trend_scan_panel(['ok'=>true,'rows'=>$trendRows], 'profile=account1');
$html = ob_get_clean();
sv(str_contains($html,'지정가 계획 1개 · 관찰 후보 1개') && str_contains($html,'&lt;&amp;&gt;') && !str_contains($html,'<&>'), 'trend scan HTML shows both states and escapes names');
sv(str_contains($html, '<td class="mono">16.6%</td>') && str_contains($html, '<td class="mono">10.6% ~ 15.2%</td>'),
    'trend scan stop width uses the confirmed entry and both ends of the observation band');
sv(str_contains($html, '<th scope="rowgroup" colspan="10">지정가 계획</th>')
    && str_contains($html, '<th scope="rowgroup" colspan="10">관찰 후보</th>'), 'trend scan renders separate groups');
$observe = static fn(string $symbol, int $price, int $stop, int $target): array =>
    $make($near, ['symbol'=>$symbol, 'price'=>$price,
        'entry_candidate'=>['low'=>90,'high'=>110,'stop'=>$stop,'target'=>$target]]);
$rankedPicks = trend_scan_rows(ScanEntryView::rows([
    $observe('inside_low_rr', 100, 80, 120),
    $observe('inside_wider', 100, 70, 145),
    $observe('far_high_rr', 140, 80, 200),
    $observe('inside_narrower', 100, 85, 125),
    $observe('below_band', 89, 80, 120),
    $make($ready),
]));
sv(array_column(array_column($rankedPicks, 'row'), 'symbol') ===
    ['ready','inside_narrower','inside_wider','below_band','far_high_rr','inside_low_rr'],
    'confirmed group first, then RR threshold, distance and smaller stop width');
sv($rankedPicks[2]['review_rr'] === 1.5 && $rankedPicks[3]['review_price']===90 && $rankedPicks[4]['review_price']===110
    && $rankedPicks[0]['review_price']===42000,
    '1.5 qualifies and review price uses the quote, nearest band edge or confirmed limit');
foreach (['rejected_rr'=>'반등 확인 · 손익비 부족', 'await_confirmation'=>'반등 확인 대기'] as $status=>$label) {
    $observations = ScanEntryView::rows([$make($near, ['entry_status'=>$status])]);
    ob_start();
    trend_scan_panel(['ok'=>true, 'rows'=>$observations], '');
    $observationHtml = ob_get_clean();
    sv(str_contains($observationHtml, '<strong>'.$label.'</strong>')
        && str_contains($observationHtml, '지정가 계획 0개 · 관찰 후보 1개'), 'trend scan distinguishes '.$status.' without promoting the candidate');
}
ob_start();
trend_scan_panel(['ok'=>false], '');
$failure = ob_get_clean();
sv(str_contains($failure,'role="alert"') && !str_contains($failure,'지정가 계획'), 'scan failure stays distinct from zero candidates');
