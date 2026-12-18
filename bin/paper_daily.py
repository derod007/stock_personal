"""One scheduled forward update, with independent atomic operational records."""
import argparse
import json
import os
import pathlib
import re
import subprocess
import sys
import tempfile
import time
import uuid

ROOT = pathlib.Path(__file__).resolve().parents[1]


def save_record(path, record):
    path.parent.mkdir(parents=True, exist_ok=True)
    with tempfile.NamedTemporaryFile(mode="w", encoding="utf-8", dir=path.parent, delete=False) as f:
        tmp = pathlib.Path(f.name)
        json.dump(record, f, ensure_ascii=False, allow_nan=False)
        f.flush()
        os.fsync(f.fileno())
    try:
        os.replace(tmp, path)
    finally:
        tmp.unlink(missing_ok=True)


def update(config_path, state_dir, runner=subprocess.run):
    config = json.loads(config_path.read_text(encoding="utf-8"))
    account = config.get("id", "")
    if not isinstance(account, str) or not re.fullmatch(r"[a-z0-9_-]{1,64}", account):
        raise ValueError("Invalid account ID")
    run_id = uuid.uuid4().hex
    log = state_dir / "runs" / (account + "-forward") / (run_id + ".json")
    record = {"schema": 1, "run_id": run_id, "account": account, "mode": "forward",
              "started_at": int(time.time()), "finished_at": None, "status": "running", "stage": "collect"}
    save_record(log, record)  # Refuse to run without operational logging.
    env = dict(os.environ, PAPER_STATE_DIR=str(state_dir))
    eval_symbols = dict(config.get("symbols") or {})
    universe = config.get("universe")
    trend_study = universe == "kr_amount_scan" and account == "paper-kr-recovery-v2"
    pair_input = None
    try:
        if config.get("require_account_preflight"):
            record["stage"] = "account_preflight"
            save_record(log, record)
            check = runner(["php", str(ROOT / "bin/paper_account_preflight.php"),
                            "--config=" + str(config_path)], cwd=ROOT, env=env, check=True,
                           timeout=60, capture_output=True, text=True, encoding="utf-8", errors="replace")
            record["account_preflight"] = json.loads(check.stdout)
            if record["account_preflight"].get("account") != account or record["account_preflight"].get("status") not in ("new_account", "compatible", "forward_upgrade_pending"):
                raise ValueError("Invalid account preflight result")
            save_record(log, record)
        # Concurrent scheduler invocations never share mutable collection files.
        with tempfile.TemporaryDirectory(prefix="paper-input-") as tmp:
            if universe == "kr_amount_scan":
                record["stage"] = "scan"
                save_record(log, record)
                limit = int(config.get("scan_limit") or 100)
                scan = runner(["php", str(ROOT / "bin/paper_scan_universe.php"),
                               "--config=" + str(config_path), "--limit=" + str(limit)]
                              + (["--trend-research"] if trend_study else []),
                              cwd=ROOT, env=env, check=True, timeout=2400,
                              capture_output=True, text=True, encoding="utf-8", errors="replace")
                payload = json.loads(scan.stdout)
                if not isinstance(payload, dict) or payload.get("ok") is not True:
                    raise ValueError("Invalid scan universe")
                eval_symbols = payload.get("symbols") or {}
                if isinstance(eval_symbols, list):
                    eval_symbols = {}
                if not isinstance(eval_symbols, dict):
                    raise ValueError("Invalid scan symbols")
                record["scan"] = {"summary": payload.get("summary"), "held": payload.get("held"),
                                  "candidates": payload.get("candidates"), "rr_audit": payload.get("rr_audit")}
                if trend_study:
                    record["trend_selection"] = payload.get("trend_research")
                    audit = payload.get("rr_audit") or {}
                    if (isinstance(audit, dict) and audit.get("status") == "saved"
                            and audit.get("path") and payload.get("pair_sectors")):
                        pair_input = {"audit": audit["path"], "sectors": payload["pair_sectors"]}
                save_record(log, record)
                if eval_symbols == {}:
                    record["status"] = "success"
                    record["summary"] = {"account": account, "mode": "forward",
                                         "empty_universe": True, "halted": False}
                    print(json.dumps(record["summary"], ensure_ascii=False))
                    return 0
            record["stage"] = "collect"
            save_record(log, record)
            names = list(eval_symbols)
            runner([sys.executable, str(ROOT / "bin/fetch_comparison_data.py"), "--years=2",
                    "--symbols=" + ",".join(names), "--out=" + tmp],
                   cwd=ROOT, env=env, check=True, timeout=1800)
            if any(re.fullmatch(r"\d{6}(?:\.(?:KS|KQ))?", str(symbol), re.I) for symbol in names):
                record["stage"] = "naver_session"
                save_record(log, record)
                patch = runner(["php", str(ROOT / "bin/paper_patch_naver_daily.php"), "--dir=" + tmp],
                               cwd=ROOT, env=env, check=True, timeout=300,
                               capture_output=True, text=True, encoding="utf-8", errors="replace")
                if getattr(patch, "stdout", None):
                    record["naver_session"] = json.loads(patch.stdout)
                    save_record(log, record)
            extra = []
            if universe == "kr_amount_scan":
                symbols_file = pathlib.Path(tmp) / "runtime-symbols.json"
                symbols_file.write_text(json.dumps(eval_symbols, ensure_ascii=False), encoding="utf-8")
                extra.append("--symbols-file=" + str(symbols_file))
            record["stage"] = "account"
            save_record(log, record)
            result = runner(["php", str(ROOT / "bin/paper_account.php"), "--config=" + str(config_path),
                             "--data=" + tmp, "--mode=forward", *extra], cwd=ROOT, env=env,
                            check=True, timeout=1800, capture_output=True, text=True,
                            encoding="utf-8", errors="replace")
            summary = json.loads(result.stdout)
            if not isinstance(summary, dict) or summary.get("account") != account or summary.get("mode") != "forward":
                raise ValueError("Invalid account summary")
            record["summary"] = summary
            record["status"] = "halted" if summary.get("halted") else "success"
            print(json.dumps(summary, ensure_ascii=False))
            return 2 if summary.get("halted") else 0
    except (Exception, KeyboardInterrupt) as exc:
        record["status"] = "failed"
        record["error_type"] = type(exc).__name__
        if isinstance(exc, subprocess.CalledProcessError):
            record["exit_code"] = exc.returncode
            if exc.stderr:
                record["error_detail"] = str(exc.stderr)[-4000:]
                print(exc.stderr, file=sys.stderr)
        print("Paper update failed at " + record["stage"] + ": " + type(exc).__name__, file=sys.stderr)
        return 1
    finally:
        # Independent observation work also runs on zero recommendations or a failed account update.
        if universe == "kr_amount_scan" and "scan" in record:
            record["followup"] = {"status": "running", "started_at": int(time.time())}
            save_record(log, record)
            try:
                followup = runner(["php", str(ROOT / "bin/paper_followup.php"), "--account=" + account],
                                  cwd=ROOT, env=env, check=True, timeout=2400,
                                  capture_output=True, text=True, encoding="utf-8", errors="replace")
                result = json.loads(followup.stdout)
                if not isinstance(result, dict) or result.get("status") not in ("saved", "partial", "no_observations"):
                    raise ValueError("Invalid followup summary")
                record["followup"].update(result)
            except Exception as exc:
                record["followup"].update(status="failed", error_type=type(exc).__name__)
                print("Followup failed: " + type(exc).__name__, file=sys.stderr)
            record["followup"]["finished_at"] = int(time.time())
        # Research ledger updates independently, including zero recommendations and scan failures.
        # It retains its own original snapshots and fetches prices for every unfinished research trade.
        if universe == "kr_amount_scan":
            record["target_tracking"] = {"status": "running", "started_at": int(time.time())}
            save_record(log, record)
            try:
                tracking = runner(["php", str(ROOT / "bin/paper_target_tracking.php"), "--account=" + account],
                                  cwd=ROOT, env=env, check=True, timeout=2400,
                                  capture_output=True, text=True, encoding="utf-8", errors="replace")
                result = json.loads(tracking.stdout)
                if not isinstance(result, dict) or result.get("status") not in ("saved", "partial", "no_observations"):
                    raise ValueError("Invalid target tracking summary")
                record["target_tracking"].update(result)
            except Exception as exc:
                record["target_tracking"].update(status="failed", error_type=type(exc).__name__)
                if isinstance(exc, subprocess.CalledProcessError):
                    record["target_tracking"]["exit_code"] = exc.returncode
                    err = str(exc.stderr or "").strip()
                    out = str(exc.stdout or "").strip()
                    if err and out:
                        detail = err[-2000:] + "\n" + out[-2000:]
                    else:
                        detail = (err or out)[-4000:]
                    if detail:
                        record["target_tracking"]["error_detail"] = detail
                        print(detail, file=sys.stderr)
                print("Target tracking failed: " + type(exc).__name__, file=sys.stderr)
            record["target_tracking"]["finished_at"] = int(time.time())
        # Envelope observations keep their own snapshots and observe unfinished 20-bar horizons.
        if universe == "kr_amount_scan":
            record["envelope_research"] = {"status": "running", "started_at": int(time.time())}
            save_record(log, record)
            try:
                tracking = runner(["php", str(ROOT / "bin/paper_envelope_research.php"), "--account=" + account],
                                  cwd=ROOT, env=env, check=True, timeout=2400,
                                  capture_output=True, text=True, encoding="utf-8", errors="replace")
                result = json.loads(tracking.stdout)
                if not isinstance(result, dict) or result.get("status") not in ("saved", "partial", "no_observations"):
                    raise ValueError("Invalid envelope research summary")
                record["envelope_research"].update(result)
            except Exception as exc:
                record["envelope_research"].update(status="failed", error_type=type(exc).__name__)
                print("Envelope research failed: " + type(exc).__name__, file=sys.stderr)
            record["envelope_research"]["finished_at"] = int(time.time())
        # Independent prebreak higher-low observations; never create portfolio orders.
        if universe == "kr_amount_scan":
            record["higher_low_research"] = {"status": "running", "started_at": int(time.time())}
            save_record(log, record)
            try:
                tracking = runner(["php", str(ROOT / "bin/paper_higher_low.php"), "--account=" + account],
                                  cwd=ROOT, env=env, check=True, timeout=2400,
                                  capture_output=True, text=True, encoding="utf-8", errors="replace")
                result = json.loads(tracking.stdout)
                if not isinstance(result, dict) or result.get("status") not in ("saved", "partial", "no_observations"):
                    raise ValueError("Invalid higher-low research summary")
                record["higher_low_research"].update(result)
            except Exception as exc:
                record["higher_low_research"].update(status="failed", error_type=type(exc).__name__)
                print("Higher-low research failed: " + type(exc).__name__, file=sys.stderr)
            record["higher_low_research"]["finished_at"] = int(time.time())
        # Independent Type1 observations, including zero recommendations.
        if universe == "kr_amount_scan":
            record["type1_tracking"] = {"status": "running", "started_at": int(time.time())}
            save_record(log, record)
            try:
                tracking = runner(["php", str(ROOT / "bin/type1_track.php")], cwd=ROOT, env=env,
                                  check=True, timeout=2400, capture_output=True, text=True,
                                  encoding="utf-8", errors="replace")
                result = json.loads(tracking.stdout)
                if not isinstance(result, dict) or result.get("status") not in ("saved", "unchanged", "skipped"):
                    raise ValueError("Invalid Type1 tracking summary")
                record["type1_tracking"].update(result)
            except Exception as exc:
                record["type1_tracking"].update(status="failed", error_type=type(exc).__name__)
                print("Type1 tracking failed: " + type(exc).__name__, file=sys.stderr)
            record["type1_tracking"]["finished_at"] = int(time.time())
        if trend_study:
            try:
                tracking = runner(["php", str(ROOT / "bin/trend_track.php")], cwd=ROOT, env=env,
                                  check=True, timeout=900, capture_output=True, text=True,
                                  encoding="utf-8", errors="replace")
                record["trend_tracking"] = json.loads(tracking.stdout)
            except Exception as exc:
                record["trend_tracking"] = {"status": "failed", "error_type": type(exc).__name__}
            record["pullback_pair"] = {"status": "skipped", "reason": "no_complete_scan"}
            if pair_input:
                try:
                    pair = runner(["php", str(ROOT / "bin/pullback_pair.php")], cwd=ROOT, env=env,
                                  check=True, input=json.dumps(pair_input), timeout=600,
                                  capture_output=True, text=True, encoding="utf-8", errors="replace")
                    result = json.loads(pair.stdout)
                    if result.get("status") not in ("saved", "unchanged", "skipped"):
                        raise ValueError("Invalid pair result")
                    record["pullback_pair"] = result
                except Exception as exc:
                    record["pullback_pair"] = {"status": "failed", "error_type": type(exc).__name__,
                                               "detail": (getattr(exc, "stderr", "") or "")[-500:]}
                    print("Pullback comparison failed: " + str(record["pullback_pair"]), file=sys.stderr)
            # Independent watch list. It may only read a completed Type1 snapshot.
            try:
                watch = runner(["php", str(ROOT / "bin/leader_watch.php")], cwd=ROOT, env=env,
                               check=True, timeout=900, capture_output=True, text=True,
                               encoding="utf-8", errors="replace")
                result = json.loads(watch.stdout)
                if result.get("status") not in ("saved", "unchanged", "skipped"):
                    raise ValueError("Invalid watch result")
                record["leader_watch"] = result
            except Exception as exc:
                record["leader_watch"] = {"status": "failed", "error_type": type(exc).__name__,
                                          "detail": (getattr(exc, "stderr", "") or "")[-500:]}
            record["leader_paper"] = {"status": "skipped", "reason": "no_leader_close"}
            record["leader_industry"] = {"status": "skipped", "reason": "no_leader_close"}
            if record["leader_watch"]["status"] in ("saved", "unchanged"):
                try:
                    replay = runner(["php", str(ROOT / "bin/leader_paper.php")], cwd=ROOT,
                                    env=dict(env, LEADER_PYTHON=sys.executable), check=True, timeout=600,
                                    capture_output=True, text=True, encoding="utf-8", errors="replace")
                    result = json.loads(replay.stdout)
                    if result.get("status") not in ("saved", "unchanged", "partial", "skipped"):
                        raise ValueError("Invalid leader comparison")
                    record["leader_paper"] = result
                except Exception as exc:
                    record["leader_paper"] = {"status": "failed", "error_type": type(exc).__name__}
                # Record tomorrow's inputs even if today's minute replay failed.
                try:
                    industry = runner(["php", str(ROOT / "bin/leader_industry.php")], cwd=ROOT,
                                      env=env, check=True, timeout=600, capture_output=True,
                                      text=True, encoding="utf-8", errors="replace")
                    result = json.loads(industry.stdout)
                    if result.get("status") not in ("saved", "unchanged", "partial", "skipped"):
                        raise ValueError("Invalid industry close")
                    record["leader_industry"] = result
                except Exception as exc:
                    record["leader_industry"] = {"status": "failed", "error_type": type(exc).__name__}
        record["finished_at"] = int(time.time())
        save_record(log, record)


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--config", default="config/paper-us.json")
    args = parser.parse_args()
    config_path = pathlib.Path(args.config)
    if not config_path.is_absolute():
        config_path = ROOT / config_path
    state_dir = pathlib.Path(os.environ.get("PAPER_STATE_DIR", str(ROOT.parent / "stock-personal-paper")))
    if not state_dir.is_absolute():
        state_dir = ROOT / state_dir
    return update(config_path.resolve(), state_dir.resolve())


if __name__ == "__main__":
    sys.exit(main())

