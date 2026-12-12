import unittest
from docs.research.noramu_abcd_report import portfolio, metrics


class PortfolioTests(unittest.TestCase):
    def setUp(self):
        self.order = dict(sym="X", rank=1, i=0, end=2, fill=1, status="closed",
                          plan={"entry": 100}, marks=[90, 110], entry=100, exit=110,
                          reason="target", net=9.78)

    def test_open_loss_and_exit(self):
        p = portfolio([self.order], 3)
        self.assertAlmostEqual(p["max_drawdown_pct"], (100.1 - 90*.999)*99900/1e6)
        self.assertAlmostEqual(p["equity_pct"], (110*.999 - 100.1)*99900/1e6)
        self.assertEqual(p["closed"], 1)

    def test_rank_limit_and_gap(self):
        orders = [dict(self.order, sym=str(i), rank=i, status="gap", marks=[90], exit=None)
                  for i in range(10, 0, -1)]
        orders.append(dict(self.order, rank=11))
        p = portfolio(orders, 3)
        self.assertEqual((p["placed"], p["closed"], p["frozen_gaps"]), (10, 0, 10))
        self.assertAlmostEqual(p["equity_pct"], -p["max_drawdown_pct"])

    def test_pending_unfilled_and_unknown(self):
        x = dict(self.order, status="unfilled", fill=None)
        self.assertEqual(portfolio([x], 3)["max_drawdown_pct"], 0)
        self.assertEqual(metrics([x]), {"closed": 0})
        self.assertEqual(metrics([x, self.order])["mean"], self.order["net"])


if __name__ == "__main__":
    unittest.main()
