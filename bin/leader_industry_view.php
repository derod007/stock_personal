<?php
declare(strict_types=1);
use ChartEntryLab\LeaderIndustryStore as Industry;
if (!isset($report['results'])) { http_response_code(404); exit; }
$industryRows=[];
$signals=$pair=null;
$warning=[];
try { $signals=Industry::signals($day); }
catch (Throwable) { $warning[]='업종 기록과 TOP500 마감 자료의 무결성을 확인할 수 없습니다.'; }
try { $pair=Industry::comparison($day); }
catch (Throwable) { $warning[]='모의매매와 비교 기록이 일치하지 않습니다. 비교 집계를 보류합니다.'; }
$industryRows=$signals['rows']??[];
$screen=array_filter($industryRows,static fn($item)=>$item['eligible']);
$known=count(array_filter($screen,static fn($item)=>$item['pass']!==null));
$counts=$signals['counts']??[];
?>
<details class="guide stats m15" id="leader-industry" open>
<summary><b>업종 동반 상승</b> · 기존 15분 매수와 과반 상승 조건 비교</summary>
<?php foreach ($warning as $message): ?><p class="note"><?= lw($message) ?></p><?php endforeach ?>
<?php if ($signals): ?>
<div class="summary"><?= lw($day) ?> 마감 · 다음 거래일 감시 <?= count($screen) ?>종목
 · <b>과반 상승 <?= $counts['accepted'] ?></b> · 미통과 <?= $known-$counts['accepted'] ?> · 미확정 <?= count($screen)-$known ?></div>
<p>추적 <?= $counts['tracked'] ?>종목 중 <?= $counts['known'] ?>종목 판정 · WICS 중분류 · <?= lw($counts['provider']) ?> 시세
 · 기록 <?= lw(gmdate('Y-m-d H:i',$signals['recorded']+32400)) ?> (서울)
<?php if ($counts['groupsMissing']): ?> · 구성표 미수신 <?= $counts['groupsMissing'] ?>개<?php endif ?></p>
<p>코스피 <?= lwPct($signals['indices']['KS']??null) ?> · 코스닥 <?= lwPct($signals['indices']['KQ']??null) ?> · 아래 종목 목록에서 업종 순위와 지수 대비 차이를 볼 수 있습니다.</p>
<?php else: ?><p>이 마감일의 업종 기록이 없습니다. 미확정은 미통과로 세지 않습니다.</p><?php endif ?>
<?php if ($pair): ?>
<p>누적 비교 완료 <?= $pair['done'] ?>건 · 과반 상승 매수 <?= $pair['accepted'] ?>건 · 현금 <?= $pair['done']-$pair['accepted'] ?>건
 · 진행 <?= $pair['pending'] ?>건 · 업종 미확정 <?= $pair['unclassified'] ?>건 · 결과 미확정 <?= $pair['unknown'] ?>건 · 재구성 제외 <?= $pair['reconstructed'] ?>건</p>
<?php if ($pair['retry']): ?><p class="note">분봉 재조회가 남은 임시 집계입니다.</p><?php endif ?>
<div class="board-table"><table aria-label="업종 과반 상승 모의매매 성과">
<thead><tr><th>청산 방식</th><th>기존</th><th>과반 상승</th><th>차이</th><th>과반 상승 매수 건만</th></tr></thead>
<tbody><?php foreach (['active'=>'−5% / +10%','hold'=>'5거래일 보유'] as $side=>$label): $m=$pair['metrics'][$side]; ?>
<tr><td><?= $label ?></td><td><?= lwPct($m['base']) ?></td><td><?= lwPct($m['filtered']) ?></td>
<td><?= $m['delta']===null?'—':sprintf('%+.2f%%p',$m['delta']) ?></td><td><?= lwPct($m['entered']) ?></td></tr>
<?php endforeach ?></tbody></table></div>
<?php if (!$pair['done']): ?><p>매수 다음 5거래일이 끝난 비교 가능 거래가 아직 없습니다.</p><?php endif ?>
<?php if ($pair['trades']): ?>
<details><summary>매수일별 업종 판정과 청산 결과</summary>
<div class="board-table"><table aria-label="업종별 매수 기록"><thead><tr><th>종목</th><th>매수일</th><th>판정 기준일</th><th>동료 상승</th><th>과반 방식</th><th>기존 손익절</th><th>기존 5일</th><th>업종</th><th>거래대금 순위</th><th>상승률 순위</th><th>지수 대비</th></tr></thead>
<tbody><?php foreach (array_reverse($pair['trades']) as $t): ?>
<tr><td><?= lw($t['name']) ?><small><?= lw($t['symbol']) ?></small></td><td><?= lw($t['day']) ?></td><td><?= lw($t['prior']??'—') ?></td>
<td><?= $t['pass']===null?'미확정':$t['up'].' / '.$t['peers'] ?></td><td><?= $t['pass']===null?'제외':($t['pass']?'동일 매수':'현금') ?>
<small><?= match($t['state']){'pending'=>'진행 중','done'=>'완료',default=>'결과 미확정'} ?></small></td>
<td><?= lwPct($t['active']??null) ?></td><td><?= lwPct($t['hold']??null) ?></td>
<td><?= lw($t['group']??'—') ?></td>
<?php foreach (['amountRank','gainRank'] as $key): ?><td><?= $t[$key]===null?'—':$t[$key].'/'.$t['n'] ?></td><?php endforeach ?>
<td><?= $t['excess']===null?'—':sprintf('%+.2f%%p',$t['excess']) ?></td></tr>
<?php endforeach ?></tbody></table></div></details>
<?php endif ?>
<?php else: ?><p>이 날짜의 비교 집계가 없습니다.</p><?php endif ?>
<details><summary>판정과 수익률 계산 방법</summary>
<p>매수 전 거래일에 본인을 제외한 같은 업종 동료가 5개 이상이고 절반을 초과해 올랐을 때만 동일한 모의매수를 반영합니다. 정확히 절반이면 현금입니다. 업종 자료가 없거나 매수일 09시 이후 기록된 건은 양쪽에서 제외합니다.</p>
<p>기존과 과반 상승은 같은 완료 건수를 분모로 사용합니다. 과반 미달 시 0%로 계산하며 마지막 열은 통과한 매수만의 평균입니다. 매수가·청산가·비용은 기존 모의매매 기록과 같습니다. 실제 주문은 없습니다.</p>
<p>순위는 TOP500 밖을 포함한 업종 내 거래 종목 기준으로 동률은 공동 순위입니다. 거래대금과 상승률 순위, 소속 시장 지수 대비 등락률 차이는 참고용입니다. 지수가 하락한 날에만 방어 여부를 표시합니다. 네이버 마감 자료는 KRX 확정치와 다를 수 있습니다.</p>
</details></details>
