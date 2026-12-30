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
        $bars=self::session($raw,$daily,$day);
        return $bars && end($bars)[3]==$daily['close'] ? $bars : [];
    }

    // This intermediate check alone must never authorize a fill or an exit.
    private static function session(array $raw, array $daily, string $day): array
    {
        $bars=self::minutes($raw,$day);
        if (!$bars || reset($bars)[0]!=$daily['open'] || max(array_column($bars,1))!=$daily['high']
            || min(array_column($bars,2))!=$daily['low']) return [];
        return $bars;
    }

    private static function minutes(array $raw,string $day): array
    {
        $start = $raw[0][0] ?? 0;
        $shift = in_array($day,['2025-11-13','2026-11-19'],true)?60:0;
        if (!array_is_list($raw) || ($start !== 541+$shift && !($start === 601 && preg_match('/-01-0[1-7]$/D',$day)))
            || count($raw) !== 931 + $shift - $start) return [];
        $bars = [];
        foreach ($raw as $i=>$row) {
            if (!is_array($row) || !array_is_list($row) || count($row)!==6 || $row[0]!==$start+$i) return [];
            [$t,$o,$h,$l,$c,$v] = $row;
            if (!is_int($v)) return [];
            if ($v===0) continue;
            if (!is_numeric($o) || !is_numeric($h) || !is_numeric($l) || !is_numeric($c)) return [];
            if ($v<0 || $l<=0 || $l>min($o,$c) || $h<max($o,$c)) return [];
            $bars[$t] = [$o,$h,$l,$c];
        }
        return $bars;
    }

    public static function entry(array $bars, float $level): ?int
    {
        return self::decision($bars,$level)['entry']??null;
    }

    private static function decision(array $bars, float $level): array
    {
        $limit=($bars && array_key_last($bars)>930)?980:920;
        foreach ($bars as $t=>$bar) {
            if ($t>$limit) break; // no opening a trade at the closing auction
            if ($bar[1]<=$level) continue;
            for ($i=$t;$i<$t+15;$i++) {
                if (!isset($bars[$i]) || $bars[$i][3]<=$level) {
                    return ['first'=>$t,'failed'=>$i,'close'=>$bars[$i][3]??null,'level'=>$level];
                }
            }
            foreach ($bars as $next=>$_) {
                if ($next>$limit) break;
                if ($next>=$t+15) return ['entry'=>$next];
            }
            break;
        }
        return [];
    }

    // A missing closing print cannot undo an earlier observed failed close.
    // No inference from a gap, a possible entry or any open position.
    private static function earlyRejection(array $raw,array $daily,string $day,float $level): array
    {
        $bars=self::session($raw,$daily,$day);
        if (!$bars) return [];
        $end=end($raw)[0];
        if (array_key_last($bars)!==$end-10 || end($bars)[3]==$daily['close']
            || $daily['close']<$daily['low'] || $daily['close']>$daily['high']) return [];
        $decision=self::decision($bars,$level);
        if (!isset($decision['close']) || $decision['failed']>=$end-10) return [];
        return $decision+['last'=>array_key_last($bars),'lastClose'=>end($bars)[3],
            'dailyClose'=>$daily['close'],'end'=>$end];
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

    // Both feeds must independently reject on a traded close at the same time.
    // Missing minutes never establish a rejection, entry, or exit here.
    private static function corroborate(array $raw,array $daily,string $day,float $level,callable $regular): array
    {
        $bars=self::minutes($raw,$day);
        if (!$bars) return [];
        $a=self::decision($bars,$level);
        if (!isset($a['close'])) return [];
        $rows=$regular();
        $second=LeaderRegularMinutes::bars($rows,$day,$daily,$raw[0][0]);
        if (!$second) return [];
        $b=self::decision($second,$level);
        if (!isset($b['close']) || $a['first']!==$b['first'] || $a['failed']!==$b['failed']) return [];
        return $b+['evidence'=>'naver_krx_rejection','tossClose'=>$a['close'],
            'regularHash'=>hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR))];
    }

    public static function build(string $day, array $previous, array $daily, array $book,
                                 bool $gap, callable $fetch, ?callable $regular=null): array
    {
        $eligible=self::screen($previous);
        $need=$issues=$inputs=$new=$rejected=$held=[];
        $cross=0;
        foreach ($eligible as $sym=>$r) {
            if (!isset($daily[$sym])) $issues[$sym]='당일 일봉 없음';
            elseif ($daily[$sym]['high']>$r['high']) {
                $need[$sym]=true;
                $cross++;
            }
        }
        foreach ($book as $t) {
            if ($t['state']==='pending') $held[$t['symbol']]=true;
            if (!$gap && $t['state']==='pending' && !$t['active'] && isset($daily[$t['symbol']])) {
                $need[$t['symbol']]=true;
            }
        }
        $response=$need ? $fetch(array_keys($need)) : ['status'=>'idle','bars'=>[]];
        $verified=[];
        foreach ($need as $sym=>$_) {
            $raw=$response['bars'][$sym]??[];
            $verified[$sym]=self::verify($raw,$daily[$sym],$day);
            if (!$verified[$sym] && !isset($held[$sym]) && isset($eligible[$sym])) {
                $no=self::earlyRejection($raw,$daily[$sym],$day,$eligible[$sym]['high']);
                if (!$no && $raw && $regular) {
                    $no=self::corroborate($raw,$daily[$sym],$day,$eligible[$sym]['high'],
                        fn()=>$regular($day,$sym));
                }
                if ($no) {
                    $rejected[$sym]=$no+['name'=>$eligible[$sym]['name']];
                    $inputs[$sym]=hash('sha256',json_encode($raw,JSON_THROW_ON_ERROR));
                    continue;
                }
            }
            $inputs[$sym]=$verified[$sym]?hash('sha256',json_encode($raw,JSON_THROW_ON_ERROR)):null;
            if (!$verified[$sym]) $issues[$sym]=$raw?'분봉·일봉 불일치':'분봉 미수신';
        }
        foreach ($eligible as $sym=>$r) {
            if (empty($verified[$sym])) continue;
            $decision=self::decision($verified[$sym],$r['high']);
            if (isset($decision['failed'])) $rejected[$sym]=$decision+['name'=>$r['name']];
            $t=$decision['entry']??null;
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
            'provider'=>$response['status'],'inputs'=>$inputs,'rejected'=>$rejected,
            'gap'=>$gap,'book'=>$book,'results'=>self::compare($book)];
    }
}
