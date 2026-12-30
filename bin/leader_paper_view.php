<?php
declare(strict_types=1);
use ChartEntryLab\LeaderPaperStore;

if (!isset($report['results'])) { http_response_code(404); exit; }

function lpTime(?int $minute): string
{
    return $minute===null?'':sprintf(' %02d:%02d',intdiv($minute,60),$minute%60);
}
function lpExit(?array $exit): string
{
    if (!$exit) return '—';
    $title=['target'=>'익절','stop'=>'손절','tie'=>'손절 우선 · 순서 미확정','close'=>'5일 종가'][$exit['reason']];
    return lw($title).' '.lwPct($exit['net']).'<small>'.lw($exit['day']).lpTime($exit['minute']).
        ' · '.lw(rtrim(rtrim(number_format($exit['price'],2),'0'),'.')).'원</small>';
}
$simulation=null;
$simPath=LeaderPaperStore::path(LeaderPaperStore::folder(),$day);
$notice='이 날짜의 모의매매 기록이 없습니다. 첫 비교는 도입 후 한국 시장 마감 작업에서 시작합니다.';
if (is_file($simPath)) {
    try {
        $saved=LeaderPaperStore::read($simPath);
        if ($saved['source']!==hash_file('sha256',$folder.'/'.$day.'.json')) throw new RuntimeException();
        $simulation=$saved;
    } catch (Throwable $e) {
        $notice='모의매매 기록과 마감 자료의 무결성을 확인할 수 없습니다.';
    }
}
?>
<details class="guide stats m15" open id="leader-m15">
<summary><b>15분 유지 모의매매</b> · −5% 손절 / +10% 익절 vs 5거래일 보유</summary>
<p>전날 5일선 위 0~5% · 첫 돌파부터 15분 연속 기준봉 고가 위에서 마감 · 다음 거래 분 시가 매수</p>
<?php if (!$simulation): ?>
<p class="note"><?= lw($notice) ?></p>
<?php else: $s=$simulation['results']; ?>
<p><?= lw($simulation['start']) ?> ~ <?= lw($day) ?> · 오늘 대상 <?= $simulation['eligible'] ?> · 돌파 <?= $simulation['cross'] ?> · 신규 진입 <?= count($simulation['new']) ?>건</p>
<div class="summary">누적 비교 완료 <b><?= $s['done'] ?>건</b> · 진행 <?= $s['pending'] ?>건 · 미확정 <?= $s['unknown'] ?>건
<?php if ($s['reconstructed']): ?> · 재구성 제외 <?= $s['reconstructed'] ?>건<?php endif ?>
 · 평균 차이(손익절 − 보유) <b><?= $s['delta']===null?'—':sprintf('%+.2f%%p',$s['delta']) ?></b></div>
<?php if ($simulation['gap']): ?><p class="note">직전 마감 또는 모의매매 기록에 공백이 있습니다. 보유 중 공백을 지난 건은 미확정입니다.</p><?php endif ?>
<?php if ($simulation['lateBase']): ?><p class="note">전날 명부가 오늘 장 시작 이후 재구성되어 오늘 진입분은 누적 비교에서 제외합니다.</p><?php endif ?>
<?php if ($simulation['provider']==='credentials'): ?><p class="note">토스 분봉 인증이 필요합니다. 예약을 실행하는 Windows 사용자로 1회 등록해 주세요.</p><?php endif ?>
<?php if (!empty($simulation['rejected'])): ?>
<details open><summary>첫 돌파 후 15분 유지 실패 <?= count($simulation['rejected']) ?>건</summary>
<?php foreach ($simulation['rejected'] as $stock=>$r): ?>
<p><?= lw($r['name'].' ('.$stock.')') ?> · 첫 돌파<?= lpTime($r['first']) ?> · 기준선 <?= number_format($r['level']) ?>원
 · <?= lpTime($r['failed']) ?> <?= $r['close']===null?'거래량 0':'분 종가 '.number_format($r['close']).'원, 기준선 이하' ?> · 미진입</p>
<?php if (isset($r['regularHash'])): ?>
<p class="note">토스 분봉과 KRX 일봉 불일치 · KRX와 시고저종이 일치한 네이버 정규장 분봉으로 대조했습니다.
토스에서도 같은 시각에 기준선 이하로 마감해 미진입만 기록했습니다.</p>
<?php endif ?>
<?php if (isset($r['dailyClose'])): ?>
<p class="note">종가 대조 미확정 · 토스 마지막 거래 분<?= lpTime($r['last']) ?> <?= number_format($r['lastClose']) ?>원
 · 이후<?= lpTime($r['end']) ?>까지 거래량 0 · 저장 일봉 <?= number_format($r['dailyClose']) ?>원. 앞서 확인한 미진입만 기록했습니다.</p>
<?php endif ?>
<?php endforeach ?>
</details>
<?php endif ?>
<?php if ($simulation['issues']): ?>
<details><summary>오늘 자료 확인 필요 <?= count($simulation['issues']) ?>건 · 진입 판정 보류 또는 보유 중 일봉 사용</summary>
<?php foreach ($simulation['issues'] as $stock=>$issue): ?><p><?= lw($stock.' · '.$issue) ?></p><?php endforeach ?>
</details>
<?php endif ?>
<?php if ($simulation['unresolvedDays']): ?><p>자료 공백 또는 불일치가 있었던 마감 <?= $simulation['unresolvedDays'] ?>일 · 마감일을 선택하면 상세 사유를 볼 수 있습니다.</p><?php endif ?>
<div class="board-table"><table aria-label="15분 모의매매 누적 비교">
<thead><tr><th>청산 방식</th><th>평균</th><th>중앙값</th><th>이익 비율</th><th>최악</th></tr></thead>
<tbody>
<?php foreach (['active'=>'−5% / +10%','hold'=>'5거래일 보유'] as $type=>$label): $metric=$s[$type]; ?>
<tr><td><?= $label ?></td><td><?= lwPct($metric['mean']) ?></td><td><?= lwPct($metric['median']) ?></td>
<td><?= lwRatio($metric['positive'],$s['done']) ?></td><td><?= lwPct($metric['worst']) ?></td></tr>
<?php endforeach ?>
</tbody></table></div>
<?php if (!$s['done']): ?><p>두 방식 모두 매수일 다음 5거래일이 끝난 건부터 비교합니다.</p><?php endif ?>
<?php if ($simulation['book']): ?>
<details open><summary>진입·청산 기록 <?= count($simulation['book']) ?>건 · 최근순</summary>
<div class="board-table"><table aria-label="15분 모의매매 종목별 기록">
<thead><tr><th>종목</th><th>진입 봉 종료 · 매수가</th><th>손절 / 익절선</th><th>손익절 결과</th><th>5일 보유 결과</th><th>상태</th></tr></thead>
<tbody>
<?php foreach (array_reverse($simulation['book']) as $trade): ?>
<tr><td><?= lw($trade['name']) ?><small><?= lw($trade['symbol']) ?> · 기준봉 <?= lw($trade['anchor']) ?> · <?= (int)$trade['rank'] ?>위</small></td>
<td><?= lw($trade['day']).lpTime($trade['minute']) ?><small><?= number_format($trade['entry']) ?>원 · 돌파선 <?= number_format($trade['level']) ?>원</small></td>
<td><?= number_format(.95*$trade['entry'],2) ?> / <?= number_format(1.1*$trade['entry'],2) ?></td>
<td><?= lpExit($trade['active']) ?></td><td><?= lpExit($trade['hold']) ?></td>
<td><?= match ($trade['state']) {'done'=>'완료','pending'=>'진행 '.$trade['age'].'/5',default=>'미확정 · '.lw($trade['issue'])} ?>
<?php if (!empty($trade['reconstructed'])): ?><small>재구성 · 비교 제외</small><?php endif ?>
<?php if ($trade['dailyOnly']): ?><small>일봉 사용 <?= lw(implode(', ',$trade['dailyOnly'])) ?></small><?php endif ?></td></tr>
<?php endforeach ?>
</tbody></table></div></details>
<?php endif ?>
<?php endif ?>
<p>마감 후 토스 1분봉 재생 · 실제 주문 없음 · 매수와 매도에 각각 비용 0.10%, 슬리피지 0.05% 가정 · 동일 금액 기준 건당 순수익률</p>
<p>손익절선에 닿지 않으면 5거래일째 종가로 정리합니다. 같은 봉에서 순서가 불명확하면 손절 우선입니다. 시간은 서울 기준 봉 종료 시각입니다.</p>
</details>
