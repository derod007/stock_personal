<?php
declare(strict_types=1);

namespace ChartEntryLab;

use ChartEntryLab\Type1Scan\{Charts,Store};

/** TOP500 observations are published as a single immutable file per close. */
final class LeaderUniverse
{
    public static function folder(): string
    {
        return dirname(Store::folder()).'/leader-watch-v2';
    }

    public static function read(string $file): array
    {
        $report = json_decode(file_get_contents($file),true,512,JSON_THROW_ON_ERROR);
        $digest = $report['sha256'] ?? '';
        unset($report['sha256']);
        if (($report['schema']??null)!==2 || ($report['day']??'').'.json'!==basename($file)
            || !hash_equals($digest,hash('sha256',json_encode($report,JSON_THROW_ON_ERROR)))
            || !is_array($report['book']??null) || !is_array($report['rows']??null)
            || count($report['market']['leaders']??[])!==LeaderMarket::LIMIT) {
            throw new \RuntimeException('Invalid TOP500 report');
        }
        return $report;
    }

    public static function build(array $days, callable $market, ?array $previous): array
    {
        $days = array_slice($days,-(21+LeaderWatch::LIFE));
        if (count($days)!==36 || count(array_unique($days))!==36) throw new \RuntimeException('Short calendar');
        $today = end($days);
        $bars = $anchors = $issues = $rows = $sources = [];
        $book = $previous['book'] ?? [];
        foreach ($days as $i=>$day) {
            if ($i>0 && $day<=$days[$i-1]) throw new \RuntimeException('Unordered calendar');
            $extra = $day===$today ? array_merge(array_keys($anchors),LeaderResults::pending($book)) : [];
            $data = $market($day,$extra);
            if (($data['day']??null)!==$day || count($data['leaders']??[])!==LeaderMarket::LIMIT ||
                array_column($data['leaders'],'rank')!==range(1,LeaderMarket::LIMIT)) {
                throw new \RuntimeException('Invalid TOP500 market '.$day);
            }
            $sources[$day] = $data['source'];
            foreach ($data['bars'] as $symbol=>$bar) $bars[$symbol][$day] = $bar;
            if ($i<20) continue;
            $calendar = array_slice($days,0,$i+1);
            foreach ($data['leaders'] as $symbol=>$entry) {
                try {
                    $result = LeaderWatch::measure($bars[$symbol]??[],$calendar);
                    if ($result['qualified']) {
                        $anchors[$symbol] = $result + ['date'=>$day,'rank'=>$entry['rank'],'name'=>$entry['name'],
                            'symbol'=>$symbol,'source'=>$data['source']];
                    }
                } catch (\UnexpectedValueException $e) {
                    $issues[] = [$day,$symbol,$entry['name'],$e->getMessage()];
                }
            }
        }
        foreach ($anchors as $symbol=>$base) {
            try {
                $rows[$symbol] = LeaderWatch::assess($base,$bars[$symbol],$days) + [
                    'todayRank'=>$data['leaders'][$symbol]['rank']??null,
                    'closeSource'=>$data['source']==='KRX'?'KRX':'naver_daily',
                    'band'=>LeaderResults::band($base['rank']),
                ];
            } catch (\UnexpectedValueException $e) {
                $issues[] = [$today,$symbol,$base['name'],$e->getMessage()];
            }
        }
        $gap = $previous && $previous['day']!==$days[count($days)-2];
        $book = LeaderResults::advance($book,$rows,$data['bars'],$days,$gap);
        return [
            'schema'=>2,'day'=>$today,'firstDay'=>$previous['firstDay']??$today,'sources'=>$sources,
            'market'=>$data,'rows'=>$rows,'issues'=>$issues,'anchors'=>count($anchors),
            'corrected'=>[],'missing'=>[],'previousDay'=>$previous['day']??null,'gap'=>(bool)$gap,
            'book'=>$book,'results'=>LeaderResults::summarize($book),
        ];
    }

    public static function save(string $folder, array $state, string $day, LeaderMarket $feed): array
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$day) || ($state['last_day']??null)!==$day ||
            end($state['days'])!==$day) return ['status'=>'skipped','reason'=>'no_close'];
        $dir = dirname($folder).'/leader-watch-v2';
        if (!is_dir($dir) && !mkdir($dir,0770,true) && !is_dir($dir)) throw new \RuntimeException('Cannot open TOP500');
        $lock = fopen($dir.'/update.lock','c');
        if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) throw new \RuntimeException('TOP500 already running');
        try {
            $file = $dir.'/'.$day.'.json';
            if (is_file($file)) {
                self::read($file);
                return ['status'=>'unchanged','day'=>$day,'universe'=>500];
            }
            $files = glob($dir.'/????-??-??.json') ?: [];
            $previous = $files ? self::read(end($files)) : null;
            if ($previous && $previous['day']>=$day) throw new \RuntimeException('Out of order TOP500');
            $scan = Charts::snapshot($folder,$state,$day)['leaders'];
            $audit = [];
            $read = static function(string $d,array $extra) use ($feed,$dir,$day,$scan,&$audit) {
                $path = $dir.'/'.$d.'.json';
                $frozen = is_file($path) ? self::read($path)['market'] : null;
                if ($frozen && $frozen['source']==='KRX') return $frozen;
                $official = $feed->exchange($d);
                if ($frozen) {
                    // Preserve the published universe and all prior decisions. Use
                    // official price history only for the board being built now.
                    if (!$official) throw new \RuntimeException('Official history unavailable '.$d);
                    $audit[$d] = self::compareBars($frozen['bars'],$official['bars']);
                    $official['leaders'] = $frozen['leaders'];
                    return $official;
                }
                if ($official) return $official;
                if ($d!==$day || $day!==gmdate('Y-m-d',time()+32400)) {
                    throw new \RuntimeException('No historical market '.$d);
                }
                $live = $feed->evening($d,$extra,$scan);
                $live['coverage'] = array_fill_keys(array_merge(array_keys($live['leaders']),$extra),true);
                return $live;
            };
            $report = self::build($state['days'],$read,$previous);
            $report['krxPriceAudit'] = $audit;
            $report['recorded'] = time();
            $report['scanHash'] = $state['captures'][$day]['snapshot_sha256'];
            $report['sha256'] = hash('sha256',json_encode($report,JSON_THROW_ON_ERROR));
            Store::atomic($file,$report);
            return ['status'=>'saved','day'=>$day,'universe'=>500,'source'=>$report['market']['source'],
                'tracked'=>count($report['rows']),'unresolved'=>$report['anchors']-count($report['rows']),
                'signals'=>count($report['book']),'issues'=>count($report['issues']),
                'priorPriceAudit'=>$audit[$report['previousDay']]??null];
        } finally {
            flock($lock,LOCK_UN);
            fclose($lock);
        }
    }

    public static function compareBars(array $published,array $official): array
    {
        $common = array_intersect_key($published,$official);
        $counts = array_fill_keys(['open','high','low','close','volume'],0);
        foreach ($common as $symbol=>$bar) {
            foreach ($counts as $field=>$_) {
                if ($bar[$field]!=$official[$symbol][$field]) ++$counts[$field];
            }
        }
        return ['compared'=>count($common),'missingOfficial'=>count($published)-count($common),
            'differences'=>$counts];
    }
}
