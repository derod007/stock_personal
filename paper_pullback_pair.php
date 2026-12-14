<?php
declare(strict_types=1);
require_once __DIR__.'/bin/paper/Chrome.php';
require_once __DIR__.'/bin/paper/PullbackPair.php';

paper_open(['title'=>'눌림 조건 비교','page'=>'pullback_pair','account'=>PullbackPair::SOURCE]);
try {
    $pair = PullbackPair::journal()->read()['state'] ?? null;
} catch (Throwable $e) {
    echo '<section class="panel panel--error">비교 장부를 검증하지 못했습니다. 수익률 표시를 중단합니다.</section>';
    paper_close();
    return;
}
$arms = ['baseline'=>'원안','relaxed'=>'완화안'];
$days = $pair['days'] ?? [];
$last = $days ? end($days) : null;
$fmt = static fn($v)=>sprintf('%+.2f',$v);
$won = static fn($v)=>number_format($v).'원';
$action = ['order'=>'주문','order_cancelled'=>'취소','fill'=>'매수','exit'=>'매도'];
$files = glob(dirname(PullbackPair::folder()).'/type1-observations/snapshot-????-??-??.json') ?: [];
$latest = $files ? substr(basename(end($files)),9,10) : '';
?>
<section class="panel panel--result">
  <h2><?= $last ? paper_esc(array_key_last($days)).' 마감 · 완화안 − 원안 '.$fmt($last['spread']).'%p' : '첫 마감 대기' ?></h2>
  <p>원안은 상승 눌림 확인일에 종가가 전일 고가를 넘어야 합니다. 완화안은 이 한 조건만 뺍니다.</p>
  <p>같은 마감 스캔과 v2 위험 한도·보호청산을 적용하는 독립 모의계좌입니다. 기존 계좌의 보유 종목과 손익은 이어받지 않습니다. 실제 주문은 없습니다.</p>
  <?php if (!$pair): ?>
    <p>비교 계좌가 아직 초기화되지 않았습니다.</p>
  <?php else: ?>
    <p><?= gmdate('Y-m-d H:i',$pair['started']+32400) ?> 개설 · 각 <?= $won($pair['accounts']['baseline']['config']['initial_cash']) ?> 시작 · 마감 <?= count($days) ?>일
      · 신규 판단 <?= count(array_filter($days,static fn($r)=>!$r['catchup'])) ?>일</p>
    <?php if ($latest > (array_key_last($days) ?? '') && $latest >= gmdate('Y-m-d',$pair['started']+32400)): ?>
      <p role="alert">최근 마감 <?= paper_esc($latest) ?>의 비교 결과가 아직 없습니다. <a href="paper_diagnostics.php?account=paper-kr-recovery-v2&amp;mode=forward">실행 상태 확인</a></p>
    <?php endif ?>
    <div class="table-wrap" style="overflow-x:auto">
      <table style="white-space:nowrap"><thead><tr><th>조건</th><th>평가액</th><th>누적 수익률</th><th>최대 낙폭</th><th>실현손익</th><th>보유</th><th>대기 주문</th><th>청산</th></tr></thead>
        <tbody><?php foreach ($arms as $key=>$label): $s=PullbackPair::metrics($pair['accounts'][$key]); ?>
          <tr><th><?= $label ?></th><td><?= $won($s['value']) ?></td><td><?= $last?$fmt($s['return']).'%':'—' ?></td><td><?= $last?number_format($s['drawdown'],2).'%':'—' ?></td><td><?= $won($s['realized']) ?></td><td><?= $s['held'] ?></td><td><?= $s['waiting'] ?></td><td><?= $s['closed'] ?></td></tr>
        <?php endforeach ?></tbody>
      </table>
    </div>
  <?php endif ?>
</section>
<?php if ($last): ?>
<section class="panel">
  <h2>일별 비교</h2>
  <p>수익률은 개설 이후 누적이며 보유 종목의 종가 평가액을 포함합니다. 누락된 마감은 기존 주문과 보유만 추적하고 과거 매수 신호를 만들지 않습니다.</p>
  <div class="table-wrap" style="overflow-x:auto"><table style="white-space:nowrap">
    <thead><tr><th>마감일</th><th>평가 / 스캔</th><th>원안</th><th>완화안</th><th>차이</th><th>신호와 거래</th></tr></thead>
    <tbody><?php foreach (array_reverse($days,true) as $d=>$row): ?>
      <tr><th><?= paper_esc($d) ?></th><td><?= $row['catchup']?'보유·주문 추적':$row['evaluated'].' / '.$row['listed'] ?></td>
      <td><?= $fmt($row['baseline']['return']) ?>%</td><td><?= $fmt($row['relaxed']['return']) ?>%</td><td><?= $fmt($row['spread']) ?>%p</td>
      <td><?php foreach ($arms as $key=>$label):
          $name = static fn($sym)=>($pair['accounts'][$key]['names'][$sym]??$sym);
          $parts = array_map(static fn($sym)=>'신호 '.$name($sym),$row['signals'][$key]??[]);
          foreach ($row['actions'][$key]??[] as $event) {
              $parts[] = $action[$event['type']].' '.$name($event['symbol']).' '.($event['quantity']??0).'주'.
                  (isset($event['net_pnl'])?' ('.$won($event['net_pnl']).')':'');
          }
          echo '<div>'.paper_esc($label.' · '.(implode(' / ',$parts)?:'없음')).'</div>';
      endforeach ?></td></tr>
    <?php endforeach ?></tbody>
  </table></div>
</section>
<?php endif; paper_close();
