<?php
declare(strict_types=1);
require __DIR__.'/../bin/bootstrap.php';
require __DIR__.'/../bin/type1/Store.php';
use ChartEntryLab\{LeaderPaper as P,LeaderPaperStore as S,LeaderUniverse};
use ChartEntryLab\Type1Scan\Store;
$n=0;
function checkPaper(bool $valid,string $message): void {
    global $n;
    if (!$valid) throw new RuntimeException($message);
    $n++;
}
$symbol='0035S0.KQ';
$second='000270.KS';
$row=['name'=>'<모의>','date'=>'2026-11-30','age'=>3,'rank'=>301,'high'=>99,'ma'=>90,'close'=>90,'first'=>null];
$raw=[];
for ($t=541;$t<=930;$t++) $raw[]=[$t,100,101,100,100,100];
// Before entry, both a target and stop were touched. Neither can trigger an exit.
$raw[0]=[541,100,120,80,100,100];
$daily=['open'=>100,'high'=>120,'low'=>80,'close'=>100,'volume'=>39000];
$d='2026-12-17';
$bars=P::verify($raw,$daily,$d);
checkPaper(P::entry($bars,99)===556,'first 15 close prices, next open');
$copy=$bars;unset($copy[550]);
checkPaper(P::entry($copy,99)===null,'zero volume minute inside hold');
$copy=$bars;$copy[555][3]=99;
checkPaper(P::entry($copy,99)===null,'equal or later second attempt');
$copy=$bars;unset($copy[556]);
checkPaper(P::entry($copy,99)===557,'next traded open');
checkPaper(P::entry(array_filter($bars,fn($t)=>$t>=906,ARRAY_FILTER_USE_KEY),99)===null,'exclude auction');
checkPaper(!P::verify(array_slice($raw,1),$daily,$d),'missing minute');
checkPaper(!P::verify($raw,['close'=>99]+$daily,$d),'daily conflict');
checkPaper(count(P::screen([$row,['close'=>94.5]+$row,['age'=>15]+$row,['close'=>95]+$row,
    ['first'=>'earlier']+$row,['close'=>89]+$row]))===2,'MA boundaries and expiry');
$fetch=static fn()=>['status'=>'ok','bars'=>[$symbol=>$raw]];
$never=static fn()=>throw new RuntimeException('unexpected request');
$empty=static fn()=>['status'=>'credentials','bars'=>[]];
$initial=P::build($d,[$symbol=>$row],[$symbol=>$daily],[],false,$fetch);
$book=$initial['book'];
$id=$symbol.'|'.$row['date'];
$quiet=$raw;
for ($i=380;$i<390;$i++) $quiet[$i][5]=0;
$quiet[0][4]=99;
$conflict=['close'=>101]+$daily;
$quote=['openPrice'=>100.0,'highPrice'=>119.0,'lowPrice'=>80.0,'currentPrice'=>99.0,'accumulatedTradingVolume'=>20];
$regular=[['localDateTime'=>'20261217090000']+$quote,
    ['localDateTime'=>'20261217153000','currentPrice'=>100.0]+$quote];
$paired=static fn($rows,$minutes)=>P::build($d,[$symbol=>$row],[$symbol=>['high'=>119]+$daily],[],false,
    fn()=>['status'=>'ok','bars'=>[$symbol=>$minutes]],fn()=>$rows);
$pair=$paired($regular,$quiet);
checkPaper(isset($pair['rejected'][$symbol]['regularHash']) && !$pair['new'] && !$pair['issues'],'corroborated rejection only');
foreach ([['localDateTime'=>'20261216090000'],['highPrice'=>118],['currentPrice'=>100],
    ['currentPrice'=>99.2],['accumulatedTradingVolume'=>0]] as $bad) {
    $altered=$regular;
    $altered[0]=$bad+$altered[0];
    if (isset($bad['highPrice'])) $altered[1]['highPrice']=118;
    checkPaper(isset($paired($altered,$quiet)['issues'][$symbol]),'mismatched secondary evidence');
}
checkPaper(isset($paired($regular,$raw)['issues'][$symbol]),'no fill from conflicting feeds');
$probe=static fn($minute,$bar,$held=[])=>P::build($d,[$symbol=>$row],[$symbol=>$bar],$held,false,
    fn()=>['status'=>'ok','bars'=>[$symbol=>$minute]]);
$no=$probe($quiet,$conflict);
checkPaper(!P::verify($quiet,$conflict,$d) && !$no['book'] && !$no['issues'] && $no['inputs'][$symbol]
    && $no['rejected'][$symbol]['first']===541 && $no['rejected'][$symbol]['last']===920
    && $no['rejected'][$symbol]['dailyClose']===101,'early failure only, never verify conflicted bars');
$gapBars=$quiet;
$gapBars[0][4]=100;
$missing=$gapBars;
$missing[1][5]=0;
$print=$quiet;
$print[389][5]=1;
$short=$quiet;
$short[379][5]=0;
foreach ([$gapBars,$missing,$print,$short,array_slice($quiet,0,-1)] as $bad) {
    $result=$probe($bad,$conflict);
    checkPaper(!$result['rejected'] && !$result['new'] && $result['inputs'][$symbol]===null
        && isset($result['issues'][$symbol]),'never decide entry, gap, actual print or malformed session');
}
checkPaper($probe($quiet,['high'=>122]+$conflict)['inputs'][$symbol]===null,'high disagreement');
$priorBook=$book;
$priorBook[$id]['day']='2026-12-16';
$result=$probe($quiet,$conflict,$priorBook);
checkPaper($result['inputs'][$symbol]===null && $result['book'][$id]['dailyOnly']===[$d],
    'pending position keeps full verification and fallback');
$result=$probe($missing,$daily);
checkPaper($result['rejected'][$symbol]['failed']===542 && $result['rejected'][$symbol]['close']===null
    && !$result['new'],'zero volume not mislabeled price failure');
checkPaper(count($book)===1 && $book[$id]['active']===null && $book[$id]['entry']===100,'ignore pre-entry extremes');
checkPaper(!$initial['results']['done'] && $initial['results']['delta']===null,'empty paired stats');
foreach ([[93,113,92,100,'stop',93],[113,114,94,100,'target',110],[100,110,95,100,'tie',95]] as [$o,$h,$l,$c,$why,$price]) {
    $b=compact('o','h','l','c');
    $r=P::build('2026-12-18',[],[$symbol=>array_combine(['open','high','low','close'],array_values($b))],$book,false,$empty);
    $exit=$r['book'][$id]['active'];
    checkPaper($exit['reason']===$why && $exit['price']==$price && !$r['results']['done'],'gap/tie and paired delay');
}
checkPaper(P::build('2026-12-18',[],[],$book,false,$never)['results']['unknown']===1,'no daily bar');
checkPaper(P::build('2026-12-21',[],[$symbol=>$daily],$book,true,$never)['results']['unknown']===1,'missing session');
$changed=$raw;$changed[15][2]=110;
$entered=P::build($d,[$symbol=>$row],[$symbol=>$daily],[],false,fn()=>['status'=>'ok','bars'=>[$symbol=>$changed]]);
checkPaper($entered['book'][$id]['active']['minute']===556,'target on entry bar');
$b=$entered['book'];
foreach (['18','21','22','23','24'] as $i=>$date) {
    $r=P::build('2026-12-'.$date,[],[$symbol=>$daily],$b,false,$never);
    $b=$r['book'];
    checkPaper($r['results']['done']===($i===4?1:0),'complete only on T+5');
}
checkPaper(abs($r['results']['active']['mean']-9.670494)<.00001 && $r['results']['hold']['mean']<0,'net costs');
checkPaper($b[$id]['active']===$entered['book'][$id]['active'],'early result frozen');
checkPaper(P::compare([['reconstructed'=>true]+$b[$id]])['done']===0,'late bootstrap excluded');
$tmp=sys_get_temp_dir().'/m15-'.bin2hex(random_bytes(8));
putenv('PAPER_STATE_DIR='.$tmp);
$watch=LeaderUniverse::folder();
$dir=S::folder();
mkdir($watch,0700,true);
$account=$tmp.'/original.json';
file_put_contents($account,'protected');
try {
    $prev='2026-12-16';
    $state=['last_day'=>$d,'days'=>[$prev,$d],'captures'=>[$d=>['snapshot_sha256'=>'h']]];
    checkPaper(S::update($prev,$state,$never)['status']==='skipped' && !is_dir($dir),'no close');
    foreach ([$prev,$d] as $day) {
        $report=['day'=>$day,'schema'=>2,'scanHash'=>'h','book'=>[],'results'=>[],'recorded'=>strtotime($day.' 20:20 +0900'),
            'rows'=>$day===$prev?[$symbol=>$row,$second=>$row,'A'=>$row,'B'=>$row]:[],
            'market'=>['leaders'=>range(1,500),'bars'=>[$symbol=>$daily,$second=>$daily,'A'=>$conflict,'B'=>$daily]]];
        $report['sha256']=hash('sha256',json_encode($report,JSON_THROW_ON_ERROR));
        Store::atomic($watch.'/'.$day.'.json',$report);
    }
    $before=hash_file('sha256',$watch.'/'.$d.'.json');
    $r=S::update($d,$state,fn()=>['status'=>'ok','bars'=>[$symbol=>$raw,'A'=>$quiet,'B'=>$missing]]);
    checkPaper($r['status']==='partial' && $r['entries']===1 && $r['closeWarnings']===1,'incomplete pair');
    $r=S::update($d,$state,function($day,$symbols) use ($second,$raw){
        checkPaper($symbols===[$second],'retry failed symbol only');
        return ['status'=>'ok','bars'=>[$second=>$raw]];
    });
    checkPaper($r['entries']===2 && $r['status']==='saved','same day retry');
    $path=S::path($dir,$d);
    $digest=hash_file('sha256',$path);
    checkPaper(S::update($d,$state,$never)['status']==='unchanged','immutable day');
    checkPaper(hash_file('sha256',$path)===$digest && file_get_contents($account)==='protected'
        && hash_file('sha256',$watch.'/'.$d.'.json')===$before,'no external writes');
    $folder=$watch;
    function lw($s){return htmlspecialchars($s,ENT_QUOTES,'UTF-8');}
    function lwPct($p){return $p===null?'—':sprintf('%+.2f%%',$p);}
    function lwRatio($n,$total){return '—';}
    ob_start();
    require __DIR__.'/../bin/leader_paper_view.php';
    $html=ob_get_clean();
    checkPaper(str_contains($html,'신규 진입 2건') && str_contains($html,'09:16') &&
        str_contains($html,'&lt;모의&gt;') && str_contains($html,'진행 0/5'),'view and escaping');
    checkPaper(str_contains($html,'종가 대조 미확정') && str_contains($html,'09:02 거래량 0')
        && str_contains($html,'15:20 100원') && str_contains($html,'09:01 분 종가 99원'),'separate rejection causes');
    file_put_contents($path,'{}');
    try { S::update($d,$state,$never); throw new LogicException('corrupt file accepted'); }
    catch (RuntimeException $e) {checkPaper(file_get_contents($path)==='{}','corruption retained');}
} finally {
    foreach ([$watch,$dir] as $sub) {
        foreach (glob($sub.'/*') as $file) unlink($file);
        if (is_dir($sub)) rmdir($sub);
    }
    unlink($account);
    rmdir($tmp);
}
echo "leader_paper $n OK\n";
