<?php
declare(strict_types=1);
namespace ChartEntryLab;

/** Only the peer breadth flag gates the shadow results. No orders or new fills. */
final class LeaderIndustry
{
    public static function measure(array $rows, array $groups, array $prices, array $indices): array
    {
        $members = $stats = [];
        foreach ($groups as $id => $group) {
            $pool = [];
            $missing = 0;
            foreach ($group['codes'] as $code) {
                $members[$code][] = $id;
                // Explicit zero turnover is not a missing response.
                if (!array_key_exists($code, $prices)) $missing++;
                elseif ($prices[$code] !== null) $pool[$code] = $prices[$code];
            }
            $stats[$id] = [
                'name'=>$group['name'], 'n'=>count($pool), 'missing'=>$missing,
                'up'=>count(array_filter($pool, static fn($p)=>$p['change']>0)),
                'pool'=>$pool
            ];
        }
        $eligible = LeaderPaper::screen($rows);
        $out = [];
        foreach ($rows as $symbol=>$r) {
            [$code,$market] = explode('.', $symbol);
            $p = $prices[$code] ?? null;
            if (($p['market']??null) !== $market) $p = null;
            $change = $p['change']??null;
            $index = $indices[$market]??null;
            $excess = $index!==null && $change!==null ? $change-$index : null;
            $ids = $members[$code]??[];
            $g = count($ids)===1 ? $stats[$ids[0]] : null;
            $v = [
                'name'=>$r['name'], 'anchor'=>$r['date'], 'eligible'=>isset($eligible[$symbol]),
                'group'=>$g['name']??null, 'n'=>$g['n']??null, 'missing'=>$g['missing']??null,
                'change'=>$change, 'index'=>$index, 'excess'=>$excess,
                'defense'=>$excess!==null && $index<0 ? $excess>0 : null,
                'up'=>null, 'peers'=>null, 'pass'=>null, 'amountRank'=>null, 'gainRank'=>null,
                'issue'=>null
            ];
            if (!$g) $v['issue']=$ids?'업종 중복':'업종 미확인';
            elseif (!$p) $v['issue']='종목 시세 미확인';
            elseif ($g['missing']) $v['issue']='업종 시세 누락 '.$g['missing'].'건';
            elseif ($g['n']<6) $v['issue']='동료 5개 미만';
            else {
                $v['up']=$g['up']-(int)($change>0);
                $v['peers']=$g['n']-1;
                $v['pass']=$v['up']*2>$v['peers'];
                $v['amountRank']=$p['amount']===null ? null : 1;
                $v['gainRank']=1;
                foreach ($g['pool'] as $peer) {
                    if ($v['amountRank']!==null) {
                        if ($peer['amount']===null && $peer['maxAmount']>=$p['amount']) $v['amountRank']=null;
                        elseif ($peer['amount']>$p['amount']) $v['amountRank']++;
                    }
                    if ($peer['change']>$change) $v['gainRank']++;
                }
            }
            $out[$symbol]=$v;
        }
        return $out;
    }

    /** Resolve the saved pre-entry observation exactly once per entry date. */
    public static function compare(array $book, callable $prior): array
    {
        $out=['done'=>0,'accepted'=>0,'pending'=>0,'unknown'=>0,'unclassified'=>0,
            'reconstructed'=>0,'trades'=>[],'metrics'=>[]];
        $bases=$sums=[];
        foreach ($book as $id=>$trade) {
            if (!empty($trade['reconstructed'])) {
                $out['reconstructed']++;
                continue;
            }
            $day=$trade['day'];
            if (!array_key_exists($day,$bases)) $bases[$day]=$prior($day);
            $base=$bases[$day];
            $row=$base['rows'][$trade['symbol']]??null;
            $valid=$row && $row['eligible'] && $row['anchor']===$trade['anchor']
                && $base['day']<$day && $base['recorded']<strtotime($day.' 09:00:00 +0900');
            $pass=$valid ? $row['pass'] : null;
            $out['trades'][$id]=['day'=>$day,'name'=>$trade['name'],'symbol'=>$trade['symbol'],
                'prior'=>$valid?$base['day']:null,'state'=>$trade['state'],'pass'=>$pass,
                'up'=>$valid?$row['up']:null,'peers'=>$valid?$row['peers']:null,
                'group'=>$valid?$row['group']:null,'n'=>$valid?$row['n']:null,
                'amountRank'=>$valid?$row['amountRank']:null,'gainRank'=>$valid?$row['gainRank']:null,
                'excess'=>$valid?$row['excess']:null];
            if ($pass===null) {
                $out['unclassified']++;
                continue;
            }
            if ($trade['state']!=='done') {
                $out[$trade['state']==='pending'?'pending':'unknown']++;
                continue;
            }
            $out['done']++;
            if ($pass) $out['accepted']++;
            foreach (['active','hold'] as $side) {
                $net=$trade[$side]['net'];
                $out['trades'][$id][$side]=$net;
                $sums[$side]['base'][]=$net;
                if ($pass) $sums[$side]['filtered'][]=$net;
            }
        }
        foreach (['active','hold'] as $side) {
            $base=array_sum($sums[$side]['base']??[]);
            $filtered=array_sum($sums[$side]['filtered']??[]);
            $n=$out['done'];
            $out['metrics'][$side]=[
                'base'=>$n?$base/$n:null, 'filtered'=>$n?$filtered/$n:null,
                'delta'=>$n?($filtered-$base)/$n:null,
                'entered'=>$out['accepted']?$filtered/$out['accepted']:null
            ];
        }
        return $out;
    }
}
