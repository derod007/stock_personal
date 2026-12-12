<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/docs/research/NoramuOversold.php';

function verifyOversold(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException($label);
}

$prior = array_fill(0, 20, ['low'=>81, 'high'=>100]);
$today = ['low'=>80, 'high'=>155, 'close'=>84, 'available_at'=>100];
$setup = static fn(array $change) => NoramuOversold::setup([...$prior, $change+$today]);
$p = $setup([]);
verifyOversold($p['entry']==82 && $p['target']==90 && $p['stop']==80, 'inclusive thresholds, prior highs only');
verifyOversold(!$setup(['close'=>83.99]) && !$setup(['low'=>80.1, 'close'=>85]), 'both thresholds');
$prior[0]['low'] = 80;
verifyOversold(!NoramuOversold::setup([...$prior, $today]), 'new low must be strict');
verifyOversold(NoramuOversold::classify(5,10,5)==='overlap'
    && NoramuOversold::classify(5,10,4)==='signal'
    && NoramuOversold::classify(6,10,4)==='cutoff', 'cooldown and right boundary');

$path = [];
for ($i=1; $i<=5; $i++) {
    $path[] = ['open'=>84, 'high'=>86, 'low'=>81, 'close'=>85, 'available_at'=>100+$i];
}
foreach ([false,true] as $wait) {
    $r = NoramuOversold::trade($p,$path,$wait);
    verifyOversold($r['entry_at']===($wait?102:101) && $r['exit_at']===105 && $r['first_exit']==='time', 'common end');
    verifyOversold($r['net_return_pct']===round(100*(85*.9995*.999/(82*1.001)-1),4), 'costs');
}
$run = static fn(array $change, bool $wait=false) => NoramuOversold::trade($p,array_replace($path,$change),$wait);
verifyOversold($run([0=>null])['status']==='gap' && $run([1=>null])['status']==='gap', 'missing session');
verifyOversold($run([0=>['low'=>83]+$path[0],1=>null])['status']==='unfilled', 'expired order stays final');
verifyOversold($run([0=>['low'=>80]+$path[0]],true)['status']==='lost_low', 'touch prevents wait entry');
verifyOversold($run([0=>['high'=>90]+$path[0]],true)['status']==='early_target', 'target prevents wait entry');
verifyOversold($run([0=>['high'=>90]+$path[0]])['status']==='cancelled_before_entry', 'both touched on order day');
verifyOversold($run([1=>['open'=>78,'low'=>77]+$path[1],2=>null])['exit_fill']===77.961, 'stop gap before missing');
verifyOversold($run([1=>['high'=>90,'low'=>79]+$path[1]])['first_exit']==='stop', 'stop first');
verifyOversold($run([1=>['open'=>91,'high'=>92,'low'=>79]+$path[1]])['first_exit']==='target', 'gap at target');
verifyOversold(NoramuOversold::trade(['entry'=>90]+$p,$path,false)['status']==='invalid_levels', 'bad levels');
echo "noramu_oversold OK\n";
