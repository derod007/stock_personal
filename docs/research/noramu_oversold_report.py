"""Aggregate private NoramuOversold.php replay files. Python standard library only."""
import json
import sys
from collections import Counter, defaultdict
from pathlib import Path
from statistics import mean, median

MODES = ("direct", "held")


def stats(pairs):
    by_day = defaultdict(list)
    values = []
    for day, value in pairs:
        if value is not None:
            by_day[day].append(value)
            values.append(value)
    return dict(n=len(values), days=len(by_day), positive=sum(x > 0 for x in values),
                mean=mean(values) if values else None, median=median(values) if values else None,
                equal_day=mean(map(mean, by_day.values())) if by_day else None)


def signal_rows(rows):
    peers = defaultdict(list)
    for r in rows:
        if r["kind"] == "other" and r["move"] is not None:
            peers[r["day"], r["market"]].append(r["move"])
    for r in rows:
        if r["kind"] != "signal":
            continue
        pool = peers[r["day"], r["market"]]
        move = r["move"]
        yield dict(r, peer_n=len(pool),
                   vs_peer=move - median(pool) if pool and move is not None else None,
                   vs_index=move - r["index"] if move is not None else None)


def opportunity(row, mode):
    trade = row[mode]
    if trade["status"] == "closed":
        return trade["net_return_pct"]
    if trade["status"] in ("unfilled", "cancelled_before_entry", "lost_low", "early_target"):
        return 0
    if trade["status"] in ("gap", "invalid_levels"):
        return None
    raise ValueError(trade["status"])


def summarize(rows):
    matched = [r for r in rows if all(opportunity(r, m) is not None for m in MODES)]
    out = dict(signals=len(rows), symbols=len({r["sym"] for r in rows}),
               days=len({r["day"] for r in rows}))
    for key in ("move", "vs_index", "vs_peer"):
        out[key] = stats((r["day"], r[key]) for r in rows)
    for m in MODES:
        trades = [r[m] for r in rows]
        closed = [r for r in rows if r[m]["status"] == "closed"]
        out[m] = dict(
            statuses=dict(sorted(Counter(t["status"] for t in trades).items())),
            ambiguous=sum(bool(t.get("ambiguous_bar")) for t in trades),
            exits=dict(sorted(Counter(r[m]["first_exit"] for r in closed).items())),
            entry_day_stops=sum(r[m]["first_exit"] == "stop" and r[m]["bars"] == 1 for r in closed),
            net=stats((r["day"], r[m]["net_return_pct"]) for r in closed),
            opportunity=stats((r["day"], opportunity(r, m)) for r in matched))
    out["held_minus_direct"] = stats(
        (r["day"], opportunity(r, "held") - opportunity(r, "direct")) for r in matched)
    out["positive_spreads"] = all(x is not None and x > 0 for x in (
        out["vs_index"]["median"], out["vs_peer"]["median"]))
    for m in MODES:
        out[m]["passes"] = out["positive_spreads"] and all(
            (out[m][key]["mean"] or 0) > 0 for key in ("net", "opportunity"))
    return out


def report(data):
    rows = data["observations"]
    total = len(data["days"]) * 100
    if len(rows) + data["missing"] + data["invalid"] != total:
        raise ValueError("TOP100 coverage mismatch")
    if len({(r["day"], r["sym"]) for r in rows}) != len(rows):
        raise ValueError("Duplicate observation")
    signals = list(signal_rows(rows))
    count = Counter(r["day"] for r in signals)
    busiest = sorted(count, key=lambda day: (-count[day], day))[:3]
    excluded = set()
    if busiest:
        excluded.add(busiest[0])
    if "2026-07-29" in data["days"]:
        excluded.add("2026-07-29")
    return dict(period=data["period"], inputs=data["inputs"], total=total,
                missing=data["missing"], invalid=data["invalid"],
                counts=dict(sorted(Counter(r["kind"] for r in rows).items())),
                all=summarize(signals),
                single_day={day: summarize([r for r in signals if r["day"] == day])
                            for day in sorted(excluded.union(busiest))},
                excluding={day: summarize([r for r in signals if r["day"] != day])
                           for day in sorted(excluded)})


if __name__ == "__main__":
    if len(sys.argv) < 2:
        sys.exit("Supply one or more private replay JSON paths")
    print(json.dumps([report(json.loads(Path(p).read_bytes())) for p in sys.argv[1:]],
                     indent=2, allow_nan=False))
