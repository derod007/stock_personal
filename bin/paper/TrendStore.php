<?php
declare(strict_types=1);

use ChartEntryLab\CandleClock;
require_once __DIR__.'/TrendResearch.php';

final class TrendStore
{
    public static function load(string $file): array
    {
        $data = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        if (($data['version'] ?? null) !== 1 || basename($file) !== ($data['day'] ?? '').'.json'
            || !is_array($data['picks'] ?? null) || !is_array($data['days'] ?? null)
            || count($data['days']) > 5 || !is_array($data['bars'] ?? null)) {
            throw new RuntimeException('Invalid trend study file');
        }
        foreach (TrendResearch::GROUPS as $key=>$_) {
            $list = $data['groups'][$key] ?? null;
            if (!is_array($list) || !array_is_list($list) || count($list)>3 || count(array_unique($list))!==count($list)
                || array_diff($list, array_keys($data['picks']))) throw new RuntimeException('Invalid study group');
        }
        foreach ($data['picks'] as $symbol=>$pick) {
            if (!preg_match('/^[0-9A-Z]{6}\.(KS|KQ)$/D', $symbol)
                || !isset($pick['low'],$pick['high'],$pick['stop'],$pick['target'])) {
                throw new RuntimeException('Invalid study pick');
            }
        }
        return $data;
    }

    private static function locked(string $dir, callable $action): array
    {
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) throw new RuntimeException('Study directory');
        $lock = fopen($dir.'/update.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) throw new RuntimeException('Study busy');
        try { return $action(); } finally { fclose($lock); }
    }

    private static function write(string $file, array $data): void
    {
        $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $tmp = tempnam(dirname($file), 'study');
        try {
            if (file_put_contents($tmp, $json) !== strlen($json) || !rename($tmp, $file)) {
                throw new RuntimeException('Trend write failed');
            }
        } finally {
            if (is_file($tmp)) unlink($tmp);
        }
    }

    public static function register(string $dir, ?array $selection): array
    {
        if (!$selection) return ['status'=>'skipped'];
        return self::locked($dir, static function () use ($selection, $dir) {
            $file = $dir.'/'.$selection['day'].'.json';
            $existing = is_file($file);
            $data = $existing ? self::load($file) : $selection;
            if (!$existing) self::write($file, $data);
            return ['status'=>$existing ? 'unchanged' : 'saved', 'day'=>$data['day'],
                'evaluated'=>$data['evaluated'], 'groups'=>array_map('count', $data['groups'])];
        });
    }

    public static function files(string $dir): array
    {
        $files = glob($dir.'/????-??-??.json') ?: [];
        rsort($files, SORT_STRING);
        return $files;
    }

    public static function quotes(string $symbol, array $rows, int $now): array
    {
        $valid = [];
        foreach ($rows as $bar) {
            if (!is_array($bar) || empty($bar['is_complete']) || !is_numeric($bar['time'] ?? null)) continue;
            $day = gmdate('Y-m-d', (int)$bar['time'] + 32400);
            if ($day.' 15:30' > gmdate('Y-m-d H:i', $now + 32400)) continue;
            $valid[] = $bar;
        }
        $out = [];
        foreach (CandleClock::completed($valid, $symbol, $now) as $bar) {
            $out[gmdate('Y-m-d', $bar['time'] + 32400)] = array_intersect_key($bar, array_flip(['open','high','low','close']));
        }
        return $out;
    }

    public static function advance(string $dir, array $snapshot, int $now, callable $fetch): array
    {
        $today = gmdate('Y-m-d', $now + 32400);
        $calendar = $snapshot['days'] ?? [];
        $sorted = array_unique($calendar);
        sort($sorted, SORT_STRING);
        if (!$calendar || $sorted !== $calendar || $snapshot['day'] !== $today || end($calendar) !== $today
            || gmdate('H:i', $now + 32400) < '15:30') {
            throw new RuntimeException('Invalid close calendar');
        }
        return self::locked($dir, static function () use ($dir, $snapshot, $calendar, $fetch, $now) {
            $prices = $requested = [];
            $saved = $missing = $errors = 0;
            foreach (self::files($dir) as $file) {
                try { $data = self::load($file); }
                catch (Throwable $e) { $errors++; continue; }
                $at = array_search($data['day'], $calendar, true);
                if ($at === false) {
                    if (count($data['days']) < 5) $errors++;
                    continue;
                }
                $days = array_slice($calendar, $at+1, 5);
                if (array_slice($days, 0, count($data['days'])) !== $data['days']) {
                    $errors++;
                    continue;
                }
                $before = $data;
                $data['days'] = $days;
                foreach ($data['picks'] as $symbol=>$pick) {
                    foreach ($days as $day) {
                        if (isset($data['bars'][$symbol][$day])) continue;
                        $prices[$symbol] ??= self::quotes($symbol, $snapshot['prices'][$symbol] ?? [], $now);
                        if (!isset($prices[$symbol][$day])
                            && !isset($requested[$symbol]) && count($requested) < 30) {
                            $requested[$symbol] = true;
                            try { $prices[$symbol] += $fetch($symbol, $days); }
                            catch (Throwable $e) { $errors++; }
                        }
                        if (!isset($prices[$symbol][$day])) { $missing++; continue; }
                        $data['bars'][$symbol][$day] = $prices[$symbol][$day];
                        $saved++;
                    }
                }
                if ($data !== $before) self::write($file, $data);
            }
            return ['status'=>$missing || $errors ? 'partial' : 'saved', 'day'=>$snapshot['day'],
                'new_bars'=>$saved, 'missing'=>$missing, 'errors'=>$errors];
        });
    }
}
