<?php
declare(strict_types=1);
use ChartEntryLab\LeaderResults;
if (!isset($report['results'])) { http_response_code(404); exit; }
function lwPct(?float $v): string { return $v===null ? '—' : sprintf('%+.2f%%',$v); }
function lwRatio(int $n,int $total): string
{
    return $total ? sprintf('%.1f%% (%d/%d)',100*$n/$total,$n,$total) : '—';
}
?>
<details class="guide stats" open>
<summary>순위 구간별 누적 성과 <small><?= lw($report['firstDay']) ?> ~ <?= lw($day) ?></small></summary>
<p>기준봉 당시 거래대금 순위로 고정합니다. 첫 돌파 임박과 첫 종가 돌파를 각각 한 번씩 기록합니다.</p>
<p>선택일 저장 시각 <?= gmdate('Y-m-d H:i',$report['recorded']+32400) ?> (서울) · 첫 마감 자료는 다음 날 재구성했습니다. 실제로 관찰을 시작하기 전의 시가가 포함될 수 있습니다.</p>
<div class="board-table"><table>
<thead><tr><th>기준봉 순위</th><th>신호</th><th>누적</th><th>이후 종가 돌파</th><th>5일 완료</th><th>진행 / 미확정</th><th>평균</th><th>중앙값</th><th>상승 비율</th></tr></thead>
<tbody>
<?php foreach (LeaderResults::BANDS as $band=>$label): ?>
<?php foreach (['near'=>'돌파 임박','close'=>'종가 돌파'] as $kind=>$title): $m=$report['results'][$band][$kind]; ?>
<tr>
<td><?= $label ?> <small><?= LeaderResults::RANGES[$band] ?></small></td>
<td><?= $title ?></td><td><?= $m['total'] ?>건</td>
<td><?php if ($kind==='near'): ?><?= lwRatio($m['hits'],$m['resolved']) ?><small>진행 <?= $m['waiting'] ?> · 미확정 <?= $m['unconfirmed'] ?></small><?php else: ?>—<?php endif ?></td>
<td><?= $m['complete'] ?></td><td><?= $m['pending'] ?> / <?= $m['unknown'] ?></td>
<td><?= lwPct($m['mean']) ?></td><td><?= lwPct($m['median']) ?></td>
<td><?= lwRatio($m['positive'],$m['complete']) ?></td>
</tr>
<?php endforeach; endforeach ?>
</tbody></table></div>
<p>신호 다음 거래일 시가부터 5거래일째 종가까지의 변화입니다. 완료 건만 집계하며 비용·체결을 반영하지 않습니다. 표의 —는 집계 대상이 없거나 해당하지 않는 항목입니다.</p>
<details><summary>계산 기준과 최근 신호 <?= min(50,count($report['book'])) ?>건 보기</summary>
<p>돌파 임박은 기준봉 다음 3~14거래일에 처음 관찰된 경우만 등록합니다. 이후 15거래일째까지 기준봉 고가를 종가로 넘으면 돌파, 그 전에 기준봉이 교체되거나 기간이 끝나면 미돌파로 집계합니다. 진행·미확정은 분모에서 뺍니다. 5일 변화는 기준봉이 교체되더라도 계속 관찰합니다.</p>
<div class="board-table"><table>
<thead><tr><th>종목</th><th>기준봉 / 순위</th><th>신호일</th><th>신호</th><th>이후 돌파</th><th>다음 시가</th><th>5일 종가</th><th>변화</th></tr></thead>
<tbody>
<?php foreach (array_slice(array_reverse($report['book']),0,50) as $signal): ?>
<tr><td><?= lw($signal['name']) ?><small><?= lw($signal['symbol']) ?></small></td>
<td><?= lw($signal['anchor']) ?> · <?= $signal['rank'] ?>위</td>
<td><?= lw($signal['day']) ?></td><td><?= $signal['kind']==='near'?'돌파 임박':'종가 돌파' ?></td>
<td><?= lw(match($signal['breakout']){'pending'=>'진행 중','unknown'=>'미확정','hit'=>$signal['hitDay'],'replaced'=>'기준봉 교체','expired'=>'기간 종료',default=>'—'}) ?></td>
<td><?= isset($signal['open'])?number_format($signal['open']):'—' ?><small><?= lw($signal['openDay']??'') ?></small></td>
<td><?= isset($signal['close'])?number_format($signal['close']):'—' ?><small><?= lw($signal['closeDay']??'') ?></small></td>
<td><?= match($signal['outcome']){'pending'=>'진행 '.$signal['elapsed'].'/5','unknown'=>'미확정',default=>lwPct($signal['change'])} ?></td></tr>
<?php endforeach ?>
</tbody></table></div></details>
</details>
