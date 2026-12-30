<?php
declare(strict_types=1);
namespace ChartEntryLab;

/** Independent, dated regular-session evidence. No synthetic bars or fills. */
final class LeaderRegularMinutes
{
    public static function fetch(string $day,string $symbol): array
    {
        if (!preg_match('/^([0-9][A-Z0-9]{5})\.K[QS]$/D',$symbol,$m)) return [];
        $date=str_replace('-','',$day);
        $end=self::end($day)===930?'1530':'1630';
        $url='https://api.stock.naver.com/chart/domestic/item/'.$m[1].'/minute?'.
            http_build_query(['startDateTime'=>$date.'0900','endDateTime'=>$date.$end,'timeframe'=>1]);
        $ch=curl_init($url);
        curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_ENCODING=>'',CURLOPT_TIMEOUT=>15,
            CURLOPT_USERAGENT=>'Mozilla/5.0',CURLOPT_REFERER=>'https://m.stock.naver.com/']);
        $body=curl_exec($ch);
        if (!$body || curl_getinfo($ch,CURLINFO_HTTP_CODE)!==200) return [];
        $rows=json_decode($body,true);
        return is_array($rows)?$rows:[];
    }

    private static function end(string $day): int
    {
        return in_array($day,['2025-11-13','2026-11-19'],true)?990:930;
    }

    public static function bars(array $rows,string $day,array $daily,int $start): array
    {
        $end=self::end($day);
        $bars=[];
        $date=str_replace('-','',$day);
        foreach ($rows as $row) {
            if (!preg_match('/^'.$date.'([01][0-9])([0-5][0-9])00$/D',$row['localDateTime']??'',$m)) return [];
            $minute=60*(int)$m[1]+(int)$m[2];
            // Naver labels the start of each minute, except the closing auction.
            if ($minute!==$end && $minute>=$end-10) return [];
            $t=$minute===$end?$end:$minute+1;
            if ($t<$start || $t>$end || ($bars && $t<=array_key_last($bars))) return [];
            $bar=[];
            foreach (['openPrice','highPrice','lowPrice','currentPrice','accumulatedTradingVolume'] as $field) {
                $value=$row[$field]??null;
                if ((!is_int($value) && !is_float($value)) || $value<=0 || (int)$value!=$value) return [];
                $bar[]=(int)$value;
            }
            [$o,$h,$l,$c]=$bar;
            if ($h<max($o,$c) || $l>min($o,$c)) return [];
            $bars[$t]=[$o,$h,$l,$c];
        }
        if (!$bars || array_key_first($bars)!==$start || array_key_last($bars)!==$end ||
            reset($bars)[0]!=$daily['open'] || max(array_column($bars,1))!=$daily['high'] ||
            min(array_column($bars,2))!=$daily['low'] || end($bars)[3]!=$daily['close']) return [];
        return $bars;
    }
}
