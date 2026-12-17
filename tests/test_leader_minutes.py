import datetime as dt
import importlib.util
from pathlib import Path
import unittest
from unittest.mock import patch

spec = importlib.util.spec_from_file_location("leader_minutes", Path(__file__).resolve().parents[1]/"bin/leader_minutes.py")
feed = importlib.util.module_from_spec(spec)
spec.loader.exec_module(feed)


class MinuteFeed(unittest.TestCase):
    def setUp(self):
        self.day = '2026-12-17'
        start = feed.local(self.day+'T09:00:00+09:00')
        self.rows = [dict(timestamp=(start+dt.timedelta(minutes=i)).isoformat(), openPrice=1, highPrice=2,
                          lowPrice=1, closePrice=2, volume=5, currency='KRW') for i in range(1,391)]

    def load(self, batches):
        with patch.object(feed.time, 'sleep'), patch.object(feed, 'call', side_effect=batches) as call:
            result = feed.candles('0035S0', self.day, 'dummy')
            for req, in (c.args for c in call.call_args_list):
                self.assertTrue(req.full_url.startswith(feed.HOST+'/api/v1/candles?'))
                self.assertIn('adjusted=false', req.full_url)
                self.assertNotIn('dummy', req.full_url)
            return result

    def test_paginated_session(self):
        pages = [{'result': {'candles': self.rows[190:][::-1], 'nextBefore': self.rows[189]['timestamp']}},
                 {'result': {'candles': self.rows[:190][::-1]}}]
        rows = self.load(pages)
        self.assertEqual((len(rows), rows[0][0], rows[-1][0]), (390,541,930))

    def test_missing_and_conflicting(self):
        self.assertEqual(self.load([{'result': {'candles': self.rows[1:]}}]), [])
        with self.assertRaises(ValueError):
            self.load([{'result': {'candles': self.rows+[dict(self.rows[0], volume=6)]}}])

    def test_no_external_redirect(self):
        self.assertIsNone(feed.NoRedirect().redirect_request(None, 302, None, {}, 'https://example.org/'))

    def test_no_prompt_or_request_when_not_set(self):
        with patch.object(feed, 'vault', side_effect=RuntimeError('credentials')), patch.object(feed,'call') as call:
            with self.assertRaisesRegex(RuntimeError,'credentials'):
                feed.main()
            call.assert_not_called()
