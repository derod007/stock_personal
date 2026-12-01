<?php
declare(strict_types=1);
require __DIR__.'/../bin/paired_rr_entry.php';
function pe(bool $ok,string $why):void {if(!$ok)throw new RuntimeException($why);echo "PASS $why\n";}
function pt(string $status,?float $net=null):array {
    return ['status'=>$status,'complete'=>in_array($status,['closed','unfilled','cancelled_before_entry'],true),
        'filled'=>in_array($status,['closed','incomplete'],true),'net_return_pct'=>$net];
}
$rows=[['A'=>pt('closed',10),'B'=>pt('unfilled')],['A'=>pt('closed',-8),'B'=>pt('closed',-3)],
    ['A'=>pt('cancelled_before_entry'),'B'=>pt('closed',4)],['A'=>pt('invalid_levels'),'B'=>pt('closed',5)],
    ['A'=>pt('closed',10),'B'=>pt('incomplete')],['A'=>pt('future_quality_blocked'),'B'=>pt('unfilled')]];
$s=PairedRrEntry::summarize($rows); $pair=$s['paired'];
pe($pair['B_minus_A_pct_points']['n']===3&&$pair['excluded']===3,'invalid and unresolved outcomes excluded, never cash zero');
pe(abs($pair['B_minus_A_pct_points']['mean']-(-1/3))<1e-9,'paired opportunity includes missed profit, loss improvement and cash');
pe($pair['B_minus_A_pct_points']['median']===4.0,'median uses individual differences');
pe($pair['both_closed_difference']['n']===1&&$pair['both_closed_difference']['mean']===5.0,'both closed denominator');
pe($pair['A_only_closed_net_pct']['n']===1&&$pair['A_only_closed_net_pct']['mean']===10.0,'missed winning trade retained');
pe($s['B']['closed_net_pct']['n']===3&&$pair['B_opportunity_net_pct']['n']===3,'arm closed and paired sets separate');
pe(PairedRrEntry::stats([])['mean']===null,'empty results stay null');
pe(PairedRrEntry::stats([3,1])['median']===2,'even median');
$reverse=PairedRrEntry::summarize(array_reverse($rows));
pe($reverse==$s,'input order does not change summary');
$plan=['ready'=>true,'entry'=>100,'stop'=>80,'target'=>150,'signal_at'=>1,'order_valid_bars'=>3,'protection_mode'=>'half_risk_v1'];
$future=[['available_at'=>2,'open'=>100,'high'=>125,'low'=>99,'close'=>122,'volume'=>100],
    ['available_at'=>3,'open'=>100,'high'=>110,'low'=>89,'close'=>100,'volume'=>100]];
$a=PaperPatternReplay::trade($plan,$future); $plan['entry']=99; $b=PaperPatternReplay::trade($plan,$future);
pe($a['protection']['policy']===$b['protection']['policy']&&$a['protection']['initial_risk']!==$b['protection']['initial_risk'],'shared policy uses own actual fill');
pe($a['fee_bps_per_side']===10.0&&$b['slippage_bps']===5.0,'same fee and slippage model');
try {PairedRrEntry::verify(__FILE__,str_repeat('0',64));throw new LogicException('accepted changed input');}
catch(RuntimeException $e){pe(str_starts_with($e->getMessage(),'Input changed'),'hash mismatch stops');}
$saved=json_decode(file_get_contents(__DIR__.'/../docs/paired-rr-entry/results.json'),true,512,JSON_THROW_ON_ERROR);
foreach($saved['periods'] as $period) {
    pe(PairedRrEntry::summarize($period['observations'])==$period['summary'],'saved individual outcomes reproduce '.$period['dataset']);
    foreach($period['patterns'] as $pattern=>$expected) {
        $selected=array_values(array_filter($period['observations'],fn($r)=>$r['pattern']===$pattern));
        pe(PairedRrEntry::summarize($selected)==$expected,'saved pattern '.$pattern);
    }
}
