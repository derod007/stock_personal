<?php
declare(strict_types=1);
require __DIR__.'/../bin/bootstrap.php';
foreach (['Store','Tracker','Charts'] as $part) require __DIR__.'/../bin/type1/'.$part.'.php';
use ChartEntryLab\{LeaderMarket,LeaderResults,LeaderUniverse,LeaderRecovery,LeaderPaperStore};
use ChartEntryLab\Type1Scan\Store;

$checks=0;
function ok500(bool $pass,string $why): void {
    global $checks;
    if (!$pass) throw new RuntimeException($why);
    $checks++;
}
function reject500(callable $test,string $why): void {
    try { $test(); } catch (RuntimeException|InvalidArgumentException|JsonException $e) { ok500(true,$why); return; }
    throw new RuntimeException($why);
}
foreach ([1=>100,100=>100,101=>300,300=>300,301=>500,500=>500] as $rank=>$band)
    ok500(LeaderResults::band($rank)===$band,'boundary '.$rank);
foreach ([0,501] as $rank) reject500(fn()=>LeaderResults::band($rank),'out of range');
$days=[];
for ($i=0;$i<55;$i++) $days[]=date('Y-m-d',strtotime("2026-01-05 +$i weekdays"));
$at=static fn($i)=>array_slice($days,0,$i+1);
$day=$days[35];
$symbol='0035S0.KQ';
$normal=['open'=>105,'high'=>110,'low'=>101,'close'=>108,'volume'=>100];
$base=['open'=>100,'high'=>112,'low'=>99,'close'=>108,'volume'=>300];
$pool=[];
for ($i=1;$i<=501;$i++) $pool[sprintf('%06d.KS',$i)]=['name'=>'샘플','rank'=>$i,'won'=>99999-$i];
$input=static function($date,$extra) use ($days,$pool,$symbol,$normal,$base) {
    $i=array_search($date,$days,true);
    $leaders=array_slice($pool,0,500,true);
    if ($i<35) {
        $symbols=array_keys($leaders);
        $symbols[300]=$symbol;
        $leaders=array_combine($symbols,array_values($leaders));
    }
    $bars=array_fill_keys(array_keys($leaders),$normal);
    if ($i===32) $bars[$symbol]=$base;
    elseif ($i>=35 && in_array($symbol,$extra,true)) $bars[$symbol]=$normal;
    return ['day'=>$date,'source'=>'KRX','leaders'=>$leaders,'bars'=>$bars];
};
$report=LeaderUniverse::build($at(35),$input,null);
$signal=reset($report['book']);
ok500($report['rows'][$symbol]['todayRank']===null && $report['rows'][$symbol]['status']==='돌파 임박','outside 500');
ok500($signal['rank']===301 && $signal['band']===500 && $signal['kind']==='near','frozen cohort');
ok500($report['results'][500]['near']['mean']===null,'no invented zero return');
reject500(fn()=>LeaderUniverse::build($at(34),$input,null),'calendar');
reject500(fn()=>LeaderUniverse::build($at(35),fn($d)=>['day'=>$d,'leaders'=>[]],null),'short list');
$s=$report['rows'][$symbol];
$book=$report['book'];
for ($i=36;$i<=41;$i++) {
    $r=$s;
    $r['todayRank']=2;
    $r['age']=$i-32;
    $bar=['open'=>100,'low'=>90,'close'=>110,'high'=>110,'volume'=>10];
    if ($i===37) {
        $r['firstClose']=$days[$i];
        $r['status']='종가 돌파';
        $bar['close']=$bar['high']=113;
    }
    if ($i>=38) {
        $r['date']=$days[38];
        $r['rank']=3;
        $r['status']='신규 기준봉';
    }
    $book=LeaderResults::advance($book,[$symbol=>$r],[$symbol=>$bar],$at($i));
    if ($i===36) ok500(count($book)===1,'no repeated near');
    if ($i===37) ok500(count($book)===2 && reset($book)['breakout']==='hit','first breakout');
    if ($i===39) ok500(reset($book)['outcome']==='pending','day four');
    if ($i===40) ok500(reset($book)['outcome']==='complete' && in_array($symbol,LeaderResults::pending($book),true),'pending after replacement');
}
$totals=LeaderResults::summarize($book);
ok500($totals[500]['near']['hits']===1 && $totals[500]['near']['resolved']===1,'resolved');
ok500(abs($totals[500]['near']['mean']-10)<1e-8 && $totals[500]['near']['positive']===1,'open to day five');
ok500($totals[500]['close']['pending']===1 && $totals[100]['near']['total']===0,'no band change');
$gap=LeaderResults::advance($report['book'],[],[],$at(36));
$gap=LeaderResults::advance($gap,[$symbol=>$s],[$symbol=>$normal],$at(37));
ok500(reset($gap)['outcome']==='unknown' && !isset(reset($gap)['open']),'no shifted entry');
ok500(LeaderResults::summarize($gap)[500]['near']['resolved']===0,'unknown not a miss');
$late=LeaderResults::advance($report['book'],[$symbol=>$s],[$symbol=>$normal],$at(37),true);
ok500(reset($late)['missingDay']===$days[36],'missed close');
$end=['age'=>15]+$s;
ok500(!LeaderResults::advance([],[$symbol=>$end],[$symbol=>$normal],$at(47)),'no new signal at expiry');
$expired=LeaderResults::advance($report['book'],[$symbol=>$end],[$symbol=>$normal],$at(36));
ok500(reset($expired)['breakout']==='expired','expiry');
$replace=LeaderResults::advance($report['book'],[$symbol=>['date'=>$days[36],'status'=>'신규 기준봉']+$s],[$symbol=>$normal],$at(36));
ok500(reset($replace)['breakout']==='replaced','replacement');
$sample=[];
foreach ([8,-3,4,1] as $change) $sample[]=['change'=>$change,'outcome'=>'complete']+$signal;
ok500(LeaderResults::summarize($sample)[500]['near']['median']===2.5,'median');

$markets=[];
foreach (['KOSPI','KOSDAQ'] as $idx=>$market) {
    for ($i=1;$i<=502;$i++) {
        $markets[$market][]=['ISU_CD'=>$idx===1 && $i===1?'0035S0':sprintf('%06d',$idx*1000+$i),
            'ISU_NM'=>$i===2?'KODEX 제외':'테스트','BAS_DD'=>str_replace('-','',$day),'MKT_NM'=>$market,
            'ACC_TRDVAL'=>20000-$i,'TDD_OPNPRC'=>100,'TDD_HGPRC'=>120,'TDD_LWPRC'=>98,'TDD_CLSPRC'=>104,'ACC_TRDVOL'=>99];
    }
}
$krx=LeaderMarket::fromExchange($day,$markets);
ok500($krx['leaders'][$symbol]['rank']===2 && count($krx['leaders'])===500 && !isset($krx['leaders']['000002.KS']),'market merge and exclusions');
reject500(fn()=>LeaderMarket::fromExchange($days[36],$markets),'wrong session');
$dir=sys_get_temp_dir().'/leader500-'.bin2hex(random_bytes(8));
$folder=$dir.'/type1-observations';
$root=$dir.'/leader-watch-v2';
mkdir($folder,0700,true);
try {
    $krxFeed=new LeaderMarket($root.'/market',static function($url) use ($markets) {
        $d=substr($url,-8);
        $rs=$markets[str_contains($url,'stk_bydd')?'KOSPI':'KOSDAQ'];
        foreach ($rs as &$r) $r['BAS_DD']=$d;
        return ['OutBlock_1'=>$rs];
    });
    $scan=array_map(fn($sym)=>['yahoo'=>$sym],array_slice(array_keys($krx['leaders']),0,100));
    $classes=$markets;
    foreach (['37550L','0220WL','005935','005387','005389'] as $i=>$code) {
        $classes['KOSPI'][$i]['ISU_CD']=$code;
        $classes['KOSPI'][$i]['ISU_NM']='우선주';
    }
    $listed=LeaderMarket::fromExchange($day,$classes);
    foreach (['37550L','0220WL','005935','005387','005389'] as $code) {
        ok500(isset($listed['leaders'][$code.'.KS'],$listed['bars'][$code.'.KS']),'official share code '.$code);
    }
    $classes['KOSDAQ'][1]['ISU_CD']='37550L';
    reject500(fn()=>LeaderMarket::fromExchange($day,$classes),'duplicate code across markets');
    $classes['KOSDAQ'][1]['ISU_CD']='A37550L';
    reject500(fn()=>LeaderMarket::fromExchange($day,$classes),'no guessed alias');
    foreach (['15:29:00','16:00:00','20:00:00'] as $time) {
        ok500(!LeaderMarket::regularClose($day,['marketStatus'=>'CLOSE','localTradedAt'=>$day.'T'.$time.'+09:00']),'wrong session');
    }
    ok500(LeaderMarket::regularClose('2026-11-19',['marketStatus'=>'CLOSE','localTradedAt'=>'2026-11-19T16:30:00.000+09:00']),'late close');
    $bar=['open'=>1,'high'=>3,'low'=>1,'close'=>2,'volume'=>50];
    $audit=LeaderUniverse::compareBars(['a'=>$bar,'b'=>$bar],['a'=>['close'=>3]+$bar]);
    ok500($audit['compared']===1 && $audit['missingOfficial']===1 && $audit['differences']['close']===1
        && array_sum($audit['differences'])===1,'audit separates missing and changed bars');
    $snap=['day'=>$day,'leaders'=>$scan];
    $bytes=json_encode($snap,JSON_THROW_ON_ERROR);
    $path=$folder.'/snapshot-'.$day.'.json';
    file_put_contents($path,$bytes);
    $state=['last_day'=>$day,'days'=>$at(35),'captures'=>[$day=>['snapshot_sha256'=>hash('sha256',$bytes)]]];
    ok500(LeaderUniverse::save($folder,$state,$days[36],$krxFeed)['status']==='skipped','no close');
    $saved=LeaderUniverse::save($folder,$state,$day,$krxFeed);
    ok500($saved['status']==='saved' && $saved['universe']===500,'publish');
    $path2=$root.'/'.$day.'.json';
    $before=hash_file('sha256',$path2);
    $offline=new LeaderMarket($root.'/market',fn()=>throw new RuntimeException('unexpected fetch'));
    ok500(LeaderUniverse::save($folder,$state,$day,$offline)['status']==='unchanged' && hash_file('sha256',$path2)===$before,'immutable repeat');
    ok500(file_get_contents($path)===$bytes && !is_dir($dir.'/leader-watch-v1'),'isolated files');
    // Simulate an immutable provisional close. The next board must use KRX
    // history without replacing that file or changing the prior ranking.
    $provisional=LeaderUniverse::read($path2);
    $provisional['market']['source']='Daum/Naver';
    $provisional['market']['bars'][$symbol]['close']=105;
    $provisional['sha256']=hash('sha256',json_encode($provisional,JSON_THROW_ON_ERROR));
    $published=json_encode($provisional,JSON_THROW_ON_ERROR);
    file_put_contents($path2,$published);
    $next=$days[36];
    $nextBytes=json_encode(['day'=>$next,'leaders'=>$scan],JSON_THROW_ON_ERROR);
    file_put_contents($folder.'/snapshot-'.$next.'.json',$nextBytes);
    $nextState=['last_day'=>$next,'days'=>$at(36),'captures'=>[$next=>['snapshot_sha256'=>hash('sha256',$nextBytes)]]];
    $pending=new LeaderMarket($root.'/market',static function($url) use ($markets) {
        ok500(str_starts_with($url,'https://data-dbg.krx.co.kr/'),'official endpoint only');
        return ['OutBlock_1'=>str_contains($url,'stk_bydd')?$markets['KOSPI']:[]];
    });
    $missing=LeaderUniverse::save($folder,$nextState,$next,$pending);
    ok500($missing['reason']==='awaiting_krx' && !file_exists($root.'/'.$next.'.json')
        && !file_exists($root.'/market/'.$next.'.json'),'no partial market publication');
    $result=LeaderUniverse::save($folder,$nextState,$next,$krxFeed);
    $nextBoard=LeaderUniverse::read($root.'/'.$next.'.json');
    ok500($result['priorPriceAudit']['differences']['close']===1 && $nextBoard['sources'][$day]==='KRX'
        && file_get_contents($path2)===$published,'official history and immutable prior board');
    putenv('PAPER_STATE_DIR='.$dir);
    $tail=$nextState;
    foreach ([$days[37],$days[38]] as $later) {
        $bytes=json_encode(['day'=>$later,'leaders'=>$scan],JSON_THROW_ON_ERROR);
        file_put_contents($folder.'/snapshot-'.$later.'.json',$bytes);
        $tail['days'][]=$later;
        $tail['last_day']=$later;
        $tail['captures'][$later]=['snapshot_sha256'=>hash('sha256',$bytes)];
    }
    $never=fn()=>throw new RuntimeException('unexpected minute query');
    $blocked=LeaderRecovery::run($tail,$pending,$never,true);
    ok500($blocked['day']===$days[37] && $blocked['reason']==='awaiting_krx' &&
        !is_file($root.'/'.$days[38].'.json'),'pause at first unavailable market');
    $badState=$tail;
    $badState['captures'][$days[37]]['snapshot_sha256']='bad';
    reject500(fn()=>LeaderRecovery::run($badState,$krxFeed,$never,true),'reject changed historical input');
    $progress=LeaderRecovery::run($tail,$krxFeed,$never,false);
    ok500(array_keys($progress['recovered'])===[$days[37]] && !is_file($root.'/'.$days[38].'.json'),
        'evening catch-up leaves current day to normal pipeline');
    $last=LeaderRecovery::run($tail,$krxFeed,$never,true);
    $paper=LeaderPaperStore::read(LeaderPaperStore::folder().'/'.$days[38].'.json');
    ok500(array_keys($last['recovered'])===[$days[38]] && $paper['previous']===$days[37] &&
        !$paper['gap'] && $paper['base']===hash_file('sha256',$root.'/'.$days[37].'.json'),'resume in order');
    ok500(LeaderRecovery::run($tail,$offline,$never,true)['status']==='unchanged','idempotent recovery');
    $failure=LeaderRecovery::sectors($tail,fn()=>throw new RuntimeException('provider down'));
    ok500($failure[$days[38]]['status']==='failed' && LeaderRecovery::run($tail,$offline,$never,true)['status']==='unchanged',
        'sector outage does not repeat simulation');
    $broken=json_decode(file_get_contents($path2),true);
    $broken['market']['leaders'][$symbol]['rank']=400;
    file_put_contents($path2,json_encode($broken));
    reject500(fn()=>LeaderUniverse::save($folder,$state,$day,$offline),'corrupt report refused');
} finally {
    foreach ([$root.'/market',$root,$folder,$dir.'/leader-m15-v1',$dir.'/leader-industry-v1'] as $sub) {
        foreach(glob($sub.'/*') as $file) unlink($file);
        if(is_dir($sub)) rmdir($sub);
    }
    rmdir($dir);
}
echo "leader_top500 $checks OK\n";
