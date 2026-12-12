<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2).'/bin/bootstrap.php';
use ChartEntryLab\{AccountPlaybook,CandleClock,FeatureEngine,PaperQuality,TradeSimulator};

/** Offline research. The CLI only writes JSON lines to stdout. */
final class NoramuAbcd
{
    public static function signals(array $f, array $d, array $bar, ?array $prev): array
    {
        if ($d['blocked']) return [];
        $out = $d['action'] === 'add_on_pullback' ? ['A'] : [];
        $zone = $d['entry_zone'];
        $close = $bar['close'];
        if (!$zone || !$f['higher_low'] || $close < $zone['low'] || $close > $zone['high']) return $out;
        $out[] = 'B';
        if ($prev && $close > $bar['open'] && $close > $prev['close']) $out[] = 'C';
        $s = $f['level_support'];
        if (is_numeric($s) && $f['level_support_touches'] >= 3 && $bar['low'] <= $s && $s <= $close) $out[] = 'D';
        return $out;
    }

    public static function trade(array $plan, int $i, array $times, array $valid): array
    {
        $bars = $marks = [];
        $gap = false;
        for ($j = $i+1; $j <= $i+22 && isset($times[$j]); $j++) {
            $b = $valid[$times[$j]] ?? null;
            if (!$b || $b['volume'] <= 0) {
                $gap = true;
                break;
            }
            $bars[] = $b;
            $marks[] = $b['close'];
        }
        $t = (new TradeSimulator())->simulate($plan, $bars, 20);
        $fill = $t['filled'] ? array_search($t['entry_at'], $times, true) : null;
        $end = match ($t['status']) {
            'closed' => array_search($t['exit_at'], $times, true),
            'invalid_levels' => $i,
            'unfilled' => $i+3,
            'cancelled_before_entry' => self::cancelDay($plan, $bars, $i),
            default => count($times)-1,
        };
        return ['end'=>$end, 'fill'=>$fill, 'entry'=>$t['entry_fill'], 'exit'=>$t['exit_fill'],
            'status'=>!$t['complete'] && $t['status'] !== 'invalid_levels' ? ($gap?'gap':'cutoff') : $t['status'],
            'net'=>$t['net_return_pct'], 'reason'=>$t['first_exit'], 'ambiguous'=>$t['ambiguous_bar'],
            'marks'=>array_slice($marks,0,$end-$i)];
    }

    private static function cancelDay(array $plan, array $bars, int $i): int
    {
        foreach (array_slice($bars,0,3) as $n=>$b) {
            if ($b['open'] <= $plan['stop'] || $b['high'] >= $plan['target']) return $i+1+$n;
        }
        throw new LogicException('Missing cancellation');
    }

    private static function load(string $path, ?string $hash=null): array
    {
        $raw = file_get_contents($path);
        if ($hash !== null && hash('sha256',$raw) !== $hash) throw new RuntimeException("Hash mismatch $path");
        return json_decode($raw,true,512,JSON_THROW_ON_ERROR);
    }

    private static function emit(array $row): void
    {
        echo json_encode($row,JSON_THROW_ON_ERROR)."\n";
    }

    public static function run(string $base, string $period): void
    {
        $expected = ['20241008-20251002'=>243, '20251008-20261008'=>244][$period] ?? throw new InvalidArgumentException('period');
        $file = dirname(__DIR__)."/historical-top100-$period/candidates.json";
        $dir = "$base/kr-dated-amount-top100-$period-v2";
        $manifest = "$dir/manifest.json";
        $index = array_column(self::load($manifest)['symbols'],null,'symbol');
        $dates = self::load($file)['dates'];
        ksort($dates);
        if (count($dates) !== $expected) throw new RuntimeException('Incomplete calendar');
        $days = array_keys($dates);
        $times = $from = $members = [];
        foreach ($days as $i=>$day) {
            $dt = new DateTimeImmutable("$day 15:30:00",new DateTimeZone('Asia/Seoul'));
            $times[] = $dt->getTimestamp();
            $from[] = $dt->modify('-2 years')->getTimestamp();
            $rows = $dates[$day]['rows'];
            if (count($rows)!==100 || count(array_unique(array_column($rows,'symbol')))!==100
                || array_column($rows,'rank')!==range(1,100)) throw new RuntimeException("Invalid TOP100 $day");
            foreach ($rows as $r) $members[$r['symbol']][$i] = $r['rank'];
        }
        $stats = ['period'=>$period,'days'=>$days,'candidates'=>hash_file('sha256',$file),
            'manifest'=>hash_file('sha256',$manifest),'missing'=>0,'blocked'=>0,'evaluated'=>0];
        $engine = new FeatureEngine();
        $play = AccountPlaybook::forProfile('account1');
        $n = 0;
        foreach ($members as $sym=>$ranks) {
            if (++$n%150===0) fwrite(STDERR,"$period $n/".count($members)."\n");
            $hash = $index[$sym]['bars_sha256'] ?? null;
            if (!$hash) {
                $stats['missing'] += count($ranks);
                continue;
            }
            $data = self::load("$dir/bars/$sym.json",$hash);
            if ($data['symbol']!==$sym) throw new RuntimeException('Symbol mismatch');
            $raw = $seen = [];
            foreach ($data['rows'] as $b) {
                $ts = CandleClock::closeTime($b,$sym);
                if ($ts < $from[0] || $ts > end($times)) continue;
                $b['available_at'] = $ts;
                $raw[] = $b;
                $seen[$ts] = ($seen[$ts]??0)+1;
            }
            $valid = array_column(CandleClock::completed($raw,$sym,end($times)),null,'available_at');
            foreach ($valid as $ts=>$b) {
                if ($seen[$ts] !== 1 || !is_numeric($b['volume']??null) || $b['volume'] < 0) unset($valid[$ts]);
            }
            $busy = [];
            foreach ($ranks as $i=>$rank) {
                $t = $times[$i];
                $past = array_filter($raw,static fn($b)=>$b['available_at'] >= $from[$i] && $b['available_at'] <= $t);
                $q = PaperQuality::inspect($past,$sym,$t,['sha256'=>$hash,'price_basis'=>$data['price_basis']]);
                if (!$q['can_simulate'] || ($valid[$t]['volume']??0)<=0) {
                    $stats['blocked']++;
                    continue;
                }
                $bars = array_values(array_filter($valid,static fn($b)=>$b['available_at'] >= $from[$i] && $b['available_at'] <= $t));
                if (count($bars)<120) {
                    $stats['blocked']++;
                    continue;
                }
                $stats['evaluated']++;
                $f = $engine->extract($bars);
                $d = $play->decide($f,$sym);
                $prev = $i>0 ? ($valid[$times[$i-1]]??null) : null;
                $groups = self::signals($f,$d,$valid[$t],$prev);
                if (!$groups) continue;
                $plan = ['ready'=>true,'signal_at'=>$t,'order_valid_bars'=>3,'entry'=>$d['entry_zone']['mid'],
                    'stop'=>$d['invalidation'],'target'=>$d['target_hint']['price']??null];
                $trade = null;
                foreach ($groups as $g) {
                    $signal = compact('i','rank','sym','g','plan');
                    if (($busy[$g]??-1) >= $i) {
                        self::emit($signal+['status'=>'overlap']);
                        continue;
                    }
                    $trade ??= self::trade($plan,$i,$times,$valid);
                    $busy[$g] = $trade['end'];
                    self::emit($signal+$trade);
                }
            }
        }
        if ($stats['manifest']!==hash_file('sha256',$manifest) || $stats['candidates']!==hash_file('sha256',$file)) {
            throw new RuntimeException('Input changed');
        }
        self::emit($stats);
    }
}

if (PHP_SAPI==='cli' && realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) {
    NoramuAbcd::run($argv[1],$argv[2]);
}
