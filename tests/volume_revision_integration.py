"""Offline real CLI: accepted revisions never rewrite decisions or silently permit price changes."""
import copy, datetime, hashlib, json, os, pathlib, subprocess, tempfile

with tempfile.TemporaryDirectory() as tmp:
    root=pathlib.Path(tmp); data=root/'input';data.mkdir();state=root/'state'
    cfg=root/'config.json'
    config=json.loads(pathlib.Path('config/paper-kr-recovery-v2.json').read_text())
    config['symbols']={'TEST.KS':'fixture','OTHER.KS':'fixture'}
    cfg.write_text(json.dumps(config))
    first=datetime.datetime(2025,1,1,6,30,tzinfo=datetime.timezone.utc)
    bars=[{'available_at':int((first+datetime.timedelta(days=i)).timestamp()),'open':100,'high':102,'low':98,'close':100,'volume':1000} for i in range(65)]
    env=dict(os.environ,PAPER_STATE_DIR=str(state))
    cmd=['php','bin/paper_account.php','--config='+str(cfg),'--data='+str(data),'--mode=forward']
    path=state/'paper-kr-recovery-v2-forward.json'
    def write(rows,other=None):
        sources=[]
        for sym,series in [('TEST.KS',rows),('OTHER.KS',bars if other is None else other)]:
            raw=json.dumps(series).encode();(data/(sym+'.json')).write_bytes(raw)
            sources.append({'symbol':sym,'source':'fixture','sha256':hashlib.sha256(raw).hexdigest(),'fetched_at':'2025-05-01T00:00:00Z'})
        (data/'sources.json').write_text(json.dumps(sources))
    def run():
        subprocess.run(cmd,env=env,check=True,capture_output=True)
        return json.loads(path.read_bytes())
    def archive(h):
        raw=(state/'inputs'/(h+'.data')).read_bytes()
        assert hashlib.sha256(raw).hexdigest()==h
        return json.loads(raw)
    write(bars);initial=run();seed=path.read_bytes()
    revised=copy.deepcopy(bars);revised[30]['volume']=900
    write(revised);accepted=run()
    assert not accepted['state'].get('halted')
    assert accepted['events'][:-1]==initial['events']
    event=accepted['events'][-1];assert event['type']=='volume_revision_accepted'
    for key in ['frozen','last_snapshots','active','cash','equity','realized','last_session','closed_trades']:
        assert accepted['state'][key]==initial['state'][key],key
    assert archive(event['payload']['prior_history_hashes']['TEST.KS'])==initial['state']['history']['TEST.KS']
    report=archive(event['payload']['report_hash']);assert report['changes'][0]['fields'][0]['field']=='volume'
    assert accepted['state']['history']['TEST.KS'][30]['volume']==900
    html=subprocess.run(['php','-r',"$_GET=['account'=>'paper-kr-recovery-v2']; require 'paper_revisions.php';"],env=env,check=True,capture_output=True).stdout.decode('utf-8')
    assert '거래량만 바뀌어 정정을 수용했습니다' in html and '>900<' in html and '>1000<' in html
    same=path.read_bytes();run();assert path.read_bytes()==same,'repeat must be byte-identical'
    # Additional corrections, including a return to the original value, use the last accepted baseline.
    revised[30]['volume']=800;write(revised);twice=run()
    assert len(twice['events'])==len(accepted['events'])+1 and not twice['state'].get('halted')
    write(bars);restored=run();assert not restored['state'].get('halted')
    assert restored['events'][-1]['type']=='volume_revision_accepted'
    assert restored['state']['frozen']==initial['state']['frozen']
    # A new session uses revised volume in its input while all older decisions remain pinned.
    path.write_bytes(seed);future=copy.deepcopy(revised)
    future.append(dict(bars[-1],available_at=bars[-1]['available_at']+86400))
    write(future);later=run()
    assert later['state']['last_session']>initial['state']['last_session']
    for key,value in initial['state']['frozen'].items():assert later['state']['frozen'][key]==value
    assert later['state']['history']['TEST.KS'][30]['volume']==800
    # Reject the entire batch if any symbol has a price change or ambiguous structure.
    for case in ['price','mixed_symbols','missing','added','duplicate','null_volume','negative_volume','text_volume','metadata']:
        path.write_bytes(seed);changed=copy.deepcopy(revised);other=None
        if case=='price':changed[30]['close']=101
        if case=='mixed_symbols':other=copy.deepcopy(bars);other[30]['open']=99
        if case=='missing':changed.pop(30)
        if case=='added':changed.insert(30,dict(changed[30],available_at=changed[30]['available_at']-3600))
        if case=='duplicate':changed.insert(30,copy.deepcopy(changed[30]))
        if case=='null_volume':changed[30]['volume']=None
        if case=='negative_volume':changed[30]['volume']=-1
        if case=='text_volume':changed[30]['volume']='900'
        if case=='metadata':changed[30]['adjusted']=True
        write(changed,other);result=run()
        assert result['state']['halted'],case
        assert result['state']['history']==initial['state']['history'],case
        assert result['state']['frozen']==initial['state']['frozen'],case
        assert 'accepted_volume_inputs' not in result['state'],case
        assert result['events'][:-1]==initial['events'],case
        assert result['events'][-1]['type']=='data_revision',case
        before=path.read_bytes();p=subprocess.run(cmd,env=env,capture_output=True)
        assert p.returncode!=0 and path.read_bytes()==before,case
    # The established rolling-window prefix retention is unchanged.
    path.write_bytes(seed);write(bars[3:]);run();assert path.read_bytes()==seed
    # After acceptance, subsequent price revision is still blocked and the accepted history retained.
    path.write_bytes(seed);write(revised);base=run();prior=path.read_bytes()
    revised[30]['open']=99;write(revised);blocked=run()
    assert blocked['state']['halted'] and blocked['state']['history']==base['state']['history']
    assert blocked['state']['frozen']==initial['state']['frozen']
    # Real journal transaction adds a held position and pending order fixture; neither is rewritten.
    path.write_bytes(seed);write(bars)
    php=r"""require 'bin/bootstrap.php'; (new ChartEntryLab\PaperJournal(getenv('PAPER_STATE_DIR').'/paper-kr-recovery-v2-forward.json'))->transact(function(&$s,$emit){
        foreach(['TEST.KS'=>true,'OTHER.KS'=>false] as $symbol=>$filled){
            $s['active'][$symbol]=['filled'=>$filled,'quantity'=>5,'entry_fill'=>$filled?100:null,'reservation'=>$filled?0:500,'snapshot_key'=>$symbol.':'.$s['last_session'],'plan'=>['entry'=>100,'stop'=>90,'target'=>120]];
            $emit($filled?'fill':'order',['symbol'=>$symbol,'session'=>$s['last_session'],'quantity'=>5]);
        }
    });"""
    subprocess.run(['php','-r',php],env=env,check=True,capture_output=True)
    held=json.loads(path.read_bytes());write(copy.deepcopy(bars[:30])+[dict(bars[30],volume=900)]+copy.deepcopy(bars[31:]));kept=run()
    assert kept['state']['active']==held['state']['active'] and kept['events'][:-1]==held['events']
    # v1 and replay never opt into this policy, even for volume-only input changes.
    for account,mode in [('paper-kr-recovery-v1','forward'),('paper-kr-recovery-v2','replay')]:
        separate=root/(account+mode);env['PAPER_STATE_DIR']=str(separate)
        config['id']=account;cfg.write_text(json.dumps(config));cmd[-1]='--mode='+mode
        path=separate/(account+'-'+mode+'.json')
        write(bars);run();write(copy.deepcopy(bars[:30])+[dict(bars[30],volume=900)]+copy.deepcopy(bars[31:]));result=run()
        assert result['state']['halted'],(account,mode)
    print('VOLUME_REVISION_INTEGRATION_PASS: acceptance, immutable history evidence, repeat, further correction, future input, strict rejection, scope')
