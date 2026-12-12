<?php
declare(strict_types=1);

use ChartEntryLab\ScanEntryView;

/** Forward-only observation. No orders or account reads. */
final class TrendResearch
{
    public const ACCOUNT = 'paper-kr-recovery-v2';
    public const GROUPS = ['baseline'=>'기존', 'research'=>'연구'];

    public static function folder(): string
    {
        return (getenv('PAPER_STATE_DIR') ?: dirname(__DIR__, 3).'/stock-personal-paper').'/trend-research-v1';
    }

    public static function groups(array $sorted): array
    {
        $watch = array_values(array_filter($sorted, static fn($p) => !$p['confirmed']));
        $research = array_filter($watch, static fn($p) =>
            $p['review_stop_width'] >= 3 && $p['review_stop_width'] <= 8
            && $p['distance'] > 0 && $p['distance'] <= 3);
        return ['baseline'=>$watch, 'research'=>array_values($research)];
    }

    public static function selection(array $report, array $records, string $day): ?array
    {
        if (substr($report['fetched_at'], 0, 10) !== $day) return null;
        $rows = [];
        foreach ($report['rows'] as $row) {
            $symbol = $row['yahoo'];
            $record = $records[$symbol] ?? null;
            $plan = $record['analysis']['plan'] ?? null;
            if (empty($row['ok']) || !$plan || empty($record['session'])) continue;
            $session = (new DateTimeImmutable('@'.$record['session']))->setTimezone(new DateTimeZone('Asia/Seoul'));
            if ($session->format('Y-m-d') !== $day) continue;
            $row['price'] = ($row['naver_price'] ?? 0) > 0 ? $row['naver_price'] : $row['price'];
            $rows[] = array_replace($row, [
                'analysis_mode'=>'completed', 'entry_candidate'=>$plan['candidate'] ?? null,
                'entry_status'=>$plan['status'], 'order_ready'=>$plan['ready'], 'order_plan'=>$plan,
                'trend_context'=>$plan['context'], 'input_hash'=>$record['input_hash'],
            ]);
        }
        if (!$rows) return null;
        $groups = self::groups(trend_scan_rows(ScanEntryView::rows($rows)));
        $result = ['version'=>1, 'day'=>$day, 'fetched_at'=>$report['fetched_at'], 'evaluated'=>count($rows),
            'groups'=>[], 'picks'=>[], 'days'=>[], 'bars'=>[]];
        foreach ($groups as $key=>$list) {
            $result['groups'][$key] = [];
            foreach (array_slice($list, 0, 3) as $pick) {
                $row = $pick['row'];
                $symbol = $row['yahoo'];
                if (!preg_match('/^[0-9A-Z]{6}\.(KS|KQ)$/D', $symbol)) throw new RuntimeException('Invalid symbol');
                $result['groups'][$key][] = $symbol;
                unset($pick['row']);
                $result['picks'][$symbol] = $pick + array_intersect_key($row, array_flip(
                    ['name','price','amount_rank','entry_status','input_hash']));
            }
        }
        return $result;
    }

    /** Same five-session touch model as the historical comparison. */
    public static function outcome(array $p, array $days, array $bars): array
    {
        foreach ($days as $day) {
            if (!isset($bars[$day])) return ['status'=>'미확정'];
        }
        if (count($days) !== 5) return ['status'=>'관찰 중'];
        $stop = $p['stop'];
        $target = $p['target'];
        $entry = null;
        foreach ($days as $day) {
            ['open'=>$o,'high'=>$h,'low'=>$l,'close'=>$c] = $bars[$day];
            $new = $entry === null;
            if ($new) {
                if ($o <= $stop || $o >= $target) break;
                if ($l > $p['high'] || $h < $p['low']) {
                    if ($l <= $stop || $h >= $target) break;
                    continue;
                }
                if ($o < $p['low'] && $l <= $stop) return ['status'=>'순서 불명'];
                $entry = min($p['high'], max($p['low'], $o));
                $buyDay = $day;
                $fill = min($p['high'], $entry * 1.0005);
            }
            if (!$new && $o <= $stop) {
                $status = '손절'; $exit = $o;
            } elseif (!$new && $o >= $target) {
                $status = '목표'; $exit = $target;
            } elseif (($l <= $stop && $h >= $target) || ($new && $o > $entry && $h >= $target && $c < $target)) {
                return ['status'=>'순서 불명'];
            } elseif ($l <= $stop) {
                $status = '손절'; $exit = $stop;
            } elseif ($h >= $target) {
                $status = '목표'; $exit = $target;
            } elseif ($day === $days[4]) {
                $status = '기간 종료'; $exit = $c;
            } else {
                continue;
            }
            // Fixed forward research assumptions, independent of account settings.
            $sell = $status === '목표' ? $exit : $exit * 0.9995;
            return ['status'=>$status, 'buy_day'=>$buyDay, 'sell_day'=>$day, 'entry'=>$entry, 'exit'=>$exit,
                'net'=>100 * ($sell * (1 - 0.00015 - 0.002) / ($fill * 1.00015) - 1)];
        }
        return ['status'=>'미진입'];
    }
}
