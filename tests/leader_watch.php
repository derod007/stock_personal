<?php
declare(strict_types=1);
require __DIR__.'/../bin/bootstrap.php';
foreach (['Tracker','Store','Charts'] as $part) require __DIR__.'/../bin/type1/'.$part.'.php';
use ChartEntryLab\{KrAmountLeadersClient,LeaderBoard,LeaderQuotes,LeaderWatch,NaverDailyQuotes,SymbolMap};

$count = 0;
function checkWatch(bool $ok, string $label): void {
    global $count;
    if (!$ok) throw new RuntimeException($label);
    ++$count;
}
function failsWatch(callable $test,string $label): void {
    try { $test(); } catch (RuntimeException|JsonException $e) { checkWatch(true,$label); return; }
    throw new RuntimeException($label);
}
foreach ([
    ['A0035S0','KR70035S0001','0035S0'],['','KR70035S0001','0035S0'],
    ['A005930','KR7005930003','005930'],['A18064K','KR718064K016','18064K'],
    ['A0035S0','KR7005930003',null],['','123456789',null],['0035-S0','',null]
] as [$symbol,$isin,$want]) checkWatch(KrAmountLeadersClient::shortCode($symbol,$isin)===$want,'short code '.$symbol);
checkWatch(NaverDailyQuotes::codeOf('0035S0.KQ')===null,'operational naver remains digit-only');
checkWatch(SymbolMap::resolveInput('0035S0')==='0035S0.KQ' && SymbolMap::resolveInput('빅웨이브로보틱스')==='0035S0.KQ','chart');
$legacy=['name'=>'빅웨이브로보틱스','yahoo'=>'350001.KQ'];
checkWatch(LeaderWatch::symbol($legacy,'2026-12-16')==='0035S0.KQ','legacy');
checkWatch(LeaderWatch::symbol($legacy,'2026-12-17')==='350001.KQ','time bound');
$legacy['name']='다른 종목';
checkWatch(LeaderWatch::symbol($legacy,'2026-12-16')==='350001.KQ','exact identity');

$days=$bars=[];
$normal=['open'=>105,'high'=>110,'low'=>100,'close'=>108,'volume'=>100];
$strong=['open'=>100,'high'=>112,'low'=>99,'close'=>108,'volume'=>300];
for ($i=0;$i<37;$i++) {
    $day=date('Y-m-d',strtotime("2026-01-05 +$i weekdays"));
    $days[]=$day;
    $bars[$day]=['time'=>strtotime($day.' 09:00 +0900')] + ($i===20?$strong:$normal);
}
$start=$days[20];
$at=static fn($age)=>array_slice($days,0,21+$age);
$base=LeaderWatch::measure($bars,$at(0))+['date'=>$start];
checkWatch($base['qualified'] && $base['multiple']==3,'exact boundaries');
foreach(['volume'=>299,'close'=>107] as $key=>$val){
    $weak=$bars;
    $weak[$start][$key]=$val;
    checkWatch(!LeaderWatch::measure($weak,$at(0))['qualified'],'weak '.$key);
}
failsWatch(fn()=>LeaderWatch::measure(array_slice($bars,1),$at(0)),'missing history');
foreach([0=>'신규 기준봉',2=>'관찰 초기',3=>'돌파 임박',15=>'돌파 임박'] as $age=>$expected)
    checkWatch(LeaderWatch::assess($base,$bars,$at($age))['status']===$expected,'age '.$age);
failsWatch(fn()=>LeaderWatch::assess($base,$bars,$at(16)),'expiry');
$test=$bars;
$test[$days[23]]['high']=115;
checkWatch(LeaderWatch::assess($base,$test,$at(3))['status']==='장중 돌파 후 밀림','wick');
$test[$days[23]]['close']=114;
checkWatch(LeaderWatch::assess($base,$test,$at(3))['status']==='종가 돌파','close');
checkWatch(LeaderWatch::assess($base,$test,$at(4))['status']==='돌파 후 이탈','lost');
unset($test[$days[22]]);
failsWatch(fn()=>LeaderWatch::assess($base,$test,$at(4)),'gap');
$test=$bars;
$test[$start]['high']=130;
failsWatch(fn()=>LeaderWatch::assess($base,$test,$at(4)),'revised');
$cutoff=strtotime($start.' 16:00 +0900');
checkWatch(count(LeaderWatch::candles($bars,'0035S0.KQ',$cutoff))===21,'future excluded');
$xml='<chartdata symbol="0035S0" timeframe="day"><item data="'.str_replace('-','',$start).'|100|112|99|108|300"/></chartdata>';
$pending=['synthetic'=>true,'is_complete'=>false,'volume'=>0]+$bars[$start];
$merged=LeaderQuotes::supplement('0035S0.KQ',$start,[$pending],$xml,$cutoff);
checkWatch($merged[0]['volume']==300 && $merged[0]['ohlcv_source']==='naver_daily','evidence');
failsWatch(fn()=>LeaderQuotes::supplement('005930.KS',$start,[$pending],$xml,$cutoff),'wrong stock');
$t=$bars[$start]['time'];
$five=[['time'=>$t]+$normal,['time'=>$t+300,'close'=>113,'high'=>114]+$normal];
checkWatch(LeaderWatch::intraday($five,112,$start,$t+599)['hit']===null,'partial bar');
checkWatch(LeaderWatch::intraday($five,112,$start,$t+600)['hit']==='09:10','five minute close');
failsWatch(fn()=>LeaderWatch::intraday([$five[1]],112,$start,$t+600),'missing open');
$five[]=['time'=>$t+600,'volume'=>0]+$normal;
$partial=LeaderWatch::intraday($five,112,$start,$t+390*60);
checkWatch($partial['partial'] && $partial['time']==='09:10' && $partial['hit']==='09:10','tail does not erase first hit');
checkWatch(LeaderWatch::intraday([$five[0]],112,$start,$t+390*60)['partial'],'no full day claim');
failsWatch(fn()=>LeaderWatch::intraday([$five[0],$five[2]],112,$start,$t+900),'interior gap');

$dir=sys_get_temp_dir().'/leader-'.bin2hex(random_bytes(7));
$folder=$dir.'/type1-observations';
mkdir($folder,0700,true);
$day=$days[23];
$state=['days'=>$at(3),'last_day'=>$day,'captures'=>[]];
$symbol='0035S0.KQ';
$requests=[];
$fetch=static function($s) use (&$requests,$bars) { $requests[]=$s; return $bars; };
try {
    foreach ([$start,$day] as $d) {
        $leaders=[];
        for ($i=1;$i<=100;$i++) {
            $s=$i===1 && $d===$start ? $symbol : sprintf('%06d.KQ',$i);
            $leaders[]=['yahoo'=>$s,'name'=>$s,'rank'=>$i];
        }
        $snap=['day'=>$d,'days'=>array_slice($days,0,array_search($d,$days,true)+1),
            'as_of'=>strtotime($d.' 18:00 +0900'),'prices'=>$d===$start?[$symbol=>array_values($bars)]:[],
            'leaders'=>$leaders];
        $bytes=json_encode($snap,JSON_THROW_ON_ERROR);
        file_put_contents($folder.'/snapshot-'.$d.'.json',$bytes);
        $state['captures'][$d]=['snapshot_sha256'=>hash('sha256',$bytes)];
    }
    checkWatch(LeaderBoard::save($folder,$state,$days[24],$fetch)['status']==='skipped','no close');
    checkWatch(LeaderBoard::save($folder,$state,$day,$fetch)['tracked']===1,'saved');
    $path=$dir.'/leader-watch-v1/'.$day.'.json';
    $report=LeaderBoard::read($path);
    checkWatch($report['rows'][$symbol]['todayRank']===null && $report['rows'][$symbol]['status']==='돌파 임박','outside top 100');
    $supplement = LeaderBoard::build($at(3),static function($d) use ($folder,$start,$symbol) {
        $file=$folder.'/snapshot-'.$d.'.json';
        if (!is_file($file)) return null;
        $data=json_decode(file_get_contents($file),true);
        if ($d===$start) $data['prices'][$symbol][20]['synthetic']=true;
        return $data;
    },static fn($s)=>$s===$symbol?$bars:[]);
    checkWatch($supplement['rows'][$symbol]['supplemented'] && !$supplement['rows'][$symbol]['corrected'],'isolated alphanumeric fetch');
    $hash=hash_file('sha256',$path);
    checkWatch(LeaderBoard::save($folder,$state,$day,$fetch)['status']==='unchanged' && $requests===[$symbol]
        && hash_file('sha256',$path)===$hash,'immutable');
    file_put_contents($path,'{');
    failsWatch(fn()=>LeaderBoard::save($folder,$state,$day,$fetch),'damage');
    checkWatch(file_get_contents($path)==='{','do not repair');
} finally {
    foreach ([$dir.'/leader-watch-v1',$folder] as $sub) {
        foreach(glob($sub.'/*') as $f) unlink($f);
        if (is_dir($sub)) rmdir($sub);
    }
    rmdir($dir);
}
echo "leader_watch: $count OK\n";
