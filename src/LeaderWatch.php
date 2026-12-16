<?php
declare(strict_types=1);

namespace ChartEntryLab;

use ChartEntryLab\Type1Scan\Tracker;

/** Daily observation only. The watch list is independent of account decisions. */
final class LeaderWatch
{
    public const LIFE = 15;
    // Verified legacy identities, never a global replacement for a numeric code.
    private const CORRECTIONS = [
        '350001.KQ|빅웨이브로보틱스'=>'0035S0.KQ',
        '064016.KS|한진칼우'=>'18064K.KS',
        '910009.KQ|엔키화이트햇'=>'0091L0.KQ',
        '470005.KQ|래블업'=>'0147B0.KQ',
        '390000.KQ|매드업'=>'0039P0.KQ',
        '580002.KQ|엘리스'=>'0158S0.KQ',
        '260002.KS|삼성에피스홀딩스'=>'0126Z0.KS',
        '750009.KQ|유캐스트'=>'0175C0.KQ',
        '530003.KQ|티앤이코리아'=>'0053F0.KQ',
    ];

    public static function symbol(array $leader, string $day): string
    {
        $s = $leader['yahoo'];
        if (!preg_match('/^[0-9][0-9A-Z]{5}\.(KS|KQ)$/D', $s)) throw new \RuntimeException('Invalid symbol');
        return $day <= '2026-12-16' ? (self::CORRECTIONS[$s.'|'.$leader['name']] ?? $s) : $s;
    }

    public static function candles(array $bars, string $symbol, int $asOf): array
    {
        $rows = Tracker::byDay($bars, $symbol, $asOf);
        return array_filter($rows, static fn($b)=>Tracker::valid($b) && $b['volume'] > 0);
    }

    /** Use the exact preceding twenty sessions. Do not slide over missing bars. */
    public static function measure(array $bars, array $days): array
    {
        $window = array_slice($days, -21);
        if (count($window) !== 21 || array_diff($window, array_keys($bars))) {
            throw new \UnexpectedValueException('21거래일 자료 부족');
        }
        $last = $bars[array_pop($window)];
        $mean = array_sum(array_map(static fn($d)=>$bars[$d]['volume'], $window)) / 20;
        return ['high'=>$last['high'], 'volume'=>$last['volume'], 'baseClose'=>$last['close'],
            'qualified'=>$last['close'] * 100 >= $last['open'] * 108 && $last['volume'] >= 3 * $mean,
            'body'=>100*($last['close']/$last['open']-1), 'multiple'=>$last['volume']/$mean];
    }

    public static function assess(array $base, array $bars, array $days): array
    {
        $day = end($days);
        $index = array_search($base['date'], $days, true);
        if ($index === false || count($days)-1-$index > self::LIFE || $index < 4) {
            throw new \UnexpectedValueException('관찰 기간 밖');
        }
        $age = count($days)-1-$index;
        $window = array_slice($days, min($index, count($days)-5));
        if (array_diff($window, array_keys($bars))) throw new \UnexpectedValueException('일봉 누락');
        $start = $bars[$base['date']];
        if ($start['close'] != $base['baseClose'] || $start['high'] != $base['high']) {
            throw new \UnexpectedValueException('기준봉 가격 불일치');
        }
        $last = $bars[$day];
        $five = array_map(static fn($d)=>$bars[$d], array_slice($days,-5));
        $ma = array_sum(array_column($five,'close')) / 5;
        $vol = array_sum(array_column(array_slice($five,-3),'volume')) / 3 / $base['volume'];
        $distance = 100*($base['high']/$last['close']-1);
        $setup = $age >= 3 && $last['close'] >= $ma && $last['close'] <= $ma*1.05 && $vol <= 0.5;
        $first = $firstClose = null;
        foreach (array_slice($days,$index+1) as $d) {
            if ($bars[$d]['high'] > $base['high']) $first ??= $d;
            if ($bars[$d]['close'] > $base['high']) $firstClose ??= $d;
        }
        $status = match (true) {
            !$age => '신규 기준봉',
            $firstClose === $day => '종가 돌파',
            $firstClose !== null => $distance < 0 ? '돌파 유지' : '돌파 후 이탈',
            $last['high'] > $base['high'] => '장중 돌파 후 밀림',
            $age < 3 => '관찰 초기',
            $setup && $distance <= 5 => '돌파 임박',
            $setup => '관심',
            $last['close'] < $ma => '5일선 아래',
            $last['close'] > $ma*1.05 => '이격 과다',
            default => '거래량 감소 대기',
        };
        return $base + ['age'=>$age,'close'=>$last['close'],'ma'=>$ma,'vol'=>$vol,'distance'=>$distance,
            'status'=>$status,'first'=>$first,'firstClose'=>$firstClose,
            'closes'=>array_column(array_map(static fn($d)=>$bars[$d], array_slice($days,$index)), 'close')];
    }

    /** A discretionary intraday check, bounded to completed regular-session five-minute bars. */
    public static function intraday(array $bars, float $level, string $day, int $now): array
    {
        $open = strtotime($day.' 09:00:00 +0900');
        $end = min($now, $open+390*60);
        $byTime = [];
        foreach ($bars as $b) {
            $t = $b['time'];
            if ($t < $open || $t+300 > $end || ($t-$open)%300 !== 0) continue;
            if (isset($byTime[$t]) || !Tracker::valid($b)) throw new \RuntimeException('Invalid bar');
            $byTime[$t] = $b;
        }
        $hit = $latest = null;
        $partial = false;
        $lastStamp = max(array_keys($byTime) ?: [0]);
        for ($t=$open; $t+300 <= $end; $t+=300) {
            // Yahoo can end with a zero-volume quote at 15:00. It does not
            // establish a 15:05 close. Keep only the verified prefix.
            if (!isset($byTime[$t]) || ($t === $lastStamp && $byTime[$t]['volume'] <= 0)) {
                if ($t < $lastStamp) throw new \RuntimeException('Incomplete');
                $partial = true;
                break;
            }
            $latest = $byTime[$t];
            if ($latest['volume']>0 && $latest['close']>$level) $hit ??= gmdate('H:i',$t+300+32400);
        }
        if (!$latest) throw new \RuntimeException('Unavailable');
        return ['hit'=>$hit,'time'=>gmdate('H:i',$latest['time']+300+32400),'close'=>$latest['close'],'partial'=>$partial];
    }
}
