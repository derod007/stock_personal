<?php
declare(strict_types=1);
require_once __DIR__.'/TrendStore.php';

function trend_comparison_panel(string $dir): void
{
    $files = TrendStore::files($dir);
    if (!$files) {
        echo '<p class="scan__meta">5거래일 비교 · 첫 마감 저장을 기다리고 있습니다.</p>';
        return;
    }
    $totals = array_fill_keys(array_keys(TrendResearch::GROUPS),
        ['filled'=>0,'stop'=>0,'target'=>0,'none'=>0,'unknown'=>0,'pending'=>0,'net'=>0.0]);
    $recent = [];
    $errors = 0;
    foreach ($files as $file) {
        try {
            $record = TrendStore::load($file);
            $results = [];
            foreach ($record['picks'] as $s=>$p) {
                $results[$s] = TrendResearch::outcome($p, $record['days'], $record['bars'][$s] ?? []);
            }
            foreach (TrendResearch::GROUPS as $key=>$label) {
                foreach ($record['groups'][$key] as $s) {
                    $r = $results[$s];
                    if (isset($r['net'])) {
                        $totals[$key]['filled']++;
                        $totals[$key]['net'] += $r['net'];
                        if ($r['status'] === '손절') $totals[$key]['stop']++;
                        if ($r['status'] === '목표') $totals[$key]['target']++;
                    } else {
                        $field = match ($r['status']) {
                            '관찰 중'=>'pending', '미진입'=>'none', default=>'unknown'
                        };
                        $totals[$key][$field]++;
                    }
                }
            }
            if (count($recent) < 10) $recent[] = [$record, $results];
        } catch (Throwable $e) {
            $errors++;
        }
    }
    $h = 'paper_esc';
    ?>
    <details class="trend-comparison">
      <summary><strong>마감 상위 3개 · 5거래일 비교</strong> · <?= count($files)-$errors ?>일 저장
        <?php foreach (TrendResearch::GROUPS as $key=>$label):
            $t = $totals[$key]; ?>
          · <?= $label ?> <?= $t['filled'] ? sprintf('%+.2f%%', $t['net']/$t['filled']) : '—' ?> (<?= $t['filled'] ?>건)
        <?php endforeach; ?>
      </summary>
      <?php if ($errors): ?><p role="alert">읽을 수 없는 기록 <?= $errors ?>개는 제외했습니다.</p><?php endif; ?>
      <p>마감 거래대금 TOP100에서 지정가 계획을 뺀 관찰 후보와 연구 후보를 각각 최대 3개씩 고정합니다.
        두 그룹에 겹치는 종목은 양쪽에 집계합니다. 장중 조회 결과와 다를 수 있습니다.</p>
      <div class="scan-table-wrap"><table class="scan-table">
        <thead><tr><th>목록</th><th>비용 후 평균</th><th>가상 체결</th><th>손절률</th><th>목표 도달</th><th>미진입</th><th>관찰 중</th><th>미확정</th></tr></thead>
        <tbody><?php foreach (TrendResearch::GROUPS as $key=>$label): $t=$totals[$key]; $n=$t['filled']; ?>
          <tr><th><?= $label ?></th><td><?= $n ? sprintf('%+.2f%%',$t['net']/$n) : '—' ?></td>
            <td><?= $n ?></td><td><?= $n ? sprintf('%.1f%%',100*$t['stop']/$n) : '—' ?></td>
            <td><?= $t['target'] ?></td><td><?= $t['none'] ?></td><td><?= $t['pending'] ?></td><td><?= $t['unknown'] ?></td></tr>
        <?php endforeach; ?></tbody>
      </table></div>
      <p class="scan__meta">다음 거래일부터 5거래일 동안 진입 구간 첫 접촉을 가정합니다. 손절·목표에 닿지 않으면 5일째 종가로 종료합니다.
        양방향 수수료 각 0.015%, 매도세 0.20%, 매수 한도 내 및 손절·기간 종료 시 슬리피지 0.05% 가정.
        결측·순서 불명은 미확정입니다. 평균과 손절률은 5일이 지난 가상 체결 건만 사용하며 실제 계좌 수익률과 다릅니다.</p>
      <strong>최근 마감 기록 · 최대 10일</strong>
      <?php foreach ($recent as [$day, $results]): ?>
        <details>
          <summary><?= $h($day['day']) ?> · <?= count($day['days']) ?>/5거래일 · 기존 <?= count($day['groups']['baseline']) ?>개 / 연구 <?= count($day['groups']['research']) ?>개</summary>
          <div class="scan-table-wrap"><table class="scan-table">
          <thead><tr><th>목록</th><th>종목</th><th>진입 구간</th><th>손절</th><th>목표</th><th>관찰 결과</th><th>비용 후</th></tr></thead>
          <tbody><?php foreach (TrendResearch::GROUPS as $key=>$label):
            foreach ($day['groups'][$key] as $rank=>$symbol):
                $p = $day['picks'][$symbol]; $r = $results[$symbol]; ?>
            <tr><td><?= $label ?> <?= $rank+1 ?></td><th><?= $h($p['name'] ?? $symbol) ?><br><?= $h($symbol) ?></th>
              <td><?= $h(paper_number($p['low'])) ?> ~ <?= $h(paper_number($p['high'])) ?></td>
              <td><?= $h(paper_number($p['stop'])) ?></td><td><?= $h(paper_number($p['target'])) ?></td>
              <td><?= $h($r['status']) ?><?php if (isset($r['buy_day'])): ?><br><?= $h($r['buy_day'].' → '.$r['sell_day']) ?><?php endif; ?></td>
              <td><?= isset($r['net']) ? sprintf('%+.2f%%',$r['net']) : '—' ?></td></tr>
          <?php endforeach; endforeach; ?></tbody></table></div>
        </details>
      <?php endforeach; ?>
    </details>
    <?php
}
