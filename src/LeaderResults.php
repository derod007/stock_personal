<?php
declare(strict_types=1);

namespace ChartEntryLab;

/** Signals are identified by symbol and anchor date, never by today's rank. */
final class LeaderResults
{
    public const BANDS = [100=>'핵심 주도주',300=>'확장 주도주',500=>'추가 관찰'];
    public const RANGES = [100=>'1~100위',300=>'101~300위',500=>'301~500위'];

    public static function band(int $rank): int
    {
        if ($rank<1 || $rank>500) throw new \InvalidArgumentException('Invalid anchor rank');
        return $rank<=100 ? 100 : ($rank<=300 ? 300 : 500);
    }

    public static function pending(array $book): array
    {
        $symbols = [];
        foreach ($book as $signal) {
            if ($signal['outcome']==='pending' || $signal['breakout']==='pending') $symbols[] = $signal['symbol'];
        }
        return array_values(array_unique($symbols));
    }

    public static function advance(array $book, array $rows, array $bars, array $days, bool $gap=false): array
    {
        $day = end($days);
        foreach ($book as &$s) {
            $symbol = $s['symbol'];
            $bar = $bars[$symbol] ?? null;
            if ($s['breakout']==='pending') {
                $row = $rows[$symbol] ?? null;
                if ($gap || !$bar || !$row) {
                    $s['breakout'] = 'unknown';
                } elseif ($row['date']!==$s['anchor']) {
                    $s['breakout'] = 'replaced';
                } elseif ($bar['close']>$s['high']) {
                    $s['breakout'] = 'hit';
                    $s['hitDay'] = $day;
                } elseif ($row['age']===LeaderWatch::LIFE) {
                    $s['breakout'] = 'expired';
                }
            }
            if ($s['outcome']!=='pending') continue;
            $index = array_search($s['day'],$days,true);
            $n = count($days)-1-$index;
            if ($gap || !$bar || $index===false || $n!==$s['elapsed']+1) {
                $s['outcome'] = 'unknown';
                $s['missingDay'] = $gap && $index!==false ? $days[$index+$s['elapsed']+1] : $day;
                continue;
            }
            if ($n===1) {
                $s['openDay'] = $day;
                $s['open'] = $bar['open'];
            }
            $s['elapsed'] = $n;
            if ($n===5) {
                $s['closeDay'] = $day;
                $s['close'] = $bar['close'];
                $s['change'] = 100*($bar['close']/$s['open']-1);
                $s['outcome'] = 'complete';
            }
        }
        unset($s);

        foreach ($rows as $symbol=>$r) {
            if ($r['status']==='돌파 임박' && $r['age']<LeaderWatch::LIFE) $kind='near';
            elseif ($r['firstClose']===$day) $kind='close';
            else continue;
            $id = $symbol.'|'.$r['date'].'|'.$kind;
            $book[$id] ??= [
                'symbol'=>$symbol,'name'=>$r['name'],'anchor'=>$r['date'],'rank'=>$r['rank'],
                'band'=>self::band($r['rank']),'high'=>$r['high'],'day'=>$day,'kind'=>$kind,
                'outcome'=>'pending','elapsed'=>0,'breakout'=>$kind==='near'?'pending':null,
            ];
        }
        return $book;
    }

    public static function summarize(array $book): array
    {
        $summary = [];
        foreach (self::BANDS as $band=>$label) {
            foreach (['near','close'] as $kind) {
                $group = array_filter($book,static fn($s)=>$s['kind']===$kind && $s['band']===$band);
                $breaks = array_count_values(array_filter(array_column($group,'breakout')));
                $outcomes = array_count_values(array_column($group,'outcome'));
                $changes = array_column(array_filter($group,static fn($s)=>$s['outcome']==='complete'),'change');
                sort($changes,SORT_NUMERIC);
                $n = count($changes);
                $hits = $breaks['hit'] ?? 0;
                $resolved = $hits+($breaks['expired']??0)+($breaks['replaced']??0);
                $summary[$band][$kind] = [
                    'total'=>count($group),'complete'=>$n,'pending'=>$outcomes['pending']??0,
                    'unknown'=>$outcomes['unknown']??0,'hits'=>$hits,'resolved'=>$resolved,
                    'waiting'=>$breaks['pending']??0,'unconfirmed'=>$breaks['unknown']??0,
                    'replaced'=>$breaks['replaced']??0,'positive'=>count(array_filter($changes,static fn($x)=>$x>0)),
                    'mean'=>$n ? array_sum($changes)/$n : null,
                    'median'=>$n ? ($changes[intdiv($n-1,2)]+$changes[intdiv($n,2)])/2 : null,
                ];
            }
        }
        return $summary;
    }
}
