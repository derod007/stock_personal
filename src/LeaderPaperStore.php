<?php
declare(strict_types=1);
namespace ChartEntryLab;

use ChartEntryLab\Type1Scan\Store;

/** One independent, immutable book per close. Failed requests can be retried on the same date. */
final class LeaderPaperStore
{
    public static function folder(): string
    {
        return dirname(Store::folder()).'/leader-m15-v1';
    }

    public static function read(string $file): array
    {
        $data=json_decode(file_get_contents($file),true,512,JSON_THROW_ON_ERROR);
        $hash=$data['sha256']??'';
        unset($data['sha256']);
        if (($data['schema']??null)!=='leader-m15-v1' || !is_array($data['book']??null)
            || !in_array(basename($file),[$data['day'].'.json',$data['day'].'.retry.json'],true)
            || !hash_equals($hash,hash('sha256',json_encode($data,JSON_THROW_ON_ERROR)))) {
            throw new \RuntimeException('Invalid leader simulation');
        }
        return $data;
    }

    public static function path(string $dir, string $day): string
    {
        $normal=$dir.'/'.$day.'.json';
        return is_file($normal)?$normal:$dir.'/'.$day.'.retry.json';
    }

    private static function summary(array $r,string $status): array
    {
        return ['status'=>$status,'day'=>$r['day'],'provider'=>$r['provider'],'eligible'=>$r['eligible'],
            'cross'=>$r['cross'],'entries'=>count($r['new']),'issues'=>count($r['issues']),
            'closeWarnings'=>count(array_column($r['rejected']??[],'dailyClose')),
            'pending'=>$r['results']['pending'],'done'=>$r['results']['done'],'unknown'=>$r['results']['unknown']];
    }

    public static function update(string $day, array $state, callable $fetch): array
    {
        $days=$state['days']??[];
        $watch=LeaderUniverse::folder();
        if (($state['last_day']??null)!==$day || end($days)!==$day || count($days)<2 ||
            !is_file($watch.'/'.$day.'.json')) return ['status'=>'skipped','reason'=>'no_close'];
        $yesterday=$days[count($days)-2];
        $dir=self::folder();
        if (!is_dir($dir) && !mkdir($dir,0770,true) && !is_dir($dir)) throw new \RuntimeException('Cannot open simulation');
        $lock=fopen($dir.'/update.lock','c');
        if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) throw new \RuntimeException('Simulation running');
        try {
            $today=LeaderUniverse::read($watch.'/'.$day.'.json');
            if (($state['captures'][$day]['snapshot_sha256']??null)!==$today['scanHash']) {
                throw new \RuntimeException('Unmatched simulation close');
            }
            $files=glob($dir.'/????-??-??*.json') ?: [];
            $last=$files?substr(basename(end($files)),0,10):null;
            if ($last>$day) throw new \RuntimeException('Older simulation date');
            $target=$dir.'/'.$day.'.json';
            $retry=$dir.'/'.$day.'.retry.json';
            $prior=is_file($watch.'/'.$yesterday.'.json')?LeaderUniverse::read($watch.'/'.$yesterday.'.json'):null;
            $source=hash_file('sha256',$watch.'/'.$day.'.json');
            $base=$prior?hash_file('sha256',$watch.'/'.$yesterday.'.json'):null;
            $draft=null;
            if ($last===$day) {
                $draft=self::read(self::path($dir,$day));
                if ($draft['source']!==$source || $draft['base']!==$base) throw new \RuntimeException('Changed simulation source');
                if (is_file($target)) return self::summary($draft,'unchanged');
                $last=$draft['previous'];
            }
            $old=$last?self::read(self::path($dir,$last)):null;
            if ($last===$yesterday && $old['source']!==$base) throw new \RuntimeException('Changed previous source');
            $gap=($last && $last!==$yesterday) || !$prior;
            // Pin valid quotes if the provider only returned part of this batch.
            $cache=$draft['cache']??[];
            $get=static function(array $symbols) use ($fetch,$day,&$cache) {
                $missing=array_values(array_diff($symbols,array_keys($cache)));
                $reply=$missing?$fetch($day,$missing):['status'=>'ok','bars'=>[]];
                foreach ($missing as $sym) {
                    $raw=$reply['bars'][$sym]??[];
                    if ($raw) $cache[$sym]=$raw;
                }
                $reply['bars']=$cache+($reply['bars']??[]);
                return $reply;
            };
            $regular=($today['market']['source']??null)==='KRX'?[LeaderRegularMinutes::class,'fetch']:null;
            $r=LeaderPaper::build($day,$prior['rows']??[],$today['market']['bars'],$old['book']??[],(bool)$gap,$get,$regular);
            // A bootstrap board rebuilt during the following session isn't a forward signal.
            $late=$prior && gmdate('Y-m-d H:i',$prior['recorded']+32400)>=$day.' 09:00';
            if ($late) {
                foreach ($r['new'] as $id) $r['book'][$id]['reconstructed']=true;
                $r['results']=LeaderPaper::compare($r['book']);
            }
            $r['lateBase']=$late;
            $again=in_array(null,$r['inputs'],true);
            $r+=['schema'=>'leader-m15-v1','previous'=>$last,'start'=>$old['start']??$day,
                'source'=>$source,'base'=>$base,'recorded'=>time(),'retry'=>$again,
                'unresolvedDays'=>($old['unresolvedDays']??0)+(int)($again || $gap || $r['issues'])];
            // Only pin decided inputs. build() rechecks every cached row on retry.
            if ($again) $r['cache']=array_intersect_key($cache,array_filter($r['inputs']));
            $r['sha256']=hash('sha256',json_encode($r,JSON_THROW_ON_ERROR));
            Store::atomic($again?$retry:$target,$r);
            return self::summary($r,$again||$gap||$r['issues']?'partial':'saved');
        } finally {
            flock($lock,LOCK_UN);
            fclose($lock);
        }
    }
}
