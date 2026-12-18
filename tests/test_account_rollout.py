import datetime
import importlib.util
import json
import os
import pathlib
import subprocess
import tempfile
import unittest
from types import SimpleNamespace
ROOT=pathlib.Path(__file__).resolve().parents[1]
spec=importlib.util.spec_from_file_location('roll_daily',ROOT/'bin/paper_daily.py')
daily=importlib.util.module_from_spec(spec);spec.loader.exec_module(daily)
class Rollout(unittest.TestCase):
    def test_pair_cli_passes_source_to_close_validation(self):
        # Exercise the real CLI even before today's market close, without live prices.
        with tempfile.TemporaryDirectory() as tmp:
            state = pathlib.Path(tmp)
            env = dict(os.environ, PAPER_STATE_DIR=tmp)
            cmd = ['php', str(ROOT/'bin/pullback_pair.php')]
            subprocess.run(cmd + ['--init'], env=env, capture_output=True, check=True)
            journal = state/'pullback-pair-v1/pair.json'
            before = journal.read_bytes()
            audit = state/'rr-audit/paper-kr-recovery-v2/20251215-112250-abcdef123456.json'
            audit.parent.mkdir(parents=True)
            audit.write_text('{}')
            calendar = state/'type1-observations'
            calendar.mkdir()
            today = datetime.datetime.now(datetime.timezone(datetime.timedelta(hours=9))).date()
            (calendar/f'snapshot-{today}.json').write_text('{}')
            result = subprocess.run(cmd, env=env, capture_output=True, text=True,
                                    input=json.dumps({'audit': str(audit), 'sectors': {}}))
            self.assertEqual(result.returncode, 1)
            self.assertIn('No matching completed scan and calendar', result.stderr)
            self.assertEqual(journal.read_bytes(), before)

    def test_paired_study_runs_after_zero_main_candidates_and_fails_independently(self):
        for failure in (None, 'pullback_pair.php', 'leader_watch.php', 'leader_paper.php', 'leader_industry.php'):
            fail, watch_fail = failure == 'pullback_pair.php', failure == 'leader_watch.php'
            with self.subTest(failure=failure), tempfile.TemporaryDirectory() as tmp:
                state = pathlib.Path(tmp)
                calls = []
                sectors = {'005930.KS': 'semi'}
                def runner(cmd, **kw):
                    script = pathlib.Path(cmd[1]).name
                    calls.append(script)
                    if script == 'paper_account_preflight.php':
                        return SimpleNamespace(stdout='{"account":"paper-kr-recovery-v2","status":"compatible"}')
                    if script == 'paper_scan_universe.php':
                        return SimpleNamespace(stdout=json.dumps({
                            'ok': True, 'symbols': {}, 'pair_sectors': sectors,
                            'rr_audit': {'status':'saved', 'path':'fixture.json'}}))
                    if script == 'pullback_pair.php':
                        self.assertEqual(json.loads(kw['input']), {'audit':'fixture.json','sectors':sectors})
                        if fail:
                            raise subprocess.CalledProcessError(1,cmd,stderr='missing close')
                    if script == failure:
                        raise subprocess.CalledProcessError(1,cmd,stderr='observer unavailable')
                    return SimpleNamespace(stdout='{"status":"saved"}')
                self.assertEqual(daily.update(ROOT/'config/paper-kr-recovery-v2.json', state, runner), 0)
                self.assertNotIn('paper_account.php',calls)
                tail=['type1_track.php','trend_track.php','pullback_pair.php','leader_watch.php']
                if not watch_fail:
                    tail.extend(['leader_paper.php','leader_industry.php'])
                self.assertEqual(calls[-len(tail):],tail)
                record = json.loads(next((state/'runs/paper-kr-recovery-v2-forward').glob('*.json')).read_text())
                self.assertEqual(record['status'], 'success')
                self.assertEqual(record['pullback_pair']['status'],'failed' if fail else 'saved')
                self.assertEqual(record['leader_watch']['status'],'failed' if watch_fail else 'saved')
                for key in ('leader_paper','leader_industry'):
                    expected = 'failed' if failure == key+'.php' else 'saved'
                    self.assertEqual(record[key]['status'],'skipped' if watch_fail else expected)

    def test_v2_routes_first_run_and_observers_without_reusing_v1(self):
        with tempfile.TemporaryDirectory() as tmp:
            state=pathlib.Path(tmp);calls=[]
            old=state/'paper-kr-recovery-v1-forward.json'
            old.write_bytes(b'preserved halted v1 fixture')
            config=ROOT/'config/paper-kr-recovery-v2.json'
            def runner(cmd,**kw):
                script=pathlib.Path(cmd[1]).name;calls.append(script)
                self.assertEqual(kw['env']['PAPER_STATE_DIR'],str(state))
                self.assertFalse(any('recovery-v1' in str(arg) for arg in cmd))
                if script in ('paper_account_preflight.php','paper_scan_universe.php','paper_account.php'):
                    self.assertIn('--config='+str(config),cmd)
                if script=='paper_account_preflight.php':
                    return SimpleNamespace(stdout=json.dumps({'status':'new_account','account':'paper-kr-recovery-v2'}))
                if script=='paper_scan_universe.php':
                    self.assertIn('--trend-research', cmd)
                    return SimpleNamespace(stdout=json.dumps({'ok':True,'symbols':{'005930.KS':'fixture'},'trend_research':{'status':'saved'}}))
                if script=='paper_account.php':
                    self.assertIn('--mode=forward',cmd)
                    return SimpleNamespace(stdout=json.dumps({'account':'paper-kr-recovery-v2','mode':'forward','halted':False}))
                if script in ('paper_followup.php','paper_target_tracking.php','paper_envelope_research.php','paper_higher_low.php'):
                    self.assertIn('--account=paper-kr-recovery-v2',cmd)
                if script=='type1_track.php':self.assertFalse(any(str(x).startswith('--account=') for x in cmd))
                return SimpleNamespace(stdout='{"status":"saved"}')
            self.assertEqual(daily.update(config,state,runner),0)
            self.assertEqual(calls[:5],['paper_account_preflight.php','paper_scan_universe.php','fetch_comparison_data.py','paper_patch_naver_daily.php','paper_account.php'])
            self.assertEqual(calls[-5:],['type1_track.php','trend_track.php','leader_watch.php','leader_paper.php','leader_industry.php'])
            self.assertEqual(old.read_bytes(),b'preserved halted v1 fixture')
            record=json.loads(next((state/'runs/paper-kr-recovery-v2-forward').glob('*.json')).read_text())
            self.assertEqual(record['status'],'success')
            self.assertEqual(record['trend_selection']['status'],'saved')
            self.assertEqual(record['trend_tracking']['status'],'saved')
            self.assertFalse((state/'runs/paper-kr-recovery-v1-forward').exists())
    def test_zero_candidates_still_checks_account(self):
        with tempfile.TemporaryDirectory() as tmp:
            state=pathlib.Path(tmp);calls=[]
            def runner(cmd,**kw):
                script=pathlib.Path(cmd[1]).name;calls.append(script)
                if script=='paper_account_preflight.php':
                    return SimpleNamespace(stdout=json.dumps({'status':'new_account','account':'paper-kr-recovery-v1'}))
                if script=='paper_scan_universe.php':return SimpleNamespace(stdout='{"ok":true,"symbols":{}}')
                if script!='type1_track.php':self.assertIn('--account=paper-kr-recovery-v1',cmd)
                return SimpleNamespace(stdout='{"status":"saved"}')
            self.assertEqual(daily.update(ROOT/'config/paper-kr-recovery-v1.json',state,runner),0)
            self.assertEqual(calls[:2],['paper_account_preflight.php','paper_scan_universe.php'])
            self.assertNotIn('paper_account.php',calls)
            log=json.loads(next((state/'runs/paper-kr-recovery-v1-forward').glob('*.json')).read_text())
            self.assertEqual(log['account_preflight']['status'],'new_account')
            self.assertTrue(log['summary']['empty_universe'])
    def test_mismatch_stops_scan(self):
        with tempfile.TemporaryDirectory() as tmp:
            calls=[]
            def runner(cmd,**kw):
                calls.append(pathlib.Path(cmd[1]).name)
                if calls[-1]=='paper_account_preflight.php':raise subprocess.CalledProcessError(1,cmd,stderr='Pinned strategy changed')
                return SimpleNamespace(stdout='{"status":"saved"}')
            self.assertEqual(daily.update(ROOT/'config/paper-kr-recovery-v1.json',pathlib.Path(tmp),runner),1)
            self.assertNotIn('paper_scan_universe.php',calls)
