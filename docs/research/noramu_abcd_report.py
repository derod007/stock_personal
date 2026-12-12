"""Aggregate private NoramuAbcd JSONL. Never fetch prices or write a ledger."""
import json
import math
import statistics
import sys
from collections import Counter, defaultdict
from pathlib import Path

FEE = 0.001
START = 100_000_000
BUDGET = 10_000_000


def portfolio(attempts, sessions):
    # Reserve at the limit including fees. Free cash excludes pending orders.
    daily = defaultdict(list)
    for r in attempts:
        daily[r["i"]].append(r)
    cash = peak = START
    book = {}
    worst = 0
    placed = filled = closed = 0
    for i in range(sessions):
        for sym, pos in list(book.items()):
            r = pos["order"]
            if i > r["end"]:
                raise ValueError("Order survived its last day")
            if r["fill"] == i:
                cash += pos["value"] - pos["qty"] * r["entry"] * (1 + FEE)
                filled += 1
            if r["fill"] is not None and i >= r["fill"]:
                offset = i - r["i"] - 1
                if offset < len(r["marks"]):
                    pos["value"] = pos["qty"] * r["marks"][offset] * (1 - FEE)
            if i == r["end"] and r["status"] not in ("gap", "cutoff"):
                if r["status"] == "closed":
                    cash += pos["qty"] * r["exit"] * (1 - FEE)
                    closed += 1
                else:
                    cash += pos["value"]
                del book[sym]
        equity = cash + sum(p["value"] for p in book.values())
        peak = max(peak, equity)
        worst = max(worst, (peak - equity) / peak)
        for r in sorted(daily[i], key=lambda x: x["rank"]):
            unit = r["plan"]["entry"] * (1 + FEE)
            qty = math.floor(BUDGET / unit)
            if not qty or len(book) >= 10 or qty * unit > cash:
                continue
            if r["sym"] in book:
                raise ValueError("Concurrent orders for one symbol")
            book[r["sym"]] = dict(order=r, qty=qty, value=qty * unit)
            cash -= qty * unit
            placed += 1
    return dict(placed=placed, filled=filled, closed=closed, unresolved=len(book),
                frozen_gaps=sum(p["order"]["status"] == "gap" for p in book.values()),
                max_drawdown_pct=100 * worst, equity_pct=100 * (equity / START - 1))


def metrics(rows):
    done = [r for r in rows if r["status"] == "closed"]
    values = [r["net"] for r in done]
    stats = dict(closed=len(done))
    if done:
        stats.update(mean=statistics.mean(values), median=statistics.median(values),
                     same_day_stops=sum(r["reason"] == "stop" and r["end"] == r["fill"] for r in done),
                     stop_pct=100 * sum(r["reason"] == "stop" for r in done) / len(done),
                     positive_pct=100 * sum(v > 0 for v in values) / len(values))
    return stats


def summarize(path):
    with Path(path).open(encoding="utf-8") as f:
        rows = [json.loads(line) for line in f]
    meta = rows.pop()
    n = len(meta["days"])
    if meta["blocked"] + meta["missing"] + meta["evaluated"] != 100*n:
        raise ValueError("Incomplete coverage")
    summary = {k: v for k, v in meta.items() if k != "days"}
    summary["sessions"] = n
    for g in "ABCD":
        signals = [r for r in rows if r["g"] == g]
        orders = [r for r in signals if r["status"] not in ("invalid_levels", "overlap")]
        summary[g] = dict(signals=len(signals), counts=dict(Counter(r["status"] for r in signals)),
                          orders=len(orders), filled=sum(r["fill"] is not None for r in orders),
                          ambiguous=sum(r["ambiguous"] for r in orders),
                          **metrics(orders), portfolio=portfolio(orders, n),
                          mature=metrics([r for r in orders if r["i"]+22 < n]))
    return summary


if __name__ == "__main__":
    print(json.dumps([summarize(p) for p in sys.argv[1:]], indent=2))
