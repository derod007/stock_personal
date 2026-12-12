<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2).'/bin/bootstrap.php';

use ChartEntryLab\{CandleClock, SwingIndexTrend, TradeSimulator};

/** Offline only. Inputs are frozen archives. Output contains private observations. */
final class NoramuOversold
{
    private const PERIODS = ['20241008-20251002'=>243, '20251008-20261008'=>244];

    /** Bars must be ordered by exchange session and end at the decision close. */
    public static function setup(array $window): ?array
    {
        if (count($window) !== 21) throw new InvalidArgumentException('Expected 20 sessions plus today');
        $today = array_pop($window);
        $high = max(array_column($window, 'high'));
        $prior = min(array_column($window, 'low'));
        $low = $today['low'];
        $close = $today['close'];
        if ($low >= $prior || $low*100 > $high*80 || $close*100 < $low*105) return null;
        return [
            'high'=>$high, 'prior_low'=>$prior, 'close'=>$close,
            'entry'=>($low+$close)/2, 'stop'=>$low, 'target'=>($high+$low)/2,
            'fall_pct'=>100*($low/$high-1), 'recovery_pct'=>100*($close/$low-1),
            'signal_at'=>$today['available_at'], 'ready'=>true, 'order_valid_bars'=>1,
        ];
    }

    /** Pass exactly T+1..T+5 with null gaps. No skipping or refilling missing bars. */
    public static function trade(array $plan, array $path, bool $wait): array
    {
        if (count($path)!==5) throw new InvalidArgumentException('Expected 5 dates');
        if (!($plan['stop'] < $plan['entry'] && $plan['entry'] < $plan['target'])) {
            return ['status'=>'invalid_levels'];
        }
        if ($path[0] === null) return ['status'=>'gap'];
        if ($wait) {
            $first = array_shift($path);
            if ($first['low'] <= $plan['stop']) return ['status'=>'lost_low'];
            if ($first['high'] >= $plan['target']) return ['status'=>'early_target'];
            $plan['signal_at'] = $first['available_at'];
        }
        $bars = [];
        foreach ($path as $bar) {
            if ($bar === null) break;
            $bars[] = $bar;
        }
        $trade = (new TradeSimulator())->simulate($plan, $bars, count($path));
        if (!$trade['complete']) $trade['status'] = 'gap';
        return array_intersect_key($trade, array_flip([
            'status','filled','entry_fill','exit_fill','entry_at','exit_at',
            'net_return_pct','first_exit','ambiguous_bar','bars',
        ]));
    }

    public static function classify(int $i, int $last, int $until): string
    {
        if ($i <= $until) return 'overlap';
        return $i + 5 > $last ? 'cutoff' : 'signal';
    }

    private static function read(string $path, ?string $hash=null): array
    {
        $raw = file_get_contents($path);
        if ($raw === false) throw new RuntimeException("Missing $path");
        if ($hash !== null) SwingIndexTrend::requireMatch(hash('sha256',$raw),$hash,$path);
        return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    }

    private static function indices(string $root): array
    {
        $rel = 'index-daily-20240901-20261008';
        $series = self::read("$root/docs/$rel/series.json");
        $markets = [];
        foreach ($series['markets'] as $market=>$meta) {
            $dir = "$root/data/raw/research/$rel/raw/".$meta['api_id'];
            SwingIndexTrend::requireMatch(SwingIndexTrend::sealDirectory($dir),$meta['raw_seal_sha256'],$market);
            $days = [];
            foreach (glob("$dir/*.json") as $file) {
                $key = basename($file,'.json');
                $day = substr($key,0,4).'-'.substr($key,4,2).'-'.substr($key,6);
                $rows = self::read($file)['OutBlock_1'];
                if (!$rows) continue;
                $matches = array_values(array_filter($rows,fn($r)=>$r['IDX_NM']===$meta['index_name']));
                if (count($matches)!==1 || $matches[0]['BAS_DD']!==$key) {
                    throw new RuntimeException("Wrong index row $file");
                }
                $o = $matches[0]['OPNPRC_IDX'];
                $c = $matches[0]['CLSPRC_IDX'];
                if (!is_numeric($o) || !is_numeric($c) || $o<=0 || $c<=0) throw new RuntimeException("Index price $file");
                $days[$day] = [(float)$o,(float)$c];
            }
            ksort($days);
            $markets[$market] = $days;
        }
        if (array_keys($markets['KOSPI'])!==array_keys($markets['KOSDAQ'])) throw new RuntimeException('Index calendars differ');
        return $markets;
    }

    private static function prices(array $raw, string $sym): array
    {
        $seen = $daily = [];
        foreach ($raw as $bar) {
            $t = CandleClock::closeTime($bar,$sym);
            $day = (new DateTimeImmutable('@'.$t))->setTimezone(new DateTimeZone('Asia/Seoul'))->format('Y-m-d');
            if (isset($seen[$day])) {
                unset($daily[$day]);
                continue;
            }
            $seen[$day] = true;
            if (!is_numeric($bar['volume']??null) || $bar['volume']<=0) continue;
            $completed = CandleClock::completed([$bar],$sym,$t);
            if ($completed) $daily[$day] = $completed[0];
        }
        return $daily;
    }

    public static function run(string $base, string $period): array
    {
        $expected = self::PERIODS[$period] ?? throw new InvalidArgumentException('Unknown period');
        $root = dirname(__DIR__,2);
        $path = "$root/docs/historical-top100-$period/candidates.json";
        $dir = "$base/kr-dated-amount-top100-$period-v2";
        $manifest = "$dir/manifest.json";
        $inputs = ['candidates'=>hash_file('sha256',$path), 'manifest'=>hash_file('sha256',$manifest)];
        $files = array_column(self::read($manifest,$inputs['manifest'])['symbols'],null,'symbol');
        $dates = self::read($path,$inputs['candidates'])['dates'];
        ksort($dates);
        $indices = self::indices($root);
        $calendar = array_keys($indices['KOSPI']);
        $days = array_keys($dates);
        $offset = array_search($days[0],$calendar,true);
        if ($offset<20 || count($days)!==$expected || array_slice($calendar,$offset,$expected)!==$days) {
            throw new RuntimeException('Incomplete calendar');
        }
        $members = [];
        foreach ($days as $i=>$day) {
            $rows = $dates[$day]['rows'];
            if (count(array_unique(array_column($rows,'symbol')))!==100 || array_column($rows,'rank')!==range(1,100)) {
                throw new RuntimeException("Invalid daily TOP100 $day");
            }
            foreach ($rows as $r) {
                $sym = $r['symbol'];
                if (!preg_match('/^[A-Z0-9]{6}\\.K[SQ]$/D',$sym)
                    || $r['market']!==(str_ends_with($sym,'.KS')?'KOSPI':'KOSDAQ')) {
                    throw new RuntimeException("Unexpected market $sym");
                }
                $members[$sym][$i] = $r['rank'];
            }
        }
        $missing = $invalid = 0;
        $observations = [];
        foreach ($members as $sym=>$ranks) {
            $hash = $files[$sym]['bars_sha256']??null;
            if (!$hash) {
                $missing += count($ranks);
                continue;
            }
            $data = self::read("$dir/bars/$sym.json",$hash);
            if ($data['symbol']!==$sym) throw new RuntimeException("Wrong security $sym");
            $price = self::prices($data['rows'],$sym);
            $market = str_ends_with($sym,'.KS')?'KOSPI':'KOSDAQ';
            $until = -1;
            foreach ($ranks as $i=>$rank) {
                $day = $days[$i];
                $window = [];
                for ($j=$offset+$i-20; $j<=$offset+$i; $j++) {
                    $date = $calendar[$j];
                    if (!isset($price[$date])) {
                        $invalid++;
                        continue 2;
                    }
                    $window[] = $price[$date];
                }
                $plan = self::setup($window);
                $kind = $plan ? self::classify($i,$expected-1,$until) : 'other';
                if ($kind==='signal') $until = $i+5;
                $path = array_map(fn($d)=>$price[$d]??null,array_slice($days,$i+1,5));
                $move = $index = null;
                if (count($path)===5) {
                    $index = 100*($indices[$market][$days[$i+5]][1]/$indices[$market][$days[$i+1]][0]-1);
                    if (!in_array(null,$path,true)) $move = 100*($path[4]['close']/$path[0]['open']-1);
                }
                $row = compact('sym','market','rank','day','kind','move','index');
                if ($plan) $row['plan'] = $plan;
                if ($kind==='signal') {
                    $row['next_low'] = $path[0]['low']??null;
                    $row['direct'] = self::trade($plan,$path,false);
                    $row['held'] = self::trade($plan,$path,true);
                }
                $observations[] = $row;
            }
        }
        return compact('period','inputs','days','missing','invalid','observations');
    }
}

if (PHP_SAPI==='cli' && realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) {
    echo json_encode(NoramuOversold::run($argv[1],$argv[2]), JSON_THROW_ON_ERROR);
}
