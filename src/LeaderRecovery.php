<?php
declare(strict_types=1);
namespace ChartEntryLab;

use ChartEntryLab\Type1Scan\{Charts,Store};

/** Replay only the unfinished tail. Never insert a day into an existing book. */
final class LeaderRecovery
{
    public static function run(array $state,LeaderMarket $feed,callable $minutes,bool $includeLatest): array
    {
        $folder=Store::folder();
        $watch=LeaderUniverse::folder();
        $days=$state['days']??[];
        $last=end($days);
        if (!$last) return ['status'=>'skipped','reason'=>'no_close'];
        if ($last!==$state['last_day'] || $last>gmdate('Y-m-d',time()+32400)) {
            throw new \RuntimeException('Unexpected close date');
        }
        foreach ($days as $i=>$date) {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date) || ($i && $date<=$days[$i-1])) {
                throw new \RuntimeException('Invalid recovery calendar');
            }
        }
        $boards=glob($watch.'/????-??-??.json') ?: [];
        if (!$boards) return ['status'=>'skipped','reason'=>'no_baseline'];
        $lastBoard=basename(end($boards),'.json');
        $files=glob(LeaderPaperStore::folder().'/????-??-??.json') ?: [];
        $base=$files?basename(end($files),'.json'):$lastBoard;
        $pos=array_search($base,$days,true);
        if ($pos===false || $base>$lastBoard || !in_array($lastBoard,$days,true)) {
            throw new \RuntimeException('Unmatched recovery baseline');
        }
        if ($files) {
            $paper=LeaderPaperStore::read(end($files));
            $path=$watch.'/'.$base.'.json';
            if (!is_file($path) || $paper['source']!==hash_file('sha256',$path)) {
                throw new \RuntimeException('Changed recovery baseline');
            }
        }
        $out=['status'=>'unchanged','recovered'=>[]];
        $stop=count($days)-($includeLatest?0:1);
        for ($i=$files?$pos+1:$pos;$i<$stop;++$i) {
            $day=$days[$i];
            $slice=$state;
            $slice['days']=array_slice($days,0,$i+1);
            $slice['last_day']=$day;
            Charts::snapshot($folder,$slice,$day);
            $board=LeaderUniverse::save($folder,$slice,$day,$feed);
            if ($board['status']==='skipped') return $board+['recovered'=>$out['recovered']];
            $paper=LeaderPaperStore::update($day,$slice,$minutes);
            $out['recovered'][$day]=compact('board','paper');
            $out['status']='saved';
            // Do not advance past missing minutes, even if the next KRX file is ready.
            if (!is_file(LeaderPaperStore::folder().'/'.$day.'.json')) {
                return ['status'=>'skipped','reason'=>'awaiting_minutes','day'=>$day]+$out;
            }
        }
        return $out;
    }

    /** Independent queue. A slow or unavailable industry feed cannot block the paper book. */
    public static function sectors(array $state,callable $industry): array
    {
        $dir=LeaderIndustryStore::folder();
        $result=[];
        $files=glob($dir.'/????-??-??.signals.json') ?: [];
        $start=$files?substr(basename($files[0]),0,10):$state['last_day'];
        foreach ($state['days'] as $i=>$day) {
            if ($day<$start || !is_file(LeaderPaperStore::folder().'/'.$day.'.json')) continue;
            if (is_file($dir.'/'.$day.'.signals.json') && is_file($dir.'/'.$day.'.comparison.json')
                && LeaderIndustryStore::comparison($day)) continue;
            $slice=$state;
            $slice['days']=array_slice($state['days'],0,$i+1);
            $slice['last_day']=$day;
            try {
                $result[$day]=LeaderIndustryStore::update($day,$slice,$industry);
            } catch (\Throwable $e) {
                $result[$day]=['status'=>'failed','error'=>get_class($e)];
                break;
            }
            if (!is_file($dir.'/'.$day.'.signals.json')) break;
        }
        return $result;
    }
}
