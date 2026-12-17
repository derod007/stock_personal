<?php
declare(strict_types=1);
namespace ChartEntryLab;

/** One entry, two exits. Never use today's refreshed anchor to screen today's trades. */
final class LeaderPaper
{
    public static function screen(array $previous): array
    {
        return array_filter($previous, static fn($r) =>
            $r['age'] < LeaderWatch::LIFE && $r['first'] === null &&
            $r['close'] >= $r['ma'] && $r['close'] <= 1.05 * $r['ma']);
    }

    // Keys are minute END times, in Seoul minutes since midnight. Empty minutes
    // have to be present in the feed, but cannot establish a hold or a fill.
    public static function verify(array $raw, array $daily, string $day): array
    {
        $start = $raw[0][0] ?? 0;
        $shift = in_array($day,['2025-11-13','2026-11-19'],true)?60:0;
        if (($start !== 541+$shift && !($start === 601 && preg_match('/-01-0[1-7]$/D',$day)))
            || count($raw) !== 931 + $shift - $start) return [];
        $bars = [];
        foreach ($raw as $i=>$row) {
            if (count($row)!==6 || $row[0]!==$start+$i) return [];
            [$t,$o,$h,$l,$c,$v] = $row;
            if ($v===0) continue;
            if ($v<0 || $l<=0 || $l>min($o,$c) || $h<max($o,$c)) return [];
            $bars[$t] = [$o,$h,$l,$c];
        }
        if (!$bars || reset($bars)[0]!=$daily['open'] || max(array_column($bars,1))!=$daily['high']
            || min(array_column($bars,2))!=$daily['low'] || end($bars)[3]!=$daily['close']) return [];
        return $bars;
    }

    public static function entry(array $bars, float $level): ?int
    {
        $limit=($bars && array_key_last($bars)>930)?980:920;
        foreach ($bars as $t=>$bar) {
            if ($t>$limit) break; // no opening a trade at the closing auction
            if ($bar[1]<=$level) continue;
            for ($i=$t;$i<$t+15;$i++) {
                if (!isset($bars[$i]) || $bars[$i][3]<=$level) return null;
            }
            foreach ($bars as $next=>$_) {
                if ($next>$limit) break;
                if ($next>=$t+15) return $next;
            }
            return null;
        }
        return null;
    }

    public static function net(float $entry, float $exit): float
    {
        return 100 * ($exit * .9995 * .999 / ($entry * 1.0005 * 1.001) - 1);
    }

    private static function exitAt(array $trade, string $day, ?int $t, float $px, string $reason): array
    {
        return ['day'=>$day,'minute'=>$t,'price'=>$px,'reason'=>$reason,'net'=>self::net($trade['entry'],$px)];
    }

    private static function advance(array $trade, string $day, array $daily, array $minutes): array
    {
        $opening = $trade['day']===$day;
        if (!$opening) {
            $trade['age']++;
            if (abs($daily['open']/$trade['close']-1)>.302) {
                $trade['state']='unknown';
                $trade['issue']='시가 불연속';
                return $trade;
            }
        }
        $trade['close']=$daily['close'];
        if (!$trade['active']) {
            // On a later session a daily bar can bound the exit, never infer a new entry from it.
            if (!$minutes) {
                $trade['dailyOnly'][]=$day;
                $minutes=[0=>[$daily['open'],$daily['high'],$daily['low'],$daily['close']]];
            }
            $stop=$trade['entry']*95/100;
            $target=$trade['entry']*110/100;
            foreach ($minutes as $t=>[$o,$h,$l]) {
                if ($opening && $t<$trade['minute']) continue;
                if ($o<=$stop) $exit=[$o,'stop'];
                elseif ($o>=$target) $exit=[$target,'target'];
                elseif ($l<=$stop) $exit=[$stop,$h>=$target?'tie':'stop'];
                elseif ($h>=$target) $exit=[$target,'target'];
                else continue;
                $trade['active']=self::exitAt($trade,$day,$t?:null,...$exit);
                break;
            }
        }
        if ($trade['age']===5) {
            $trade['hold']=self::exitAt($trade,$day,null,$daily['close'],'close');
            $trade['active'] ??= $trade['hold'];
            $trade['state']='done';
        }
        return $trade;
    }

    public static function compare(array $book): array
    {
        $forward=array_filter($book,static fn($t)=>empty($t['reconstructed']));
        $done=array_filter($forward,static fn($t)=>$t['state']==='done');
        $out=['done'=>count($done),'pending'=>0,'unknown'=>0,'ties'=>0,'better'=>0,'delta'=>null,
            'reconstructed'=>count($book)-count($forward)];
        foreach ($forward as $t) {
            if ($t['state']!=='done') $out[$t['state']]++;
        }
        foreach (['active','hold'] as $side) {
            $a=array_column(array_column($done,$side),'net');
            sort($a);
            $n=count($a);
            $out[$side]=['positive'=>count(array_filter($a,static fn($v)=>$v>0)),
                'mean'=>$n?array_sum($a)/$n:null,'worst'=>$n?$a[0]:null,
                'median'=>$n?($a[intdiv($n-1,2)]+$a[intdiv($n,2)])/2:null];
        }
        foreach ($done as $t) {
            if ($t['active']['reason']==='tie') $out['ties']++;
            if ($t['active']['net']>$t['hold']['net']) $out['better']++;
        }
        if ($done) $out['delta']=$out['active']['mean']-$out['hold']['mean'];
        return $out;
    }

    public static function build(string $day, array $previous, array $daily, array $book,
                                 bool $gap, callable $fetch): array
    {
        $eligible=self::screen($previous);
        $need=$issues=$inputs=$new=[];
        $cross=0;
        foreach ($eligible as $sym=>$r) {
            if (!isset($daily[$sym])) $issues[$sym]='당일 일봉 없음';
            elseif ($daily[$sym]['high']>$r['high']) {
                $need[$sym]=true;
                $cross++;
            }
        }
        foreach ($book as $t) {
            if (!$gap && $t['state']==='pending' && !$t['active'] && isset($daily[$t['symbol']])) {
                $need[$t['symbol']]=true;
            }
        }
        $response=$need ? $fetch(array_keys($need)) : ['status'=>'idle','bars'=>[]];
        $verified=[];
        foreach ($need as $sym=>$_) {
            $raw=$response['bars'][$sym]??[];
            $verified[$sym]=self::verify($raw,$daily[$sym],$day);
            $inputs[$sym]=$verified[$sym]?hash('sha256',json_encode($raw,JSON_THROW_ON_ERROR)):null;
            if (!$verified[$sym]) $issues[$sym]=$raw?'분봉·일봉 불일치':'분봉 미수신';
        }
        foreach ($eligible as $sym=>$r) {
            if (empty($verified[$sym])) continue;
            $t=self::entry($verified[$sym],$r['high']);
            if ($t===null) continue;
            $id=$sym.'|'.$r['date'];
            if (isset($book[$id])) continue;
            $book[$id]=['name'=>$r['name'],'symbol'=>$sym,'rank'=>$r['rank'],'anchor'=>$r['date'],
                'level'=>$r['high'],'entry'=>$verified[$sym][$t][0],'day'=>$day,'minute'=>$t,
                'age'=>0,'active'=>null,'hold'=>null,'state'=>'pending','dailyOnly'=>[]];
            $new[]=$id;
        }
        foreach ($book as $key=>$trade) {
            if ($trade['state']!=='pending') continue;
            $sym=$trade['symbol'];
            if (($gap && $trade['day']!==$day) || !isset($daily[$sym])) {
                $book[$key]['state']='unknown';
                $book[$key]['issue']=$gap?'비교 마감 공백':'일봉 없음';
                continue;
            }
            $book[$key]=self::advance($trade,$day,$daily[$sym],$verified[$sym]??[]);
        }
        return ['day'=>$day,'eligible'=>count($eligible),'cross'=>$cross,'new'=>$new,'issues'=>$issues,
            'provider'=>$response['status'],'inputs'=>$inputs,'gap'=>$gap,'book'=>$book,'results'=>self::compare($book)];
    }
}
