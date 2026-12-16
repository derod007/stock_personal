<?php
declare(strict_types=1);
namespace ChartEntryLab;

/** Only the independent watch list uses this extra close lookup. */
final class LeaderQuotes
{
    public function __construct(private readonly YahooChartClient $client) {}

    private static function code(string $symbol): string
    {
        if (!preg_match('/^([0-9][0-9A-Z]{5})\.(KS|KQ)$/D',$symbol,$m)) {
            throw new \InvalidArgumentException('Invalid stock code');
        }
        return $m[1];
    }

    public static function supplement(string $symbol, string $day, array $bars, string $body, int $now): array
    {
        $code = self::code($symbol);
        $quote = NaverHistoricalClose::parse($body,$code)[$day] ?? null;
        if (!$quote || $quote['volume'] <= 0) return $bars;
        return DailyEvidenceMerge::merge($bars,[$day=>$quote],$symbol,$now,$now);
    }

    public function daily(string $symbol, string $day): array
    {
        $code = self::code($symbol);
        $bars = $this->client->fetch($symbol,'6mo','1d',true,3600);
        $last = end($bars);
        if ($last && substr($last['time_kst'],0,10) === $day && empty($last['synthetic'])
            && ($last['is_complete'] ?? true) && $last['volume']>0) return $bars;

        $ch = curl_init('https://fchart.stock.naver.com/sise.nhn?symbol='.$code.'&timeframe=day&count=10&requestType=0');
        curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>8,CURLOPT_USERAGENT=>'Mozilla/5.0']);
        $body = curl_exec($ch);
        if (!$body || curl_getinfo($ch,CURLINFO_HTTP_CODE)!==200) return $bars;
        return self::supplement($symbol,$day,$bars,$body,time());
    }
}
