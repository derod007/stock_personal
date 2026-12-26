# stock_personal · PHP 모의매매 시스템

한국·미국 주식의 일봉 데이터를 바탕으로 가상 주문과 체결을 기록하고, 당시의 판단을 재현하는 개인 프로젝트입니다. PHP 8.2로 계좌 처리와 이력 저장, 조회 화면을 구현하고 Python으로 데이터 수집과 일일 실행을 자동화했습니다.

[계좌 처리 코드](src/PaperPortfolio.php#L49-L77) · [저장 로직](src/PaperJournal.php#L28-L63) · [회귀 테스트](tests/v7.php#L23-L38) · [GitHub Actions](https://github.com/derod007/stock_personal/actions/workflows/php-tests.yml)

## 같은 거래일을 두 번 처리하면 어떻게 될까?

일일 작업이 끝난 뒤 같은 입력으로 재실행해도 체결 금액과 수수료는 한 번만 차감돼야 합니다. `PaperPortfolio::advance()`는 계좌에 마지막으로 처리한 거래일을 기록하고, 같거나 더 이른 날짜가 들어오면 계좌 갱신을 건너뜁니다.

[테스트 시나리오](tests/v7.php#L8-L34)에서는 가상 잔액 1,000달러로 시작합니다.

| 실행 순서 | 확인하는 결과 |
| --- | --- |
| 첫 거래일에 주문 2건 접수 | 주문에 필요한 금액을 예약하고 현금 잔액은 1,000달러로 유지합니다. |
| 다음 거래일에 두 주문 체결 | 매수 금액과 수수료를 반영한 잔액은 399.40달러입니다. |
| 같은 거래일을 다시 실행 | 잔액을 포함한 계좌 상태 전체와 이벤트 수가 직전 실행 결과와 같습니다. |

날짜 검사만으로는 두 프로세스가 같은 잔액을 동시에 읽는 문제를 막을 수 없습니다. [계좌별 파일 잠금](src/PaperJournal.php#L41-L63)을 먼저 획득한 뒤 최신 상태를 읽고, 변경된 상태와 이벤트를 임시 파일에 모두 쓴 후 기존 원장을 교체합니다.

## 시스템 구조

```mermaid
flowchart LR
    A["Python<br/>일봉 수집·배치 실행"] --> B["PHP<br/>데이터 검증·전략 평가"]
    B --> C["PHP<br/>주문·체결·잔액 계산"]
    C --> D[("계좌별 JSON 원장")]
    D --> E["PHP 웹 화면<br/>계좌·이력 조회"]
```

[일일 배치](bin/paper_daily.py)가 데이터를 수집해 [PHP 계좌 처리 명령](bin/paper_account.php#L138-L160)을 호출합니다. [조회 화면](paper.php#L11-L18)은 저장된 원장을 읽기만 합니다. 실행 시점부터 쌓는 기록(`forward`)과 과거 데이터를 다시 계산한 기록(`replay`)은 별도 파일에 저장합니다.

### 데이터가 달라져도 과거 판단을 보존하는 방법

| 문제 | 구현 | 검증 |
| --- | --- | --- |
| 미래 데이터가 과거 판단에 섞임 | [ChartPlanEngine](src/ChartPlanEngine.php#L8-L19)에서 기준 시각까지 마감된 일봉만 사용합니다. | [미래 일봉을 추가해도 같은 결과인지 비교](tests/run.php#L88-L96) |
| 보유 종목의 가격 누락 | [가격 데이터](src/PaperQuality.php)를 검증하고, [보유 종목의 체결 경로를 확인할 수 없으면 계좌 처리를 중단](src/PaperPortfolio.php#L54-L68)합니다. | [다른 종목의 보유 상태까지 바뀌지 않는지 확인](tests/v7.php#L51-L62) |
| 원장 저장 중 예외 발생 | [상태와 이벤트를 함께 저장](src/PaperJournal.php#L41-L63)하고, 읽을 때 상태 해시와 이벤트 연결을 검사합니다. | [실패 전후 파일 비교 및 이력 변경 감지](tests/v7.php#L63-L77) |
| 공급자가 과거 거래량을 정정 | [한국 v2 계좌](docs/paper-volume-revision-policy.md)는 조건을 충족한 거래량 변경만 별도 이벤트로 남깁니다. 과거 판단은 유지하고 새 판단에 정정값을 씁니다. | [반복 정정·가격 변경·원본 보존 통합 테스트](tests/volume_revision_integration.py) |

전략 버전은 [전략 파일 목록](config/paper-strategy-files.json)에 포함된 코드의 [내용 해시](bin/paper/StrategyVersion.php#L4-L22)로 식별합니다. 각 거래일의 [판단 기록](bin/paper_account.php#L151-L160)에 버전과 입력 해시를 함께 남깁니다.

## 로컬에서 검증하기

저장소 루트에서 실행합니다. PHP 8.2 이상으로 아래 두 테스트를 실행할 수 있습니다. 실제 시세를 내려받거나 운영 계좌를 갱신할 필요가 없습니다.

```bash
php tests/v7.php
php tests/revision.php
```

[거래량 정정 통합 테스트](tests/volume_revision_integration.py)는 Python 3에서 임시 계좌를 만들고 PHP CLI를 호출합니다.

```bash
python tests/volume_revision_integration.py
```

GitHub Actions에서는 push와 pull request마다 [PHP 문법·회귀 테스트](.github/workflows/php-tests.yml)와 [과거 데이터 정정 검증](.github/workflows/revision.yml)을 실행합니다.

## 실행과 운영

### 로컬 웹 화면

```bash
php -S 127.0.0.1:8765 -t .
```

[모의 계좌 화면](http://127.0.0.1:8765/paper.php)에서 현금, 보유 종목, 손익과 판단 이력을 조회합니다. 처음에는 기록이 비어 있을 수 있습니다.
기본 저장 위치는 저장소 상위의 `stock-personal-paper` 폴더입니다. 위치를 변경하려면 웹 공개 경로 밖에 폴더를 만들고 CLI와 웹 서버의 `PAPER_STATE_DIR`에 같은 경로를 지정하세요.

### 일일 모의 계좌 갱신

아래 명령은 외부 시세를 수집하고 모의 계좌에 기록합니다. PHP CLI, JSON·cURL 확장과 Python 3이 필요합니다. 실제 증권사 주문은 전송하지 않습니다.

```bash
# 한국 · 현재 Windows 예약 작업의 한국 계좌 설정
python bin/paper_daily.py --config=config/paper-kr-recovery-v2.json

# 미국 · 단일 계좌 직접 실행
python bin/paper_daily.py --config=config/paper-us.json
```

한국 계좌는 평일 20:20(KST) 예약을 기준으로 거래대금 상위 100종목을 한 번 스캔합니다. 신규 후보와 기존 보유·대기 주문을 함께 평가하고, 대상이 없으면 정상 종료합니다. Windows [예약 실행 파일](bin/run_paper_daily.cmd)은 로컬 경로를 사용하므로 다른 환경에서는 경로를 먼저 맞춰야 합니다.

- [한국 계좌 v2 전환 기록](docs/paper-recovery-v2-preparation.md) · [현재 한국 계좌 설정](config/paper-kr-recovery-v2.json)
- [계좌 구조와 과거 재현](docs/paper-account-v7.md) · [한국 종목 선정 규칙](docs/paper-kr-scan.md) — 초기 문서의 `paper-kr.json`은 이전 계좌 설정입니다. 현재 한국 예약 작업은 `--kr`로 v2 설정을 호출합니다.

## 전략 및 연구 기록

<details>
<summary>차트 분석 규칙과 버전별 검증 방법</summary>

### 가격 후보와 확인을 분리한 v2

고득점이어도 즉시 매수 신호는 아니지만, 유효한 구조가 있으면 확인 전 관심 가격·손절·목표 후보를 표시합니다.
돌파 재지지와 상승 추세 눌림을 함께 평가하고 주봉/일봉 추세, 구간별 손익비를 표시합니다.
`php tests/v2.php`로 검증합니다. 상세 조건·비교 방법은 [v2 안내](docs/candidate-upgrade-v2.md)를 보세요.
[실제 과거 데이터 비교 결과](docs/comparison-v2-results.md)도 함께 확인하세요. 아직 수익성 개선은 입증되지 않았습니다.
아래 v1의 '조건 통과 시만 가격 표시' 설명은 v2에서 위 동작으로 대체됩니다.

### 2026-09: 완료 일봉 재지지 계획 v1

v1의 추천은 **돌파 → 재지지 → 별도 확인 봉 → 손익비 검증**을 통과해야 활성화됩니다.
기존 글·차트 점수는 참고로 남으며, 새 글이나 과거 절대가격이 신규 주문을 활성화하지 않습니다.
세 탭 모두 최종 주문 계획은 동일한 공통 엔진을 사용하고, 작성자별 관점은 참고로 보존합니다.
미완성 일봉을 제외하므로 가격은 실시간 호가가 아닌 최근 완료 일봉 종가입니다.

```bash
php tests/run.php
php bin/score_symbol.php MU
php bin/backtest_strategy.php --symbol=MU --split=2025-10-01 --holding=10 > strategy-mu.json
php bin/backtest_strategy.php --symbol=005930.KS --file=data/ohlcv/my-daily.json --split=2025-10-01
php bin/backtest_entries.php
```

검증 기간을 보고 조건을 조정했다면 그 기간은 더 이상 독립 검증 구간이 아닙니다.
사용법·가정·기존 보고서와의 차이는 [설계와 검증 안내](docs/retest-upgrade.md)를 참고하세요.

</details>

<details>
<summary>초기 기획과 데이터 수집·분석 명령어</summary>

이 프로젝트는 공개된 매매 기록에서 차트 패턴을 추출하고, 기록 시점에 알 수 있었던 데이터로 그 판단을 검증하는 도구에서 시작했습니다. 초기 연구에서는 매매 시점과 가격, 손절·목표 구간을 `data/entries.json`에 저장하고 [계좌별 분석 규칙](docs/account1-playbook.md)에 따라 분류했습니다.

초기 기획에서 참고한 종목에는 SK하이닉스, 삼성전자, 유진테크, 마이크론과 지수·반도체 ETF가 포함됐습니다. 당시에는 개별 거래의 가격을 그대로 사용하지 않고 차트 구조와 판단이 무효화되는 조건을 비교했습니다. 현재 한국 계좌는 매일 종목을 새로 선정합니다.

### 작업 흐름

```
글 수집 → entries.json → 일봉(OHLCV) → 특징 추출 → 계좌별 규칙 평가
```

```bash
php bin/scrape_noramu.php --pages=5          # 글 수집·병합
php bin/import_json_posts.php data/raw/...   # 브라우저 저장분 가져오기
php bin/curate_entries.php                   # learning_use·exit_reason 태깅
php bin/fetch_yahoo.php MU 3mo 1d            # 차트
php bin/analyze_entries.php --learning       # 피처 (학습용만, posted_at 이전 봉)
php bin/verify_case_a.php                    # 케이스 A(SNDK) 피처 대조
php bin/seed_spot_full.php                   # 본주 full 시드(MU/삼전/하닉) 병합
php bin/backtest_entries.php                 # full 라벨 N일 백테스트 → docs/backtest-latest.md
php bin/score_symbol.php MU                  # 점수·진입/손절/익절 힌트
php bin/score_symbol.php MU --profile=isa    # 프로필: account1|custom|isa
php bin/score_symbol.php 하이닉스             # 한글 별칭
php bin/score_all.php --profile=custom       # 일괄 점수
php bin/score_history.php --weeks=12         # 임계값 분포 → docs/threshold-review.md
php bin/find_ge70_windows.php --weeks=20     # ≥70 구간 → docs/ge70-label-hunt.md
php bin/prepare_ge70_import.php --limit=8    # 원글 import 템플릿 → data/raw/ge70_import/
php bin/seed_ge70_snapshots.php --limit=12   # 엔진 스냅샷 라벨(원글 아님)
php bin/alert_watch.php --profile=account1   # watch/add 알림(JSON)
# php bin/alert_watch.php --webhook=https://discord.com/api/webhooks/...

php bin/write_weekly_memo.php                # docs/weekly/ 주간 메모
php bin/write_weekly_memo.php --profile=isa  # 프로필별 메모
php bin/list_entries.php full                # 진입 이벤트 (필터 가능)
php bin/ingest_digingonyou.php               # 디깅온유 14 SRL → data/alpha/
php bin/scan_kr_amount.php --limit=30        # 국장 거래대금 TOP 점수 (CLI)

# 로컬 UI (Valet 또는)
php -S 127.0.0.1:8765 -t .
# → http://127.0.0.1:8765/?tab=chart&symbol=MU&profile=account1
# → http://127.0.0.1:8765/?tab=digingonyou
# → http://127.0.0.1:8765/?tab=merged
```

요구: PHP 8.2+, `ext-json`, `ext-curl`.

### 디렉터리

```
bin/                 CLI
src/                 PHP 로직
assets/              UI CSS
index.php            탭 UI (차트 / 기타 / 합침)
data/entries.json    진입 이벤트
data/alpha/          디깅온유 entries·원문 캐시
data/ohlcv/          캔들 캐시
docs/                플레이북·재분석·로드맵
```

</details>

## 범위와 한계

공개 자료를 활용한 개인 연구용 모의매매 시스템입니다. 회귀 테스트는 계산과 기록의 일관성을 확인합니다. 실제 수익성이나 실거래 체결을 보장하지 않습니다. 최종 투자 판단은 사용자에게 있습니다.
