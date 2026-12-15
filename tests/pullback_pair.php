<?php
declare(strict_types=1);
require_once __DIR__.'/../bin/paper/PullbackPair.php';

use ChartEntryLab\PaperJournal;

function expectPair(bool $ok,string $msg): void {
    if (!$ok) throw new RuntimeException($msg);
    echo "PASS $msg\n";
}
function rejectedPair(callable $fn,string $msg): void {
    try { $fn(); } catch (RuntimeException|LogicException $e) {
        expectPair(str_contains($e->getMessage(),$msg),$e->getMessage());
        return;
    }
    throw new RuntimeException("Expected rejection: $msg");
}

$dir=sys_get_temp_dir().'/pair-'.bin2hex(random_bytes(7));
mkdir($dir);
putenv('PAPER_STATE_DIR='.$dir);
$original=$dir.'/paper-kr-recovery-v2-forward.json';
file_put_contents($original,'not a readable account');
$journal=PullbackPair::journal();
$file=PullbackPair::folder().'/pair.json';
try {
    $first=new DateTimeImmutable('2025-10-06');
    $bars=$days=[];
    for ($i=0;$i<63;$i++) {
        $day=$first->modify("+$i weekdays")->format('Y-m-d');
        $days[]=$day;
        $at=PaperDatedTop100Replay::sessionClose($day);
        $c=1000+($i<30?50+$i:80+($i-30)*.4);
        if ($i>=55) $c=[1088,1086,1084.5,1084,1085.5,1085,1086,1087][$i-55];
        $o=$i===59?1084.2:$c-.2;
        $bars[]=['time_kst'=>$day.' 09:00:00','available_at'=>$at,'open'=>$o,
            'high'=>($i===58?1086:$c+.8),'low'=>min($o,$c)-.4,'close'=>$c,
            'volume'=>$i>=56&&$i<=58?500:($i===59?1400:1000)];
    }
    $bars[61]['high']=1100;
    $run=static function (int $i,bool $bad=false,bool $missing=false) use ($bars,$days,$journal) {
        $at=$bars[$i]['available_at'];
        $raw=array_slice($bars,0,$i+1);
        $sym=$i===59?'005930.KS':'000660.KS';
        $r=['symbol'=>$sym,'name'=>'<script>test</script>','analysis_symbol'=>$sym,'status'=>'evaluated','session'=>$at,
            'bars'=>$raw,'input_hash'=>$bad?'bad':hash('sha256',json_encode($raw,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE))];
        $snap=['day'=>$days[$i],'as_of'=>$at+100,'days'=>array_slice($days,0,$i+1),'prices'=>[]];
        $audit=['records'=>[$r],'recorded_at'=>$at+10];
        $source=['file'=>'fixture.json','audit'=>hash('sha256',json_encode($audit)),
            'calendar'=>hash('sha256',json_encode($snap))];
        PullbackPair::advance($journal,$audit,[$sym=>'test'],$snap,$at+300,
            static fn($symbol)=>$missing?[]:$raw,$source);
        return $source;
    };
    $start=$bars[59]['available_at']-1000;
    PullbackPair::initialize($journal,$start);
    $source=$run(59);
    $state=$journal->read()['state'];
    expectPair($state['days'][$days[59]]['source']===$source,'audit file and both hashes survive journal reload');
    expectPair(!$state['accounts']['baseline']['active'] && isset($state['accounts']['relaxed']['active']['005930.KS']),'only relaxed arm orders');
    expectPair($state['days'][$days[59]]['spread']===0.0,'no same-day fill');
    $hash=hash_file('sha256',$file);
    rejectedPair(fn()=>$run(59),'Already committed');
    rejectedPair(fn()=>$run(60,true),'input mismatch');
    rejectedPair(fn()=>$run(60,false,true),'Missing active price');
    PullbackPair::initialize($journal,$start+500);
    expectPair(hash_file('sha256',$file)===$hash,'failed updates and repeat init preserve pair');
    $run(61);
    $state=$journal->read()['state'];
    $gap=$state['days'][$days[60]];
    expectPair($gap['catchup'] && !$gap['signals'] && $gap['relaxed']['held']===1,'missing day tracks existing order only');
    expectPair($state['accounts']['relaxed']['closed_trades']===1 && $state['days'][$days[61]]['spread']>0,'out-of-list fill and exit');
    expectPair(in_array('trade_exit_policy_assigned',array_column($journal->read()['events'],'type'),true),'v2 protection on new fill');
    $hash=hash_file('sha256',$file);
    ob_start();
    require __DIR__.'/../paper_pullback_pair.php';
    $html=ob_get_clean();
    expectPair(str_contains($html,'&lt;script&gt;test') && str_contains($html,'보유·주문 추적'),'escaped action and catchup on page');
    expectPair($hash===hash_file('sha256',$file) && file_get_contents($original)==='not a readable account','view is read-only and operational journal untouched');
} finally {
    foreach ([$original,$file,$file.'.lock'] as $f) if (is_file($f)) unlink($f);
    if (is_dir(PullbackPair::folder())) rmdir(PullbackPair::folder());
    rmdir($dir);
}
