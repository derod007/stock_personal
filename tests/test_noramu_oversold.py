import unittest

from docs.research.noramu_oversold_report import report, signal_rows, stats, summarize


class OversoldTests(unittest.TestCase):
    def test_market_comparison(self):
        def row(kind, move, market='KOSPI', day='a'):
            return dict(day=day, kind=kind, market=market, move=move, index=2)
        a, b, c = signal_rows([
            row('signal', 4), row('other', 3), row('other', -1),
            row('other', None), row('overlap', 30), row('signal', 10, 'KOSDAQ'),
            row('other', 30, day='b'), row('signal', None)])
        self.assertEqual((a['peer_n'], a['vs_index'], a['vs_peer']), (2, 2, 3))
        self.assertIsNone(b['vs_peer'])
        self.assertIsNone(c['vs_index'])
        self.assertIsNone(c['vs_peer'])

    def test_cash_and_paired_exclusion(self):
        def case(direct, held):
            return dict(day='a', sym='stock', move=3, vs_peer=2, vs_index=1,
                        direct=direct, held=dict(status=held))
        trade = dict(status='closed', first_exit='stop', bars=1, net_return_pct=-4)
        s = summarize([case(trade, 'gap'), case(trade, 'lost_low'),
                       case(dict(status='unfilled'), 'early_target')])
        self.assertEqual(s['direct']['entry_day_stops'], 2)
        self.assertEqual(s['direct']['opportunity']['mean'], -2)
        self.assertEqual(s['held_minus_direct']['mean'], 2)
        self.assertIsNone(s['held']['net']['mean'])
        self.assertFalse(s['held']['passes'])

    def test_day_weights(self):
        s = stats([('a', 9), ('b', 0), ('b', 0), ('c', None)])
        self.assertEqual((s['mean'], s['equal_day'], s['days']), (3, 4.5, 2))

    def test_exclusion_tie(self):
        rows = [dict(day=d, sym='x', kind='signal', market='KOSPI', move=2, index=0,
                     direct=dict(status='unfilled'), held=dict(status='lost_low'))
                for d in ['b', 'a']]
        data = dict(period='test', days=['a', 'b'], missing=198, invalid=0, inputs={}, observations=rows)
        self.assertEqual(list(report(data)['excluding']), ['a'])
        with self.assertRaises(ValueError):
            report(dict(data, observations=rows[:1]))
