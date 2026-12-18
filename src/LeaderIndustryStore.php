<?php
declare(strict_types=1);
namespace ChartEntryLab;

use ChartEntryLab\Type1Scan\Store;

final class LeaderIndustryStore
{
    public static function folder(): string
    {
        return dirname(Store::folder()).'/leader-industry-v1';
    }

    private static function load(string $day,string $kind,string $source): ?array
    {
        $path=self::folder().'/'.$day.'.'.$kind.'.json';
        if (!is_file($path)) return null;
        $r=json_decode(file_get_contents($path),true,512,JSON_THROW_ON_ERROR);
        $hash=$r['sha256']??'';
        unset($r['sha256']);
        if (($r['schema']??'')!=='leader-industry-v1' || ($r['day']??'')!==$day
            || ($r['kind']??'')!==$kind || ($r['source']??'')!==$source
            || !hash_equals($hash,hash('sha256',json_encode($r,JSON_THROW_ON_ERROR)))) {
            throw new \RuntimeException('Unmatched industry record');
        }
        return $r;
    }

    private static function save(string $day,string $kind,string $source,array $payload): void
    {
        $path=self::folder().'/'.$day.'.'.$kind.'.json';
        $r=['schema'=>'leader-industry-v1','day'=>$day,'kind'=>$kind,'source'=>$source]+$payload;
        $r['sha256']=hash('sha256',json_encode($r,JSON_THROW_ON_ERROR));
        Store::atomic($path,$r);
    }

    public static function signals(string $day): ?array
    {
        $source=hash_file('sha256',LeaderUniverse::folder().'/'.$day.'.json');
        return self::load($day,'signals',$source);
    }

    public static function comparison(string $day): ?array
    {
        $file=LeaderPaperStore::path(LeaderPaperStore::folder(),$day);
        if (!is_file($file)) return null;
        $pair=self::load($day,'comparison',hash_file('sha256',$file));
        if ($pair && $pair['board']!==hash_file('sha256',LeaderUniverse::folder().'/'.$day.'.json'))
            throw new \RuntimeException('Changed comparison board');
        return $pair;
    }

    private static function compare(string $day,array $days,string $source): array
    {
        $file=LeaderPaperStore::path(LeaderPaperStore::folder(),$day);
        if (!is_file($file)) return ['status'=>'no_paper'];
        $hash=hash_file('sha256',$file);
        $paper=LeaderPaperStore::read($file);
        if ($paper['source']!==$source) throw new \RuntimeException('Unmatched paper close');
        $previous=[];
        for ($i=1;$i<count($days);$i++) $previous[$days[$i]]=$days[$i-1];
        $results=LeaderIndustry::compare($paper['book'],static function($entry) use ($previous) {
            $base=$previous[$entry]??null;
            if (!$base || !is_file(self::folder().'/'.$base.'.signals.json')) return null;
            $path=LeaderPaperStore::path(LeaderPaperStore::folder(),$entry);
            if (!is_file($path)) return null;
            $sim=LeaderPaperStore::read($path);
            // Match the exact TOP500 file used for that entry, not today's list.
            $board=LeaderUniverse::folder().'/'.$base.'.json';
            if (!is_file($board) || hash_file('sha256',$board)!==$sim['base']) return null;
            return self::load($base,'signals',$sim['base']);
        });
        if ($file!==LeaderPaperStore::path(LeaderPaperStore::folder(),$day) || hash_file('sha256',$file)!==$hash)
            throw new \RuntimeException('Paper retry in progress');
        $old=self::folder().'/'.$day.'.comparison.json';
        if (is_file($old)) {
            $existing=json_decode(file_get_contents($old),true,512,JSON_THROW_ON_ERROR);
            $checked=self::load($day,'comparison',$existing['source']);
            if (!$checked['retry'] && $checked['source']!==$hash) throw new \RuntimeException('Changed paper results');
            if ($checked['source']===$hash) return ['status'=>'unchanged','done'=>$checked['done']];
        }
        self::save($day,'comparison',$hash,['board'=>$source,'retry'=>$paper['retry'],'recorded'=>time()]+$results);
        return ['status'=>'saved','done'=>$results['done'],'accepted'=>$results['accepted']];
    }

    public static function update(string $day,array $state,callable $collect,?callable $clock=null): array
    {
        $clock??=static fn()=>time();
        $days=$state['days']??[];
        $file=LeaderUniverse::folder().'/'.$day.'.json';
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$day) || ($state['last_day']??null)!==$day
            || end($days)!==$day || !is_file($file)) return ['status'=>'skipped','reason'=>'no_close'];
        $source=hash_file('sha256',$file);
        $board=LeaderUniverse::read($file);
        if (($state['captures'][$day]['snapshot_sha256']??null)!==$board['scanHash'])
            throw new \RuntimeException('Unmatched TOP500 source');
        $folder=self::folder();
        if (!is_dir($folder) && !mkdir($folder,0770,true) && !is_dir($folder))
            throw new \RuntimeException('Industry storage unavailable');
        $lock=fopen($folder.'/update.lock','c');
        if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) throw new \RuntimeException('Industry capture running');
        try {
            // Yesterday's comparisons must survive a provider outage today.
            try { $comparison=self::compare($day,$days,$source); }
            catch (\Throwable) { $comparison=['status'=>'failed']; }
            $summary=compact('day','comparison');
            $saved=self::load($day,'signals',$source);
            if ($saved) return $summary+['status'=>$comparison['status']==='failed'?'partial':'unchanged']+$saved['counts'];
            $batch=$collect($day,$board['rows']);
            $rows=LeaderIndustry::measure($board['rows'],$batch['groups'],$batch['prices'],$batch['indices']);
            $counts=['tracked'=>count($rows),'known'=>count(array_filter($rows,fn($r)=>$r['pass']!==null)),
                'eligible'=>count(array_filter($rows,fn($r)=>$r['eligible'])),
                'unclassified'=>count(array_filter($rows,fn($r)=>$r['eligible'] && $r['pass']===null)),
                'accepted'=>count(array_filter($rows,fn($r)=>$r['eligible'] && $r['pass'])),
                'groupsMissing'=>count($batch['failed']),'provider'=>$batch['provider']];
            $recorded=$clock();
            if (hash_file('sha256',$file)!==$source) throw new \RuntimeException('Changed industry source');
            if ($rows && !$counts['known']) return $summary+['status'=>'partial','reason'=>'no_groups']+$counts;
            self::save($day,'signals',$source,compact('recorded','counts','rows')+[
                'failed'=>$batch['failed'],'indices'=>$batch['indices'],
                'inputHash'=>hash('sha256',json_encode($batch,JSON_THROW_ON_ERROR))]);
            $partial=$batch['failed'] || count($batch['indices'])!==2 || $comparison['status']==='failed';
            return $summary+['status'=>$partial?'partial':'saved']+$counts;
        } finally {
            flock($lock,LOCK_UN);
            fclose($lock);
        }
    }
}
