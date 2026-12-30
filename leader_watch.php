<?php
declare(strict_types=1);
require __DIR__.'/bin/bootstrap.php';
require __DIR__.'/bin/type1/Store.php';
require __DIR__.'/bin/type1/Tracker.php';

use ChartEntryLab\{LeaderBoard,LeaderWatch,LeaderResults,LeaderUniverse,YahooChartClient};
use ChartEntryLab\Type1Scan\Store;

function lw(mixed $s): string { return htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
function lwGroup(string $status): string
{
    return match ($status) {
        '신규 기준봉'=>'new','관심'=>'watch','돌파 임박'=>'near',
        '종가 돌파','장중 돌파 후 밀림'=>'hit',
        default=>'other',
    };
}
function lwLine(array $r): string
{
    $prices = $r['closes'];
    $min = min(min($prices), $r['high']);
    $span = max(1,max(max($prices),$r['high'])-$min);
    $y = static fn($p)=>round(29-25*($p-$min)/$span,1);
    $points = [];
    foreach ($prices as $i=>$p) $points[] = round(2+$i*94/max(count($prices)-1,1),1).','.$y($p);
    $last = end($points);
    [$cx,$cy] = explode(',',$last);
    return '<svg width="98" height="33" role="img" aria-label="기준봉 이후 종가, 점선은 기준봉 고가">'.
        '<path stroke="#9098a4" stroke-dasharray="3 3" d="M0 '.$y($r['high']).'h98"/>'.
        '<polyline fill="none" stroke="currentColor" stroke-width="1.7" points="'.implode(' ',$points).'"/>'.
        '<circle fill="currentColor" cx="'.$cx.'" cy="'.$cy.'" r="2"/></svg>';
}

$legacy = ($_GET['legacy']??'')==='1';
$folder = $legacy ? LeaderBoard::folder() : LeaderUniverse::folder();
$limit = $legacy ? 100 : 500;
$files = glob($folder.'/????-??-??.json') ?: [];
$dates = array_reverse(array_map(static fn($p)=>basename($p,'.json'),$files));
$day = $_GET['day'] ?? ($dates[0] ?? '');
$report = null;
$error = null;
try {
    if ($dates) {
        if (!in_array($day,$dates,true)) throw new RuntimeException();
        $report = $legacy ? LeaderBoard::read($folder.'/'.$day.'.json') : LeaderUniverse::read($folder.'/'.$day.'.json');
    }
} catch (Throwable $e) {
    $error = '선택한 날짜의 저장본을 확인할 수 없습니다.';
}
$rows = $report['rows'] ?? [];
$groups = ['all'=>'전체','near'=>'돌파 임박','watch'=>'관심','new'=>'신규 기준봉','hit'=>'당일 돌파','other'=>'그 외 추적'];
$order = array_flip(array_keys($groups));
uasort($rows,static fn($a,$b)=>[$order[lwGroup($a['status'])],abs($a['distance']),$a['symbol']]
    <=> [$order[lwGroup($b['status'])],abs($b['distance']),$b['symbol']]);
$counts = array_count_values(array_map(static fn($r)=>lwGroup($r['status']),$rows));
$counts['all'] = count($rows);
$outside = count(array_filter($rows,static fn($r)=>$r['todayRank']===null));
$latest = glob(Store::folder().'/snapshot-????-??-??.json') ?: [];
$lastScan = $latest ? substr(basename(end($latest)),9,10) : '';
$now = time();
$today = gmdate('Y-m-d',$now+32400);
$canCheck = $report && $day === $dates[0] && $day === $lastScan && $day < $today
    && strtotime($today)-strtotime($day) <= 7*86400;
$check = $_POST['check'] ?? '';
$notice = null;
if ($canCheck && is_string($check) && isset($rows[$check]) && $rows[$check]['age'] < LeaderWatch::LIFE
    && preg_match('/^[0-9][0-9A-Z]{5}\.(KS|KQ)$/D',$check)) {
    try {
        if ($now < strtotime($today.' 09:05:00 +0900')) throw new RuntimeException();
        $client = new YahooChartClient($folder.'/intraday');
        $bars = $client->fetch($check,'5d','5m',useCache:false);
        $result = LeaderWatch::intraday($bars,$rows[$check]['high'],$today,$now);
        $notice = $today.' '.$rows[$check]['name'].' · '.$result['time'].' 마감 5분봉 '.number_format($result['close']).'원 · '.
            ($result['hit'] ? '첫 종가 돌파 '.$result['hit'] : '해당 시각까지 돌파 미확인').
            ($result['partial'] ? ' · 이후 5분봉 미확정' : '');
    } catch (Throwable $e) {
        $notice = $today.' '.$rows[$check]['name'].' · 장 시작 전이거나 완료 5분봉이 부족합니다. 돌파 여부 미확정';
    }
}
?>
<!doctype html>
<html lang="ko"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>주도주 돌파 · 노라무</title>
<link rel="stylesheet" href="assets/app.css"><link rel="stylesheet" href="assets/leader_watch.css"></head>
<body><main class="shell shell--wide board">
<nav class="tabs" aria-label="화면">
<a class="tabs__link" href="index.php">차트</a><a class="tabs__link" href="index.php?scan=kr_amount">거래대금 스캔</a>
<a class="tabs__link" href="index.php?scan=kr_trend">상승추세 스캔</a><a class="tabs__link is-active" href="leader_watch.php" aria-current="page">주도주 돌파</a>
<a class="tabs__link" href="swing_research.php">스윙 연구</a><a class="tabs__link" href="paper.php">모의 계좌</a></nav>
<header><div><span class="eyebrow">국내 주식 · 관찰 전용</span><h1>주도주 돌파</h1>
<p>거래대금 상위 <?= $limit ?>위에서 강한 양봉이 나온 뒤 15거래일 동안 추적합니다.</p>
<a class="switch" href="<?= $legacy?'leader_watch.php':'leader_watch.php?legacy=1' ?>"><?= $legacy?'TOP500 관찰로 돌아가기':'이전 TOP100 저장본 보기' ?></a></div>
<?php if ($dates): ?><form method="get"><label for="day">마감일</label>
<?php if ($legacy): ?><input type="hidden" name="legacy" value="1"><?php endif ?>
<select id="day" name="day"><?php foreach ($dates as $d): ?><option <?= $day===$d?'selected':'' ?>><?= lw($d) ?></option><?php endforeach ?></select>
<button>보기</button></form><?php endif ?></header>
<?php if (!$report): ?>
<p class="note"><?= lw($error ?? '첫 관찰 자료를 기다리고 있습니다. 마감 작업이 끝나면 이곳에 표시됩니다.') ?></p>
<?php else: ?>
<?php if (!$legacy && $lastScan > $dates[0]): ?><p class="note">최근 마감 <?= lw($lastScan) ?>의 TOP500 결과가 아직 없습니다. KRX 양 시장 일봉이 확인되면 예약 실행에서 누락된 날짜부터 복구합니다. 아래는 <?= lw($day) ?> 저장본입니다.</p><?php endif ?>
<div class="summary"><b><?= lw($day) ?> 마감 · <?= $legacy?'이전 TOP100':'TOP500' ?></b> · 기준봉 <?= $report['anchors'] ?>종목 중 <?= count($rows) ?>종목 표시 · 현재 <?= $limit ?>위 밖 <?= $outside ?>종목 · 추적 미확정 <?= $report['anchors']-count($rows) ?>종목</div>
<?php if (!$legacy): ?>
<?php if ($report['gap']): ?><p class="note">직전 관찰 저장이 빠졌습니다. 공백을 지나는 진행 중 성과는 미확정입니다.</p><?php endif ?>
<?php require __DIR__.'/bin/leader_results_view.php'; ?>
<?php (static function () use ($report,$folder,$day) {
    require __DIR__.'/bin/leader_paper_view.php';
})(); ?>
<?php $industryRows=(static function () use ($report,$day) {
    require __DIR__.'/bin/leader_industry_view.php';
    return $industryRows;
})(); ?>
<?php endif ?>
<details class="guide"><summary>선정 기준과 5분봉 확인 방법</summary>
<p>기준봉은 마감 스캔 <?= $limit ?>위 이내에서 시가 대비 종가가 8% 이상 오르고 거래량이 직전 20거래일 평균의 3배 이상인 날입니다. 같은 종목은 가장 최근 기준봉으로 갱신합니다.</p>
<p>3~15거래일째 종가가 5일선 위 0~5%에 있고 최근 3일 평균 거래량이 기준봉의 50% 이하면 관심, 고가까지 5% 이내면 돌파 임박입니다. 거리는 종가에서 기준봉 고가까지 필요한 변화율입니다. 점선은 기준봉 고가입니다.</p>
<p>첫 종가 돌파와 당일 장중에만 넘고 밀린 경우를 구분합니다. 최신 마감 이후 개별 조회로 당일 정규장 5분봉 종가의 첫 돌파를 확인할 수 있습니다. 조회 시세는 지연될 수 있습니다.</p>
<p><?= $legacy?'마감 순위의 거래일은 제공처에서 별도 확인되지 않습니다.':($report['market']['source']==='KRX'?'선택일 순위와 일봉은 KRX 원자료입니다.':'선택일은 다음 금융 순위와 네이버 마감 일봉입니다. 다음 순위의 날짜는 별도로 확인되지 않습니다.') ?>
관찰용 가설이며 뉴스·프로그램 수급을 반영하지 않습니다. 매수 추천이나 계좌 주문은 없습니다.</p></details>
<?php if ($report['corrected']): ?>
<details class="guide" id="codes"><summary>종목코드 정정 <?= count($report['corrected']) ?>개 · <?= lw(implode(', ',array_column($report['corrected'],'name'))) ?></summary>
<p>이전 스캔의 잘못된 코드는 원본에 남겨 두고 이 화면에서만 정정 후 다시 조회했습니다. 아래는 해당 기간 TOP100에서 확인한 마지막 유효 봉입니다.</p>
<?php foreach ($report['corrected'] as $sym=>$info): $v=end($info['days']); ?>
<div data-code="<?= lw($info['name'].' '.$info['old'].' '.$sym) ?>"><b><?= lw($info['name'].' · '.$info['old'].' → ') ?><a href="index.php?symbol=<?= rawurlencode($sym) ?>"><?= lw($sym) ?></a></b> · <?= $v ? lw(array_key_last($info['days'])).' · '.number_format($v['close']).'원 · '.($v['source']==='naver_daily'?'네이버':'Yahoo') : '가격 미확정' ?>
<?= isset($v['multiple']) ? sprintf(' · 시가 대비 %+.2f%% · 거래량 %.2f배',$v['body'],$v['multiple']) : ' · 기준봉 판단 미확정' ?>
 · <?= isset($rows[$sym])?'관찰 목록 포함':'관찰 목록 미포함' ?></div>
<?php endforeach ?></details>
<?php endif ?>
<?php if ($report['issues'] || $report['missing']): ?>
<details class="guide"><summary>자료 확인이 필요한 종목·일 <?= count($report['issues']) ?>건 · 누락 마감 <?= count($report['missing']) ?>일</summary>
<?= lw(implode(', ',$report['missing'])) ?>
<?php foreach ($report['issues'] as $issue): ?><div><?= lw(implode(' · ',$issue)) ?></div><?php endforeach ?></details>
<?php endif ?>
<?php if ($notice): ?><p class="note" role="status"><?= lw($notice) ?></p><?php endif ?>
<?php if (!$legacy): $bands=array_count_values(array_column($rows,'band')); ?>
<div class="filters bands" aria-label="기준봉 당시 거래대금 순위">
<strong>기준봉 당시 순위</strong>
<button type="button" data-band="all" aria-pressed="true">전체 <b><?= count($rows) ?></b></button>
<?php foreach (LeaderResults::BANDS as $id=>$label): ?>
<button type="button" data-band="<?= $id ?>" aria-pressed="false"><?= $label ?> · <?= LeaderResults::RANGES[$id] ?> <b><?= $bands[$id]??0 ?></b></button>
<?php endforeach ?></div>
<?php endif ?>
<div class="filters" aria-label="상태 필터">
<?php foreach ($groups as $id=>$label): ?><button type="button" data-filter="<?= $id ?>" aria-pressed="<?= $id==='all'?'true':'false' ?>"><?= $label ?> <b><?= $counts[$id]??0 ?></b></button><?php endforeach ?>
<?php if (!empty($industryRows)): ?>
<select id="industry" aria-label="다음 거래일 감시 필터"><option value="">전체 종목</option><option value="watch">다음 감시</option><option value="pass">다음 감시 · 과반 상승</option></select>
<?php endif ?>
<input id="find" type="search" placeholder="종목명 또는 코드" aria-label="종목 검색"></div>
<form method="post" class="board-table"><table><thead><tr><th>종목 / 현재 순위</th><th>상태</th>
<?php if (!empty($industryRows)): ?><th>업종 / 동료 상승</th><th>업종 내 순위</th><th>지수 대비</th><?php endif ?>
<th>기준봉 / 경과</th><th>종가 추이</th><th>종가</th><th>기준봉 고가</th><th>거리</th><th>5일선</th><th>거래량 비율</th><?php if ($canCheck): ?><th>장중</th><?php endif ?></tr></thead>
<tbody>
<?php foreach ($rows as $sym=>$r): $group=lwGroup($r['status']); ?>
<?php $ind=$industryRows[$sym]??null; ?>
<tr data-group="<?= $group ?>" data-tier="<?= $r['band']??100 ?>" data-stock="<?= lw($sym.' '.$r['name']) ?>" data-industry="<?= !empty($ind['eligible'])?($ind['pass']?'pass':'watch'):'' ?>">
<td><a href="index.php?symbol=<?= rawurlencode($sym) ?>"><?= lw($r['name']) ?></a><small><?= lw($sym) ?> · <?= $r['todayRank'] ? $r['todayRank'].'위':$limit.'위 밖' ?></small></td>
<td><span class="flag"><?= lw($r['status']) ?></span><small><?= lw($r['firstClose']?'첫 종가 돌파 '.substr($r['firstClose'],5):($r['first']?'첫 장중 돌파 '.substr($r['first'],5):$r['source'])) ?></small></td>
<?php if (!empty($industryRows)): ?>
<td><?= lw($ind['group']??'—') ?><small><?= lw($ind['issue']??(($ind['pass']?'과반 상승':'미통과').' '.$ind['up'].'/'.$ind['peers'])) ?></small></td>
<td>거래대금 <?= $ind['amountRank']===null?'—':$ind['amountRank'].'/'.$ind['n'] ?><small>상승률 <?= $ind['gainRank']===null?'—':$ind['gainRank'].'/'.$ind['n'] ?></small></td>
<td><?= $ind['excess']===null?'—':sprintf('%+.2f%%p',$ind['excess']) ?><small><?= $ind['eligible']?'다음 감시 ':'' ?><?= match($ind['defense']){true=>'하락장 방어',false=>'방어 실패',default=>''} ?></small></td>
<?php endif ?>
<td><?= lw(substr($r['date'],5)) ?> · D+<?= $r['age'] ?><small><?= $legacy?'':LeaderResults::BANDS[$r['band']].' ' ?><?= $r['rank'] ?>위 · 양봉 +<?= number_format($r['body'],1) ?>%</small></td>
<td><?= lwLine($r) ?></td>
<td><?= number_format($r['close']) ?><small><?= match($r['closeSource']){'naver_daily'=>'네이버 일봉','KRX'=>'KRX 일봉',default=>'Yahoo 일봉'} ?></small></td>
<td><?= number_format($r['high']) ?></td><td><?= sprintf('%+.2f%%',$r['distance']) ?></td><td><?= number_format($r['ma'],1) ?></td>
<td><?= $r['age']>=3?number_format(100*$r['vol'],1).'%':'—' ?><small>기준봉 <?= number_format($r['multiple'],1) ?>배</small></td>
<?php if ($canCheck): ?><td><?php if ($r['age'] < LeaderWatch::LIFE): ?><button name="check" value="<?= lw($sym) ?>" aria-label="<?= lw($r['name']) ?> 오늘 5분봉 확인">5분봉</button><?php else: ?>기간 종료<?php endif ?></td><?php endif ?>
</tr>
<?php endforeach ?>
</tbody></table></form>
<p id="empty" <?= $rows?'hidden':'' ?>>조건에 맞는 종목이 없습니다.</p>
<script>
const filters=document.querySelectorAll('[data-filter]'), rows=document.querySelectorAll('[data-group]'), search=document.querySelector('#find');
const bands=document.querySelectorAll('[data-band]');
const industry=document.querySelector('#industry');
if(industry) industry.onchange=update;
let selected='all', tier='all';
function update(){
  let count=0, counts={all:0};
  for(const row of rows){
    const skip=(industry?.value==='watch' && !row.dataset.industry) || (industry?.value==='pass' && row.dataset.industry!=='pass') ||
      (tier!=='all' && row.dataset.tier!==tier) || !row.dataset.stock.toUpperCase().includes(search.value.trim().toUpperCase());
    if(!skip){counts.all++; counts[row.dataset.group]=(counts[row.dataset.group]||0)+1;}
    row.hidden=skip || (selected!=='all' && row.dataset.group!==selected);
    if(!row.hidden) count++;
  }
  for(const b of filters)b.querySelector('b').textContent=counts[b.dataset.filter]||0;
  document.querySelector('#empty').hidden=count>0;
}
for(const btn of bands)btn.onclick=()=>{
  tier=btn.dataset.band;
  for(const b of bands)b.setAttribute('aria-pressed',String(btn===b));
  update();
};
for(const btn of filters)btn.onclick=()=>{
  selected=btn.dataset.filter;
  for(const b of filters)b.setAttribute('aria-pressed',String(btn===b));
  update();
};
const codes=document.querySelector('#codes');
search.oninput=()=>{
  update();
  if(!codes) return;
  const q=search.value.trim().toUpperCase();
  const matches=Array.from(codes.querySelectorAll('[data-code]')).filter(el=>el.dataset.code.toUpperCase().includes(q));
  codes.open=!!q && matches.length>0;
  for(const el of codes.querySelectorAll('[data-code]')) el.hidden=codes.open && !matches.includes(el);
};
</script>
<?php endif ?>
</main></body></html>
