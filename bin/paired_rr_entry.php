<?php
declare(strict_types=1);
require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/paper/PatternReplay.php';
use ChartEntryLab\CandleClock;

/** Frozen-signal counterfactual, not a portfolio or a new signal detector. */
final class PairedRrEntry
{
    public static function stats(array $values):array
    {
        sort($values, SORT_NUMERIC); $n=count($values);
        return ['n'=>$n,'mean'=>$n?array_sum($values)/$n:null,
            'median'=>$n?($values[intdiv($n-1,2)]+$values[intdiv($n,2)])/2:null,
            'positive'=>count(array_filter($values,fn($v)=>$v>0)),
            'negative'=>count(array_filter($values,fn($v)=>$v<0)),
            'zero'=>count(array_filter($values,fn($v)=>$v==0))];
    }
    public static function opportunity(array $trade):?float
    {
        if (empty($trade['complete'])) return null;
        return match($trade['status']) {
            'closed'=>(float)$trade['net_return_pct'],
            'unfilled','cancelled_before_entry'=>0.0,
            default=>null,
        };
    }
    public static function summarize(array $rows):array
    {
        $out=['signals'=>count($rows)]; $delta=[]; $aValues=[]; $bValues=[]; $both=[]; $aOnly=[];
        foreach(['A','B'] as $arm) {
            $statuses=[]; $closed=[]; $filled=0;
            foreach($rows as $r) {
                $t=$r[$arm]; $statuses[$t['status']]=($statuses[$t['status']]??0)+1;
                $filled+=(int)$t['filled'];
                if($t['status']==='closed')$closed[]=$t['net_return_pct'];
            }
            ksort($statuses); $out[$arm]=['statuses'=>$statuses,'filled'=>$filled,'closed_net_pct'=>self::stats($closed)];
        }
        foreach($rows as $r) {
            $a=self::opportunity($r['A']); $b=self::opportunity($r['B']);
            if($a===null||$b===null)continue;
            $aValues[]=$a; $bValues[]=$b; $delta[]=$b-$a;
            if($r['A']['status']==='closed'&&$r['B']['status']==='closed')$both[]=$b-$a;
            if($r['A']['status']==='closed'&&!$r['B']['filled'])$aOnly[]=$a;
        }
        $out['paired']=['A_opportunity_net_pct'=>self::stats($aValues),'B_opportunity_net_pct'=>self::stats($bValues),
            'B_minus_A_pct_points'=>self::stats($delta),'both_closed_difference'=>self::stats($both),
            'A_only_closed_net_pct'=>self::stats($aOnly),'excluded'=>count($rows)-count($delta)];
        return $out;
    }
    public static function verify(string $path,string $hash):void
    {
        if(!is_file($path)||!hash_equals($hash,hash_file('sha256',$path)))throw new RuntimeException('Input changed or missing: '.$path);
    }
    public static function run(string $history,string $pinsPath):array
    {
        $pinsBytes=file_get_contents($pinsPath); $pins=json_decode($pinsBytes,true,512,JSON_THROW_ON_ERROR);
        $result=['version'=>'paired_rr_entry_v1','inputs_lf_sha256'=>PaperStrategyVersion::fileHash($pinsPath),'protection'=>'half_risk_v1','periods'=>[]];
        $allFiles=[$pinsPath=>hash('sha256',$pinsBytes)];
        foreach($pins['periods'] as $p) {
            $dir=$history.'/'.$p['dataset']; $reportPath=$history.'/'.$p['report'];
            $files=[$reportPath=>$p['report_sha256']];
            foreach($p['files'] as $path=>$hash)$files[$dir.'/'.$path]=$hash;
            foreach($files as $path=>$hash)self::verify($path,$hash);
            $allFiles+=$files;
            $bytes=file_get_contents($reportPath); $offset=strpos($bytes,'{');
            if($offset===false)throw new RuntimeException('No report JSON');
            $report=json_decode(substr($bytes,$offset),true,512,JSON_THROW_ON_ERROR);
            $ds=json_decode(file_get_contents($dir.'/dataset.json'),true,512,JSON_THROW_ON_ERROR);
            if($report['start']!==$p['start']||$report['end']!==$p['end']||$report['dataset_hash']!==$p['files']['dataset.json']
                ||$report['universe_hash']!==$p['files']['universe.json'])throw new RuntimeException('Report identity mismatch');
            $records=[]; $seen=[];
            foreach($report['symbols'] as $s) {
                $events=array_filter($s['events'],fn($e)=>isset($e['trades']['rr_limit']));
                if(!$events)continue;
                $relative='bars/'.$s['symbol'].'.json';
                if(($p['files'][$relative]??null)!==$s['bars_sha256'])throw new RuntimeException('Unpinned symbol');
                $data=json_decode(file_get_contents($dir.'/'.$relative),true,512,JSON_THROW_ON_ERROR);
                if($data['symbol']!==$s['symbol'])throw new RuntimeException('Symbol mismatch');
                $bars=$data['rows'];
                foreach($bars as &$bar)$bar['available_at']=CandleClock::closeTime($bar,$s['symbol']); unset($bar);
                usort($bars,fn($a,$b)=>$a['available_at']<=>$b['available_at']);
                foreach($events as $e) {
                    if(isset($seen[$e['id']]))throw new RuntimeException('Duplicate signal');
                    $seen[$e['id']]=true;
                    $past=array_values(array_filter($bars,fn($b)=>$b['available_at']<=$e['session']));
                    if(hash('sha256',PaperRrAudit::encode($past))!==$e['input_hash'])throw new RuntimeException('Signal input mismatch '.$e['id']);
                    $future=PaperPatternReplay::future($bars,$s['symbol'],$e['session'],(int)$ds['as_of']['close_ts']);
                    $plan=$e['rr_candidate'];
                    $original=PaperPatternReplay::trade($plan,$future);
                    if($original!=$e['trades']['rr_limit'])throw new RuntimeException('Original execution mismatch '.$e['id']);
                    foreach(['stop','target','signal_at','order_valid_bars'] as $field)
                        if(($plan[$field]??null)!=($e['raw'][$field]??null))throw new RuntimeException('Unequal shared plan '.$field);
                    if($plan['order_valid_bars']!==3||$plan['signal_at']!==$e['session'])throw new RuntimeException('Plan timing mismatch');
                    $plan['protection_mode']='half_risk_v1';
                    $b=PaperPatternReplay::trade($plan,$future); $entryB=$plan['entry'];
                    $plan['entry']=$e['raw']['entry']; $plan['ready']=true;
                    $a=PaperPatternReplay::trade($plan,$future);
                    $records[]=['id'=>$e['id'],'symbol'=>$s['symbol'],'date'=>$e['date'],'pattern'=>$e['pattern'],
                        'entry_A'=>$plan['entry'],'entry_B'=>$entryB,'stop'=>$plan['stop'],'target'=>$plan['target'],'A'=>$a,'B'=>$b];
                }
            }
            if(count($records)!==$p['expected_signals'])throw new RuntimeException('Cohort count mismatch');
            $groups=[];
            foreach(array_unique(array_column($records,'pattern')) as $pattern)
                $groups[$pattern]=self::summarize(array_values(array_filter($records,fn($r)=>$r['pattern']===$pattern)));
            $result['periods'][]=['dataset'=>$p['dataset'],'start'=>$p['start'],'end'=>$p['end'],'original_reproduced'=>count($records),
                'report_prefix_bytes'=>$offset,'summary'=>self::summarize($records),'patterns'=>$groups,'observations'=>$records];
        }
        foreach($allFiles as $path=>$hash)self::verify($path,$hash);
        $result['inputs_unchanged']=true;
        foreach(['bin/paired_rr_entry.php','bin/paper/PatternReplay.php','src/TradeSimulator.php','src/CandleClock.php','bin/paper/RrAudit.php'] as $path)
            $result['code_lf_sha256'][$path]=PaperStrategyVersion::fileHash(dirname(__DIR__).'/'.$path);
        return $result;
    }
}
if(realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) {
    $options=getopt('',['history-dir:']);
    if(empty($options['history-dir']))throw new InvalidArgumentException('Required --history-dir');
    echo json_encode(PairedRrEntry::run(rtrim($options['history-dir'],'/\\'),__DIR__.'/../docs/paired-rr-entry/inputs.json'),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n";
}
