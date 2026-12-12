<?php
declare(strict_types=1);
require_once __DIR__.'/TrendResearch.php';

/** Read the interactive scan's presentation fields without changing its signals. */
function trend_scan_rows(array $rows): array
{
    $picks = [];
    foreach ($rows as $row) {
        $trend = $row['trend_context'] ?? [];
        if (empty($row['ok']) || ($trend['daily'] ?? null) !== 'up' || ($trend['weekly'] ?? null) === 'down') {
            continue;
        }
        $view = $row['entry_view'] ?? [];
        $confirmed = !empty($view['confirmed']);
        $plan = $confirmed ? ($row['order_plan'] ?? []) : ($row['entry_candidate'] ?? []);
        if (!$confirmed && !in_array($view['tier'] ?? 0, [2, 3], true)) {
            continue;
        }
        $low = $confirmed ? ($plan['entry'] ?? null) : ($plan['low'] ?? null);
        $high = $confirmed ? $low : ($plan['high'] ?? null);
        $stop = $plan['stop'] ?? null;
        $target = $plan['target'] ?? null;
        $price = $row['price'] ?? null;
        foreach ([$low, $high, $stop, $target, $price] as $value) {
            if (!is_numeric($value) || !is_finite((float) $value) || $value <= 0) {
                continue 2;
            }
        }
        if (!($stop < $low && $low <= $high && $high < $target && $stop < $price && $price < $target)) {
            continue;
        }
        $reviewPrice = min($high, max($low, $price));
        $reviewRisk = $reviewPrice - $stop;
        $picks[] = [
            'row' => $row, 'confirmed' => $confirmed, 'low' => $low, 'high' => $high,
            'stop' => $stop, 'target' => $target,
            'review_price' => $reviewPrice,
            'review_rr' => ($target - $reviewPrice) / $reviewRisk,
            'distance' => abs($price - $reviewPrice) / $price * 100,
            'review_stop_width' => $reviewRisk / $reviewPrice * 100,
            'stop_width_low' => ($low - $stop) / $low * 100,
            'stop_width_high' => ($high - $stop) / $high * 100,
        ];
    }
    usort($picks, static fn(array $a, array $b): int =>
        ($b['confirmed'] <=> $a['confirmed'])
        ?: (($b['review_rr'] >= 1.5) <=> ($a['review_rr'] >= 1.5))
        ?: ($a['distance'] <=> $b['distance'])
        ?: ($a['review_stop_width'] <=> $b['review_stop_width'])
        ?: (($a['row']['amount_rank'] ?? PHP_INT_MAX) <=> ($b['row']['amount_rank'] ?? PHP_INT_MAX))
    );
    return $picks;
}

function trend_scan_panel(array $report, string $query): void
{
    require_once __DIR__.'/TrendComparisonPanel.php';
    trend_comparison_panel(TrendResearch::folder());
    if (empty($report['ok'])) {
        echo '<p role="alert">거래대금 목록을 가져오지 못했습니다. 새로고침으로 다시 조회하세요.</p>';
        return;
    }
    $rows = trend_scan_rows($report['rows'] ?? []);
    $confirmed = count(array_filter($rows, static fn(array $pick): bool => $pick['confirmed']));
    $waiting = count($rows) - $confirmed;
    $research = TrendResearch::groups($rows)['research'];
    $summary = $report['summary'] ?? [];
    $h = 'paper_esc';
    $num = 'paper_number';
    ?>
    <p class="scan__meta">코스피·코스닥 거래대금 상위 <?= $h($summary['total'] ?? 0) ?>개
      · 평가 <?= $h($summary['scored'] ?? 0) ?>개 · 평가 불가 <?= $h($summary['errors'] ?? 0) ?>개
      · 조회 <?= $h($report['fetched_at'] ?? '미확인') ?> (한국 시간)</p>
    <p>완료 일봉의 종가가 20일선 위이고 20일선이 5거래일 전보다 0.2% 넘게 상승한 종목을 찾습니다.
      주봉 하락은 제외합니다. 가격은 기존 스캔의 눌림 구간 또는 확인된 지정가 계획을 사용합니다.</p>
    <p><strong>지정가 계획 <?= $confirmed ?>개 · 관찰 후보 <?= $waiting ?>개</strong></p>
    <p class="scan__meta"><strong>연구 후보 <?= count($research) ?>개</strong> · 관찰 후보 중 검토 가격 기준 손절폭 3~8%, 거리 0% 초과~3% 이하입니다.
      기존 순서를 유지하며 이미 구간 안에 있는 종목은 제외합니다. 마감 비교는 거래대금 상위 100개 기준입니다.</p>
    <?php if ($rows === []): ?>
      <p>상승 추세와 유효한 가격 조건을 함께 충족한 종목이 없습니다.</p>
      <?php return; ?>
    <?php endif; ?>
    <p class="scan__meta">검토 가격은 지정가 계획의 진입가, 또는 관찰 구간에서 조회가와 가장 가까운 가격입니다.
      각 목록은 손익비 1.5배 이상을 우선하고, 거리가 가까운 순으로 정렬합니다. 거리가 같으면 검토 가격 기준 손절폭이 좁은 종목이 먼저입니다.</p>
    <div class="scan-table-wrap" role="region" tabindex="0" aria-label="상승추세 종목 가격 계획">
      <table class="scan-table">
        <thead><tr><th scope="col">종목 / 거래대금 순위</th><th scope="col">상태</th><th scope="col">조회가</th>
          <th scope="col">진입가 / 관심 구간</th><th scope="col">손절 기준가</th><th scope="col">익절 목표가</th>
          <th scope="col">검토 가격<br>조회가와 거리</th><th scope="col">검토 손익비<br>비용 전</th><th scope="col">손절폭<br>진입가 기준</th>
          <th scope="col">추세 / 분석 기준</th></tr></thead>
        <?php foreach (['지정가 계획'=>true, '연구 후보'=>null, '관찰 후보'=>false] as $title=>$isConfirmed): ?>
          <?php
            $group = $isConfirmed === null ? $research : array_filter($rows, static fn(array $pick): bool => $pick['confirmed'] === $isConfirmed);
            if ($group === []) continue;
          ?>
        <tbody>
        <tr><th scope="rowgroup" colspan="10"><?= $title ?></th></tr>
        <?php foreach ($group as $pick): ?>
          <?php
            $row = $pick['row'];
            $status = $pick['confirmed'] ? '패턴 확인 · 지정가 검토' : match ($row['entry_status'] ?? '') {
                'rejected_rr' => '반등 확인 · 손익비 부족',
                'await_confirmation' => '반등 확인 대기',
                default => '관찰 · 진입 확인 대기',
            };
          ?>
          <tr>
            <th scope="row"><a href="?<?= $h($query . '&symbol=' . rawurlencode((string) ($row['yahoo'] ?? ''))) ?>"><?= $h($row['name'] ?? $row['yahoo'] ?? '—') ?></a>
              <br><small><?= $h($row['yahoo'] ?? '') ?> · <?= $h($row['amount_rank'] ?? '—') ?>위</small></th>
            <td><strong><?= $h($status) ?></strong><br>
              <small><?= $h($row['entry_view']['note'] ?? '') ?></small></td>
            <td class="mono"><?= $h($num($row['price'])) ?></td>
            <td class="mono"><?= $h($num($pick['low'])) ?><?= $pick['low'] == $pick['high'] ? '' : ' ~ ' . $h($num($pick['high'])) ?></td>
            <td class="mono"><?= $h($num($pick['stop'])) ?></td>
            <td class="mono"><?= $h($num($pick['target'])) ?></td>
            <td class="mono"><?= $h($num($pick['review_price'])) ?><br><small><?= sprintf('%.2F%%', $pick['distance']) ?></small></td>
            <td class="mono"><?= $h($num($pick['review_rr'])) ?>배</td>
            <td class="mono"><?= sprintf('%.1F%%', $pick['stop_width_low']) ?><?= $pick['low'] == $pick['high'] ? '' : sprintf(' ~ %.1F%%', $pick['stop_width_high']) ?><?php if ($isConfirmed === null): ?><br><small>검토 기준 <?= sprintf('%.2F%%', $pick['review_stop_width']) ?></small><?php endif; ?></td>
            <td><?= $h($row['trend_context']['label'] ?? '일봉 상승') ?><br>
              <small><?= $h($row['analysis_note'] ?? '') ?></small></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
        <?php endforeach; ?>
      </table>
    </div>
    <p class="scan__meta">관찰 가격은 눌림 시나리오입니다. 지정가 계획도 시세 확인과 체결 여부에 따라 달라집니다.</p>
    <?php
}
