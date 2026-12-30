<?php
declare(strict_types=1);
require __DIR__.'/../bin/bootstrap.php';
require __DIR__.'/../bin/type1/Store.php';
use ChartEntryLab\{LeaderPaperStore as P,LeaderUniverse as U,LeaderIndustry as I,LeaderIndustryStore as S,LeaderIndustryFeed as F};
use ChartEntryLab\Type1Scan\Store;

$n=0;
function verifyIndustry(bool $ok,string $msg): void {
    global $n;
    if (!$ok) throw new RuntimeException($msg);
    $n++;
}
function sealIndustry(string $path,array $record): string {
    $record['sha256']=hash('sha256',json_encode($record,JSON_THROW_ON_ERROR));
    Store::atomic($path,$record);
    return hash_file('sha256',$path);
}
$base='2026-12-18';
$day='2026-12-21';
$anchor='2026-12-14';
$a='0035S0.KQ';
$b='000270.KS';
$row=['name'=>'<모의>','date'=>$anchor,'age'=>4,'first'=>null,'close'=>101,'ma'=>100];
$rows=[$a=>$row,$b=>$row];
$groups=[['name'=>'동료','codes'=>['0035S0','000270','000001','000002','000003','000004','000005']]];
foreach ([-1,2,3,4,5,0,-1] as $i=>$change) {
    $prices[$groups[0]['codes'][$i]]=['market'=>$i?'KS':'KQ','amount'=>$i===1?500:100,'change'=>$change];
}
$indices=['KS'=>1,'KQ'=>-2];
$measured=I::measure($rows,$groups,$prices,$indices);
verifyIndustry($measured[$a]['pass'] && $measured[$a]['up']===4 && $measured[$a]['peers']===6,'majority');
verifyIndustry($measured[$b]['pass']===false && $measured[$b]['up']===3,'exact half, remove self');
verifyIndustry($measured[$a]['amountRank']===2 && $measured[$a]['gainRank']===6,'ties');
verifyIndustry($measured[$a]['excess']===1 && $measured[$a]['defense'] && $measured[$b]['defense']===null,'index');
$thin=$prices;
$thin['000004']=$thin['000005']=null;
verifyIndustry(I::measure($rows,$groups,$thin,[])[$a]['pass']===null,'too few');
unset($thin['000004']);
verifyIndustry(I::measure($rows,$groups,$thin,[])[$a]['missing']===1,'missing vs no trade');
verifyIndustry(I::measure($rows,[],$prices,[])[$a]['pass']===null,'unknown group');
$limited=$prices;
$limited['000004']['amount']=null;
$limited['000004']['maxAmount']=100;
$m=I::measure($rows,$groups,$limited,[]);
verifyIndustry($m[$a]['amountRank']===null && $m[$b]['amountRank']===1 && $m[$a]['pass'],'partial rank');

$trade=['name'=>'<모의>','anchor'=>$anchor,'day'=>$day,'state'=>'done'];
$book=[$a=>['symbol'=>$a,'active'=>['net'=>4],'hold'=>['net'=>-2]]+$trade,
       $b=>['symbol'=>$b,'active'=>['net'=>-6],'hold'=>['net'=>8]]+$trade];
$prior=['day'=>$base,'recorded'=>strtotime($day.' 08:59:59 +0900'),'rows'=>$measured];
$test=I::compare($book+[
    'later'=>['state'=>'pending']+$book[$a], 'lost'=>['state'=>'unknown']+$book[$b],
    'old'=>['reconstructed'=>true]+$book[$a], 'different'=>['anchor'=>'other']+$book[$a]
],fn()=>$prior);
verifyIndustry($test['done']===2 && $test['accepted']===1 && $test['pending']===1 && $test['unknown']===1
    && $test['unclassified']===1 && $test['reconstructed']===1,'denominators');
verifyIndustry($test['metrics']['active']==['base'=>-1,'filtered'=>2,'delta'=>3,'entered'=>4],'cash zero');
verifyIndustry($test['metrics']['hold']==['base'=>3,'filtered'=>-1,'delta'=>-4,'entered'=>-2],'paired hold');
verifyIndustry(I::compare($book,fn()=>['recorded'=>$prior['recorded']+1]+$prior)['unclassified']===2,'09:00 excluded');
verifyIndustry(I::compare($book,fn()=>null)['metrics']['active']['base']===null,'no forward data');
verifyIndustry(I::compare([$book[$b]],fn()=>$prior)['metrics']['hold']['entered']===null,'no accepted');

$transport=static function($url,$headers) use($base) {
    if (str_contains($url,'wiseindex')) {
        $id=substr($url,-4);
        return ['info'=>['TRD_DT'=>'/Date('.strtotime($base.' 00:00 +0900').'000)/','CNT'=>1],
            'list'=>[['CMP_CD'=>$id==='1010'?'0035S0':'000001','IDX_CD'=>'G'.$id,'IDX_NM_KOR'=>'WICS 예시']]];
    }
    if (str_contains($url,'data-dbg')) return ['OutBlock_1'=>[]];
    $quote=['stockExchangeType'=>['code'=>'KQ'],'localTradedAt'=>$base.'T15:30:00+09:00','marketStatus'=>'CLOSE',
        'fluctuationsRatioRaw'=>'1','closePriceRaw'=>100,'accumulatedTradingValueRaw'=>1000,'accumulatedTradingVolumeRaw'=>10];
    if (str_contains($url,'index/')) return ['datas'=>[['itemCode'=>'KOSDAQ']+$quote]];
    return ['datas'=>[['itemCode'=>'0035S0']+$quote,['itemCode'=>'000270','localTradedAt'=>'2026-12-17']+$quote]];
};
$batch=(new F($transport))->collect($base,$rows);
$calls=0;
try {
    (new F(static function() use (&$calls) {
        ++$calls;
        throw new RuntimeException('offline');
    }))->collect($base,$rows);
    verifyIndustry(false,'outage must not publish an empty sector result');
} catch (RuntimeException $e) {
    verifyIndustry($calls===3 && $e->getMessage()==='Industry groups unavailable','limit provider outage');
}
verifyIndustry(count($batch['groups'])===1 && $batch['groups'][1010]['name']==='예시' && !$batch['failed'],'WICS date');
verifyIndustry($batch['provider']==='Naver' && count($batch['prices'])===1 && $batch['indices']==['KQ'=>1],'dated fallback');
verifyIndustry(count((new F($transport))->collect($day,$rows)['failed'])===28,'reject stale groups');
$official=static function($url,$headers) use($transport) {
    if (str_contains($url,'wiseindex')) return $transport($url,$headers);
    $ks=str_contains($url,'stk_') || str_contains($url,'kospi_');
    $quote=['BAS_DD'=>'20261218','FLUC_RT'=>'-0.2'];
    if (str_contains($url,'/idx/')) return ['OutBlock_1'=>[['IDX_NM'=>$ks?'코스피':'코스닥']+$quote]];
    $records=[];
    for ($i=0;$i<500;$i++) {
        $records[]=['ISU_CD'=>sprintf('%06d',$i+($ks?0:500)),'MKT_NM'=>$ks?'KOSPI':'KOSDAQ',
            'TDD_CLSPRC'=>'1000','ACC_TRDVOL'=>'10','ACC_TRDVAL'=>'10000']+$quote;
    }
    return ['OutBlock_1'=>$records];
};
$officialBatch=(new F($official))->collect($base,$rows);
verifyIndustry($officialBatch['provider']==='KRX' && $officialBatch['prices']['000270']['market']==='KS'
    && $officialBatch['indices']['KQ']===-0.2,'both KRX markets preferred');

$tmp=sys_get_temp_dir().'/leader-industry-'.bin2hex(random_bytes(8));
putenv('PAPER_STATE_DIR='.$tmp);
mkdir(U::folder(),0770,true);
mkdir(P::folder(),0770,true);
try {
    $state=['days'=>[$base],'last_day'=>$base,'captures'=>[$base=>['snapshot_sha256'=>'x'],$day=>['snapshot_sha256'=>'x']]];
    $board=['schema'=>2,'book'=>[],'scanHash'=>'x','rows'=>$rows,'market'=>['leaders'=>range(1,500)]];
    $hash=sealIndustry(U::folder().'/'.$base.'.json',['day'=>$base]+$board);
    verifyIndustry(S::signals($base)===null && !is_dir(S::folder()),'read only');
    $fixture=static function() use ($groups,$prices,$indices) {
        return compact('groups','prices','indices')+['provider'=>'fixture','failed'=>[]];
    };
    verifyIndustry(S::update($base,$state,$fixture,fn()=>$prior['recorded'])['accepted']===1,'capture');
    $noFeed=static fn()=>throw new RuntimeException('outage');
    verifyIndustry(S::update($base,$state,$noFeed)['status']==='unchanged','no re-fetch');
    $state['days'][]=$day;
    $state['last_day']=$day;
    $source=sealIndustry(U::folder().'/'.$day.'.json',['day'=>$day,'rows'=>[]]+$board);
    $paper=P::folder().'/'.$day.'.json';
    $paperHash=sealIndustry($paper,['schema'=>'leader-m15-v1','day'=>$day,'source'=>$source,'base'=>$hash,'retry'=>false,'book'=>$book]);
    try { S::update($day,$state,$noFeed); } catch (RuntimeException $e) { verifyIndustry($e->getMessage()==='outage','feed failed'); }
    verifyIndustry(S::comparison($day)['accepted']===1 && S::signals($day)===null,'compare before feed');
    verifyIndustry(S::update($day,$state,$fixture)['comparison']['status']==='unchanged','immutable pair');
    verifyIndustry(hash_file('sha256',$paper)===$paperHash && hash_file('sha256',U::folder().'/'.$base.'.json')===$hash,'inputs preserved');
    function lw(mixed $s): string { return htmlspecialchars((string)$s); }
    function lwPct(?float $v): string { return $v===null?'—':sprintf('%+.2f%%',$v); }
    $report=['results'=>[]];
    ob_start();
    require __DIR__.'/../bin/leader_industry_view.php';
    $html=ob_get_clean();
    verifyIndustry(str_contains($html,'+3.00%p') && str_contains($html,'&lt;모의&gt;') && str_contains($html,'비교 완료 2건'),'paired UI');
    $path=S::folder().'/'.$base.'.signals.json';
    file_put_contents($path,'{}');
    try { S::signals($base); throw new LogicException('missing hash accepted'); }
    catch (RuntimeException) { verifyIndustry(file_get_contents($path)==='{}','corrupt preserved'); }
} finally {
    foreach ([S::folder(),P::folder(),U::folder()] as $dir) {
        foreach (glob($dir.'/*') as $file) unlink($file);
        rmdir($dir);
    }
    rmdir($tmp);
}
echo "Leader industry $n passed\n";
