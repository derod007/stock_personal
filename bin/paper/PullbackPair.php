<?php
declare(strict_types=1);

require_once __DIR__.'/RecoveryCloseAccount.php';

use ChartEntryLab\{CandleClock, ChartPlanEngine, PaperForwardExitPolicy, PaperJournal, PaperPortfolio, PaperQuality};

/** Two private forward portfolios sharing one atomic commit. Never open the source account. */
final class PullbackPair
{
    public const SOURCE = 'paper-kr-recovery-v2';
    public const ARMS = ['baseline','relaxed'];

    public static function folder(): string
    {
        return (getenv('PAPER_STATE_DIR') ?: dirname(__DIR__,3).'/stock-personal-paper').'/pullback-pair-v1';
    }

    public static function journal(): PaperJournal
    {
        return new PaperJournal(self::folder().'/pair.json');
    }

    public static function setup(): array
    {
        $root = dirname(__DIR__,2);
        PaperRecoveryCloseAccount::assertMirror($root);
        $cfg = PaperRecoveryCloseAccount::read($root.'/config/'.self::SOURCE.'.json');
        if ($cfg['id'] !== self::SOURCE || $cfg['universe'] !== 'kr_amount_scan' || $cfg['scan_limit'] !== 100) {
            throw new RuntimeException('Incompatible KR scan configuration');
        }
        return [$cfg, PaperStrategyVersion::current()];
    }

    public static function initialize(PaperJournal $journal, int $now): void
    {
        [$cfg,$version] = self::setup();
        $journal->transact(static function (&$state, $emit) use ($cfg,$version,$now) {
            if ($state !== null) {
                self::verify($state,$cfg,$version);
                return;
            }
            $state = ['schema'=>1,'started'=>$now,'days'=>[],'accounts'=>[]];
            foreach (self::ARMS as $arm) {
                // Keep v2's policy identifier inside each arm for half_risk_v1 eligibility.
                $account = PaperPortfolio::start($cfg,$version,'forward');
                PaperForwardExitPolicy::adopt($account,static function ($type,$payload) use ($arm,$emit) {
                    $emit($type,['arm'=>$arm]+$payload);
                },$now);
                $state['accounts'][$arm] = $account;
            }
            $emit('comparison_started',['config'=>$cfg,'strategy'=>$version,'removed_gate'=>'recovery_close']);
        });
    }

    private static function verify(array $state,array $cfg,string $version): void
    {
        $last = $state['days'][array_key_last($state['days'])]['session'] ?? 0;
        foreach (self::ARMS as $arm) {
            $s = $state['accounts'][$arm] ?? [];
            if (($state['schema']??null)!==1 || ($s['version']??null)!==$version || $s['config']!==$cfg
                || $s['last_session']!==$last || !empty($s['halted']) || !PaperForwardExitPolicy::eligible($s)
                || ($s['forward_exit_policy']['policy']??null)!==PaperForwardExitPolicy::POLICY) {
                throw new RuntimeException('Paired strategy, policy or journal changed');
            }
        }
    }

    public static function metrics(array $s): array
    {
        $value = PaperPortfolio::equity($s);
        $held = count(array_filter($s['active'],static fn($o)=>$o['filled']));
        return ['value'=>$value,'return'=>100*($value/$s['config']['initial_cash']-1),
            'realized'=>$s['realized'],'drawdown'=>100*$s['max_drawdown'],'closed'=>$s['closed_trades'],
            'held'=>$held,'waiting'=>count($s['active'])-$held,'cash'=>$s['cash']];
    }

    /** @param array{file:string,audit:string,calendar:string} $digest */
    public static function advance(PaperJournal $journal, array $audit, array $sectors, array $snapshot,
                                   int $now, callable $outside, array $digest): array
    {
        [$cfg,$version] = self::setup();
        $day = gmdate('Y-m-d',$now+32400);
        $calendar = $snapshot['days'] ?? [];
        $stamp = PaperDatedTop100Replay::sessionClose($day);
        $recorded = $audit['recorded_at'] ?? 0;
        if (($snapshot['day']??null)!==$day || end($calendar)!==$day || $recorded<$stamp || $recorded>$now
            || ($snapshot['as_of']??0)<$stamp || $snapshot['as_of']>$now || !$audit['records']) {
            throw new RuntimeException('No matching completed scan and calendar');
        }
        $journal->transact(static function (&$pair,$emit) use ($cfg,$version,$audit,$sectors,$snapshot,$now,
                                                               $outside,$day,$calendar,$stamp,$recorded,$digest) {
            if ($pair===null) throw new RuntimeException('Pair not initialized');
            self::verify($pair,$cfg,$version);
            if (isset($pair['days'][$day])) throw new LogicException('Already committed');
            if ($pair['started']>$recorded) throw new RuntimeException('Scan predates comparison');
            $last = array_key_last($pair['days']);
            $pos = $last===null ? null : array_search($last,$calendar,true);
            if ($pos===false || ($last!==null && $last>=$day)) throw new RuntimeException('Inconsistent calendar');
            $sessions = $last===null ? [$day] : array_slice($calendar,$pos+1);
            $active = $pair['accounts']['baseline']['active'] + $pair['accounts']['relaxed']['active'];
            $raw = $sources = $names = [];
            foreach ($audit['records'] as $r) {
                $sym = $r['symbol'];
                if (!preg_match('/^[0-9A-Z]{6}\.(KS|KQ)$/D',$sym) || isset($names[$sym])) {
                    throw new RuntimeException('Invalid or duplicate scan symbol');
                }
                $names[$sym] = $r['name'] ?? $sym;
                if ($r['status']!=='evaluated' || $r['session']!==$stamp) continue;
                $hash = hash('sha256',json_encode($r['bars'],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
                if ($hash!==$r['input_hash'] || ($r['analysis_symbol']??null)!==$sym || !isset($sectors[$sym])) {
                    throw new RuntimeException('Scan identity or input mismatch: '.$sym);
                }
                $raw[$sym] = $r['bars'];
                $sources[$sym] = ['sha256'=>$hash,'price_basis'=>'frozen_scan'];
            }
            if (!$raw) throw new RuntimeException('No current scan prices');
            $leaders = array_keys($raw);
            foreach (array_keys($active) as $sym) {
                if (!isset($raw[$sym])) {
                    $bars = $snapshot['prices'][$sym] ?? [];
                    $daily = CandleClock::completed($bars,$sym,$stamp);
                    if (!$daily || end($daily)['available_at']!==$stamp) {
                        $bars = $outside($sym);
                    }
                    $raw[$sym] = $bars;
                    $sources[$sym] = ['sha256'=>hash('sha256',PaperJournal::encode($bars)),'price_basis'=>'tracking_only'];
                }
            }
            foreach ($sessions as $d) {
                $at = PaperDatedTop100Replay::sessionClose($d);
                $catchup = $d!==$day;
                $held = $pair['accounts']['baseline']['active'] + $pair['accounts']['relaxed']['active'];
                $symbols = $catchup ? array_keys($held) : array_unique(array_merge($leaders,array_keys($held)));
                $quotes = $plans = $signals = [];
                $evaluated = 0;
                foreach ($symbols as $sym) {
                    $bars = $raw[$sym];
                    $quality = PaperQuality::inspect($bars,$sym,$at,$sources[$sym]);
                    $valid = CandleClock::completed($bars,$sym,$at);
                    if (!$quality['can_simulate'] || !$valid || end($valid)['available_at']!==$at || end($valid)['volume']<=0) {
                        if (isset($held[$sym])) throw new RuntimeException('Missing active price: '.$sym.' '.$d);
                        continue;
                    }
                    // Do not apply an old order to a silently rebased price series.
                    if (isset($held[$sym])) {
                        $previous = $pair['accounts']['baseline']['last_session'];
                        $prior = $pair['accounts']['baseline']['marks'][$sym] ?? $pair['accounts']['relaxed']['marks'][$sym] ?? null;
                        $byTime = array_column($valid,'close','available_at');
                        if (!$prior || $prior['session']!==$previous || ($byTime[$previous]??null)!=$prior['close']) {
                            throw new RuntimeException('Active price continuity failed: '.$sym.' '.$d);
                        }
                    }
                    $quotes[$sym] = end($valid);
                    $eligible = !$catchup && in_array($sym,$leaders,true);
                    $a = $b = ['ready'=>false,'status'=>'tracking_only'];
                    if ($eligible) {
                        $evaluated++;
                        $a = (new ChartPlanEngine())->analyze($valid,$sym,$at)['plan'];
                        $b = (new \RecoveryCloseStudy\ChartPlanEngine())->analyze($valid,$sym,$at)['plan'];
                    }
                    foreach (['baseline'=>$a,'relaxed'=>$b] as $arm=>$plan) {
                        if (!$plan['ready'] && !isset($held[$sym])) continue;
                        $plans[$arm][$sym] = ['symbol'=>$sym,'session'=>$at,'recorded_at'=>$now,
                            'origin'=>$catchup?'catchup':'forward','version'=>$version,
                            'input_hash'=>$sources[$sym]['sha256'],'quality'=>$quality,'plan'=>$plan];
                        if ($plan['ready']) $signals[$arm][] = $sym;
                    }
                }
                if (!$catchup && !$evaluated) throw new RuntimeException('No qualified input');
                $row = ['session'=>$at,'catchup'=>$catchup,'evaluated'=>$evaluated,'listed'=>$catchup?0:count($names),
                    'source'=>$digest,'signals'=>$signals,'actions'=>[]];
                foreach (self::ARMS as $arm) {
                    $account = &$pair['accounts'][$arm];
                    if ($account['last_session']>=$at) throw new RuntimeException('Out of order session');
                    $snapshots = $plans[$arm] ?? [];
                    foreach ($snapshots as $sym=>$snap) {
                        if (isset($sectors[$sym]) && !$catchup) $account['sectors'][$sym] = $sectors[$sym] ?: 'unclassified';
                        $account['names'][$sym] = $names[$sym] ?? $account['names'][$sym] ?? $sym;
                    }
                    $events = static function ($type,$payload) use ($arm,$emit,&$row) {
                        $emit($type,['arm'=>$arm]+$payload);
                        if (in_array($type,['order','fill','exit','order_cancelled'],true)) {
                            $row['actions'][$arm][] = ['type'=>$type]+$payload;
                        }
                    };
                    PaperPortfolio::advance($account,$at,$quotes,$snapshots,$events);
                    if (!empty($account['halted'])) throw new RuntimeException('Unpriced comparison position');
                    $row[$arm] = self::metrics($account);
                    unset($account);
                }
                $row['spread'] = $row['relaxed']['return']-$row['baseline']['return'];
                $pair['days'][$d] = $row;
                $emit('pair_close',['day'=>$d,'row'=>$row]);
            }
        });
        return ['status'=>'saved','day'=>$day];
    }
}
