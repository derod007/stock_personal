<?php
declare(strict_types=1);

namespace ChartEntryLab;

use ChartEntryLab\Type1Scan\{Charts, Store};

/** Read frozen TOP100 snapshots one at a time. Keep all new files outside Type1. */
final class LeaderBoard
{
    public static function folder(): string
    {
        return dirname(Store::folder()).'/leader-watch-v1';
    }

    public static function read(string $file): array
    {
        $data = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        if (($data['schema'] ?? null) !== 1 || basename($file) !== ($data['day'] ?? '').'.json'
            || !is_array($data['rows'] ?? null) || !is_array($data['issues'] ?? null)
            || !is_array($data['missing'] ?? null) || !is_array($data['corrected'] ?? null)
            || !is_int($data['anchors'] ?? null) || $data['anchors'] < count($data['rows'])) {
            throw new \RuntimeException('Invalid observation file');
        }
        foreach ($data['rows'] as $symbol=>$row) {
            if (($row['symbol'] ?? null) !== $symbol || !isset($row['status'], $row['high'], $row['age'])
                || empty($row['closes']) || !is_array($row['closes']) || count($row['closes']) !== $row['age']+1) {
                throw new \RuntimeException('Invalid observation row');
            }
        }
        return $data;
    }

    public static function build(array $days, callable $snapshot, callable $fetch): array
    {
        $today = end($days);
        $bases = $extra = $current = $ranks = $issues = $fixed = $missing = [];
        $lookup = static function (string $sym) use (&$extra,$fetch): array {
            if (!isset($extra[$sym])) {
                $extra[$sym] = [];
                $extra[$sym] = $fetch($sym);
            }
            return $extra[$sym];
        };
        foreach (array_slice($days, -LeaderWatch::LIFE-1) as $date) {
            $snap = $snapshot($date);
            if ($snap === null) {
                if ($date === $today) throw new \RuntimeException('Missing latest scan');
                $missing[] = $date;
                continue;
            }
            $calendar = $snap['days'];
            if ($snap['day'] !== $date || end($calendar) !== $date || count($snap['leaders']) !== 100) {
                throw new \RuntimeException('Inconsistent daily scan');
            }
            $seen = [];
            foreach ($snap['leaders'] as $leader) {
                $sym = LeaderWatch::symbol($leader,$date);
                if (isset($seen[$sym])) throw new \RuntimeException('Duplicate leader');
                $seen[$sym] = true;
                $name = $leader['name'];
                $corrected = $sym !== $leader['yahoo'];
                if ($date === $today) $ranks[$sym] = $leader['rank'];
                if ($corrected) $fixed[$sym] ??= ['name'=>$name,'old'=>$leader['yahoo'],'days'=>[]];
                try {
                    // A legacy ticker may refer to another company. Never reuse its bars.
                    $raw = $corrected ? $lookup($sym) : ($snap['prices'][$sym] ?? []);
                    $bars = LeaderWatch::candles(array_slice($raw,-60),$sym,$snap['as_of']);
                    // The account's Naver patch deliberately skips alphanumeric tickers.
                    $supplemented = !$corrected && !isset($bars[$date]) && !ctype_digit(substr($sym,0,6));
                    if ($supplemented) {
                        $raw = $lookup($sym);
                        $bars = LeaderWatch::candles(array_slice($raw,-60),$sym,$snap['as_of']);
                    }
                    if (!$raw) throw new \UnexpectedValueException('일봉 없음');
                    if ($corrected && isset($bars[$date])) {
                        $fixed[$sym]['days'][$date] = ['close'=>$bars[$date]['close'],'rank'=>$leader['rank'],
                            'source'=>$bars[$date]['ohlcv_source'] ?? 'yahoo_daily'];
                    }
                    if ($date === $today) $current[$sym] = $bars;
                    $anchor = LeaderWatch::measure($bars,$calendar);
                    if ($corrected) $fixed[$sym]['days'][$date] += $anchor;
                    if ($anchor['qualified']) $bases[$sym] = $anchor + ['symbol'=>$sym,'name'=>$name,
                        'date'=>$date,'rank'=>$leader['rank'],'corrected'=>$corrected,'supplemented'=>$supplemented];
                } catch (\Throwable $e) {
                    $issues[] = [$date,$sym,$name,$e instanceof \UnexpectedValueException ? $e->getMessage() : '일봉 확인 실패'];
                }
            }
            if ($date === $today) {
                $asOf = $snap['as_of'];
                foreach ($bases as $sym=>$base) {
                    if (!isset($current[$sym]) && !empty($snap['prices'][$sym]) && !isset($fixed[$sym])) {
                        try {
                            $current[$sym] = LeaderWatch::candles(array_slice($snap['prices'][$sym],-60),$sym,$asOf);
                        } catch (\Throwable) {
                            $current[$sym] = [];
                        }
                    }
                }
            }
            unset($snap);
        }
        $rows = [];
        foreach ($bases as $sym=>$base) {
            try {
                $bars = $current[$sym] ?? null;
                $from = $base['supplemented'] ? '기준봉 별도 조회' : '마감 저장본';
                if ($bars === null) {
                    $bars = LeaderWatch::candles($lookup($sym),$sym,$asOf);
                    $from = '별도 조회';
                }
                if (!isset($bars[$today]) && !ctype_digit(substr($sym,0,6))) {
                    $bars = LeaderWatch::candles($lookup($sym),$sym,$asOf);
                    $from = '별도 조회';
                }
                $rows[$sym] = LeaderWatch::assess($base,$bars,$days) + [
                    'closeSource'=>$bars[$today]['ohlcv_source'] ?? 'yahoo_daily',
                    'todayRank'=>$ranks[$sym] ?? null,'source'=>$base['corrected'] ? '코드 정정 후 재조회' : $from,
                ];
            } catch (\Throwable $e) {
                $issues[] = [$today,$sym,$base['name'],$e instanceof \UnexpectedValueException ? $e->getMessage() : '추적 일봉 확인 실패'];
            }
        }
        return ['schema'=>1,'day'=>$today,'as_of'=>$asOf,'rows'=>$rows,'issues'=>$issues,
            'missing'=>$missing,'corrected'=>$fixed,'anchors'=>count($bases)];
    }

    public static function save(string $folder, array $state, string $day, callable $fetch): array
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$day) || $state['last_day'] !== $day
            || end($state['days']) !== $day) return ['status'=>'skipped','reason'=>'no_close'];
        $dir = dirname($folder).'/leader-watch-v1';
        if (!is_dir($dir) && !mkdir($dir,0770,true) && !is_dir($dir)) throw new \RuntimeException('Cannot open board');
        $lock = fopen($dir.'/update.lock','c');
        if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) throw new \RuntimeException('Already running');
        try {
            $path = $dir.'/'.$day.'.json';
            if (is_file($path)) {
                self::read($path);
                return ['status'=>'unchanged','day'=>$day];
            }
            $hashes = [];
            $read = static function ($date) use ($folder,$state,&$hashes) {
                if (!isset($state['captures'][$date])) return null;
                $data = Charts::snapshot($folder,$state,$date);
                $hashes[$date] = $state['captures'][$date]['snapshot_sha256'];
                return $data;
            };
            $report = self::build($state['days'],$read,$fetch);
            $report['hashes'] = $hashes;
            $report['recorded'] = time();
            Store::atomic($path,$report);
            return ['status'=>'saved','day'=>$day,'tracked'=>count($report['rows']),
                'unresolved'=>$report['anchors']-count($report['rows']),'issues'=>count($report['issues'])];
        } finally {
            flock($lock,LOCK_UN);
            fclose($lock);
        }
    }
}
