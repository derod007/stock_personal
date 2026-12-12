<?php
declare(strict_types=1);
require_once __DIR__.'/../docs/research/NoramuAbcd.php';
require_once __DIR__.'/../bin/paper/ScorePanel.php';

function checkNoramu(bool $ok, string $name): void
{
    if (!$ok) throw new RuntimeException($name);
    echo "PASS $name\n";
}

$zone=['low'=>96, 'mid'=>100, 'high'=>104];
foreach ([[95,'구간 아래'],[96,'구간 안'],[104,'구간 안'],[105,'구간 위'],[null,'미확정']] as [$p,$label]) {
    checkNoramu(paper_middle_position($p,$zone)===$label,"position $p");
}
checkNoramu(paper_middle_position(100,null)==='미확정','missing levels');
checkNoramu(paper_chart_score(['score'=>20,'score_breakdown'=>['final_score'=>15]])===15,'score matches detail');
checkNoramu(paper_chart_score(['score'=>20])===null,'no invented score');
$d=['blocked'=>false,'entry_zone'=>$zone,'action'=>'add_on_pullback'];
ob_start();
paper_noramu_context(['price'=>105],$d,['trade_plan'=>['ready'=>false,'reason'=>'<test>']]);
$html=ob_get_clean();
checkNoramu(str_contains($html,'가격 조건 미충족') && str_contains($html,'진입 미확정') && str_contains($html,'&lt;test&gt;'),'structure does not imply price or order');
ob_start();
paper_open(['title'=>'test','page'=>'journey','account'=>'paper-kr','profile'=>'isa','mode'=>'forward']);
paper_close();
$html=ob_get_clean();
checkNoramu(str_contains($html,'paper_journey.php?account=paper-kr-recovery-v2&amp;mode=forward&amp;profile=isa')
    && str_contains($html,'paper_changes.php?account=paper-kr&amp;mode=forward&amp;profile=isa')
    && str_contains($html,'paper_journey.php?account=paper-us&amp;mode=forward'),'navigation preserves explicit accounts and profile');

$f=['higher_low'=>true,'level_support'=>99,'level_support_touches'=>3];
$b=['open'=>99,'low'=>98,'high'=>103,'close'=>101,'volume'=>100];
checkNoramu(NoramuAbcd::signals($f,$d,$b,['close'=>100])===['A','B','C','D'],'four simultaneous conditions');
checkNoramu(NoramuAbcd::signals($f,$d,['close'=>105]+$b,null)===['A'],'original cohort outside zone');
checkNoramu(NoramuAbcd::signals(['level_support_touches'=>2]+$f,['action'=>'wait']+$d,$b,null)===['B'],'B independent, C needs previous session, D needs 3 touches');
$plan=['ready'=>true,'entry'=>100,'stop'=>95,'target'=>110,'signal_at'=>1,'order_valid_bars'=>3];
$days=range(1,24);
$bars=[];
foreach ($days as $day) $bars[$day]=['available_at'=>$day]+$b;
$t=NoramuAbcd::trade($plan,0,$days,$bars);
checkNoramu($t['end']===20 && $t['fill']===1 && $t['reason']==='time' && $t['entry']>99,'next open and fees');
$bars[3]['high']=110;
$bars[3]['low']=93;
$t=NoramuAbcd::trade($plan,0,$days,$bars);
checkNoramu($t['reason']==='stop' && $t['ambiguous'] && $t['net']<0,'ambiguous holding bar stops first');
$bars[2]['volume']=0;
checkNoramu(NoramuAbcd::trade($plan,0,$days,$bars)['status']==='gap','halt at zero volume');
$bars[2]['volume']=1;
$bars[2]['low']=101;
$bars[2]['open']=102;
$bars[2]['close']=102;
$bars[2]['high']=112;
$t=NoramuAbcd::trade($plan,0,$days,$bars);
checkNoramu($t['status']==='cancelled_before_entry' && $t['fill']===null && $t['end']===1,'cancel on first target before fill');
checkNoramu(NoramuAbcd::trade($plan,0,[1],[])['status']==='cutoff','no synthetic future');
