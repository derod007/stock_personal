import importlib.util
import json
import pathlib
import subprocess
import tempfile
import unittest
from types import SimpleNamespace
ROOT=pathlib.Path(__file__).resolve().parents[1]
spec=importlib.util.spec_from_file_location('roll_daily',ROOT/'bin/paper_daily.py')
daily=importlib.util.module_from_spec(spec);spec.loader.exec_module(daily)
class Rollout(unittest.TestCase):
    def test_paired_study_runs_after_zero_main_candidates_and_fails_independently(self):
        for fail in (False, True):
            with self.subTest(fail=fail), tempfile.TemporaryDirectory() as tmp:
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
                    return SimpleNamespace(stdout='{"status":"saved"}')
                self.assertEqual(daily.update(ROOT/'config/paper-kr-recovery-v2.json', state, runner), 0)
                self.assertNotIn('paper_account.php',calls)
                self.assertEqual(calls[-3:],['type1_track.php','trend_track.php','pullback_pair.php'])
                record = json.loads(next((state/'runs/paper-kr-recovery-v2-forward').glob('*.json')).read_text())
                self.assertEqual(record['status'], 'success')
                self.assertEqual(record['pullback_pair']['status'],'failed' if fail else 'saved')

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
            self.assertEqual(calls[-2:],['type1_track.php','trend_track.php'])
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
