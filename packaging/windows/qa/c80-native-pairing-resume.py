"""Disposable hosted Windows: actual Pairing script, exact 1.1.32 component
binaries, real SCM/DPAPI, synthetic loopback HTTP only. No business DB/spool.
"""
import hashlib,json,os,re,secrets,shutil,subprocess,sys,threading,time
from pathlib import Path
from http.server import BaseHTTPRequestHandler,ThreadingHTTPServer

class PairEndpoint:
    def __init__(self):
        self.lock=threading.Lock(); self.issued={}; self.active=None
        self.entered=threading.Event(); self.release=threading.Event()
        self.pause=''; self.once=False; self.current=None
        endpoint=self
        class Handler(BaseHTTPRequestHandler):
            def log_message(self,*args): pass
            def do_POST(self):
                try:
                    length=int(self.headers.get('Content-Length','0')); assert 0<length<131072
                    data=json.loads(self.rfile.read(length))
                    status,body,block=endpoint.dispatch(self.path,self.headers.get('Authorization',''),data)
                    if block:
                        endpoint.entered.set(); endpoint.release.wait(45)
                    raw=json.dumps(body).encode(); self.send_response(status);self.send_header('Content-Type','application/json');self.send_header('Content-Length',str(len(raw)));self.end_headers();self.wfile.write(raw)
                except (BrokenPipeError,ConnectionResetError,ConnectionAbortedError): pass
                except Exception:
                    self.send_error(500,'fixture rejected request')
        self.server=ThreadingHTTPServer(('127.0.0.1',0),Handler)
        self.origin=f'http://127.0.0.1:{self.server.server_port}/'
        self.thread=threading.Thread(target=self.server.serve_forever,daemon=True); self.thread.start()
    def issue(self,pause):
        with self.lock:
            self.entered.clear();self.release.clear();self.pause=pause;self.once=False
            code='ws1_'+secrets.token_hex(12)+'_'+secrets.token_hex(24)
            b=dict(format='sokna-windows-services-pairing-v1',schema_version=1,local_base_url=self.origin,local_bridge_allowed_origin=self.origin,runtime_token=secrets.token_hex(32),local_token=secrets.token_hex(32),print_agent_token=secrets.token_hex(32),runtime_triggers=[dict(key='maintenance.health',intervalSeconds=60)])
            self.issued[code]={'bundle':b,'confirmed':False,'id':'wsp-'+code[4:28],'exchange':0,'confirm':0,'probe':0}
            self.current=self.issued[code]
            return code,self.current
    def dispatch(self,path,auth,d):
        action=d.get('action'); block=False
        with self.lock:
            if path=='/internal/windows-services/v1/pairing.php':
                t=self.issued.get(d.get('pairing_code'))
                if not t:return 403,dict(success=False),False
                if action=='exchange':
                    if t['confirmed']:return 409,dict(success=False),False
                    t['exchange']+=1
                    if t is self.current and self.pause=='exchange' and not self.once:self.once=True;block=True
                    return 200,dict(success=True,bundle=t['bundle'],pairing_id=t['id']),block
                if action=='confirm':
                    if not t['exchange']:return 409,dict(success=False),False
                    idem=t['confirmed']; t['confirmed']=True;t['confirm']+=1;self.active=t
                    if t is self.current and self.pause=='confirm' and not self.once:self.once=True;block=True
                    return 200,dict(success=True,confirmed=True,pairing_id=t['id'],idempotent=idem),block
                return 409,dict(success=False),False
            if path.startswith('/print-agent/v4/api.php'):
                t=self.active
                if not t or auth!='Bearer '+t['bundle']['print_agent_token']:return 401,dict(success=False),False
                if action=='probe':
                    t['probe']+=1
                    if t is self.current and self.pause=='probe' and not self.once:self.once=True;block=True
                    return 200,dict(success=True,protocol_version=4,minimum_agent_version='6.2.0',recommended_agent_version='6.2.13',capabilities=['durable_claim','durable_accept','attempt_status'],destinations=[],server_time='2026-12-20T00:00:00Z'),block
                if action=='heartbeat':return 200,dict(success=True,destinations=[]),False
                # Explicitly no claim or spool work in this fixture.
                if action=='claim':return 200,dict(success=True,jobs=[]),False
                return 409,dict(success=False),False
            return 404,dict(success=False),False
    def close(self):
        self.release.set();self.server.shutdown();self.server.server_close();self.thread.join(5)

def safe_error(err):
    return re.sub(r"ws1_[a-f0-9]{24}_[a-f0-9]{48}|[a-f0-9]{64}","[REDACTED]",err.decode(errors="replace"))[-1000:]

def sha(p):
    with open(p,'rb') as f:return hashlib.file_digest(f,'sha256').hexdigest()

def run_native(shell):
    import winreg
    assert os.name=='nt' and os.environ.get('GITHUB_ACTIONS')=='true' and os.environ.get('RUNNER_ENVIRONMENT')=='github-hosted'
    tmp=Path(os.environ['RUNNER_TEMP']).resolve();shell=shell.resolve();assert shell.is_relative_to(tmp)
    root=tmp/'c80-native-pairing';assert not root.exists();root.mkdir()
    result=tmp/'c80-native-pairing-receipt';result.mkdir()
    data=root/'data';install=root/'install';install.mkdir();data.mkdir()
    manifest=json.loads((shell/'payload-manifest.json').read_text(encoding='utf-8-sig'))
    assert manifest['package_version']=='1.1.32'
    for r in manifest['files']:
        p=(shell/r['path']).resolve();assert p.is_relative_to(shell) and p.is_file() and p.stat().st_size==r['size'] and sha(p)==r['sha256']
    for a,b in [('_payload/runtime','Runtime'),('_payload/print-worker','PrintAgent')]:shutil.copytree(shell/a,install/b)
    runtime=install/'Runtime/SoknaRuntimeService.exe';printer=install/'PrintAgent/Service/Sokna.PrintAgent.Service.exe'
    assert sha(printer)=='22b35ade1053dc5b3b9e9a8cf10c0897c4f5b6ffb536d6a160f6ba1cc7370995'
    script=Path('packaging/windows/scripts/pair-windows-services.ps1').resolve();assert script.is_file()
    for name in ['SoknaRuntime','SoknaPrintWorker','SoknaPrintAgent6','SoknaMaintenanceSupervisor']:
        assert subprocess.run(['sc.exe','query',name],capture_output=True).returncode==1060,'EXISTING_SERVICE_REFUSED'
    for key in [r'SOFTWARE\Sokna\Local\PrintWorker',r'SOFTWARE\Sokna\PrintAgent']:
        try:
            with winreg.OpenKey(winreg.HKEY_LOCAL_MACHINE,key,0,winreg.KEY_READ|winreg.KEY_WOW64_64KEY):raise RuntimeError('EXISTING_PRINT_REGISTRY_REFUSED')
        except FileNotFoundError:pass
    for n in ('SOKNA_PRINT_WORKER_DATA_ROOT','SOKNA_PRINT_AGENT_DATA_ROOT'):assert not os.environ.get(n),'EXISTING_ENV_REFUSED'
    key=r'SOFTWARE\Sokna\Local\PrintWorker'; created=[]; endpoint=PairEndpoint();p=None
    def ps(code):
        return subprocess.check_output(['powershell.exe','-NoProfile','-NonInteractive','-Command',code],text=True,timeout=30).strip()
    def sc(*args):subprocess.run(['sc.exe',*args],check=True,capture_output=True,timeout=60)
    def status(name):return ps(f'(Get-Service -Name {name}).Status.ToString()')
    def disabled(name):return ps(f"(Get-ItemProperty 'HKLM:\\SYSTEM\\CurrentControlSet\\Services\\{name}').Start")=='4'
    def plan(code,origin):
        path=root/('plan-'+secrets.token_hex(8)+'.json');path.write_text(json.dumps(dict(format='sokna-windows-services-pair-plan-v1',schema_version=1,install_root=str(install),data_root=str(data),pairing_base_url=origin,pairing_code=code,start_when_paired=True)),encoding='utf-8');return path
    def launch(path):return subprocess.Popen(['powershell.exe','-NoProfile','-NonInteractive','-ExecutionPolicy','Bypass','-File',str(script),'-PlanFile',str(path)],stdout=subprocess.PIPE,stderr=subprocess.PIPE)
    try:
        with winreg.CreateKeyEx(winreg.HKEY_LOCAL_MACHINE,key,0,winreg.KEY_SET_VALUE|winreg.KEY_WOW64_64KEY) as k:winreg.SetValueEx(k,'DataRoot',0,winreg.REG_SZ,str(data/'print-worker'))
        config=data/'runtime/runtime-config.json';config.parent.mkdir();(data/'setup').mkdir()
        statepath=data/'setup/windows-services-state.json';checkpoint=data/'setup/pairing-resume-v1/checkpoint.dpapi'
        statepath.write_text(json.dumps(dict(format='sokna-windows-services-install-state-v2',package_owner='windows-services-packaging',package_version='1.1.32',install_root=str(install),data_root=str(data),paired=False,transaction_id='ci-native-original',component_actions=[dict(component_id='runtime',action='KEEP')])),encoding='utf-8')
        for name,cmd in [('SoknaRuntime',f'"{runtime}" --config "{config}"'),('SoknaPrintWorker',f'"{printer}"')]:
            sc('create',name,'binPath=',cmd,'start=','demand','obj=','LocalSystem');created.append(name)
            with winreg.OpenKey(winreg.HKEY_LOCAL_MACHINE,r'SYSTEM\CurrentControlSet\Services'+'\\'+name) as k:assert winreg.QueryValueEx(k,'ImagePath')[0]==cmd
        checks=[]
        for pause in ('exchange','confirm','probe'):
            code,t=endpoint.issue(pause);p=launch(plan(code,endpoint.origin))
            deadline=time.monotonic()+120
            while not endpoint.entered.wait(.1):
                if p.poll() is not None:
                    # No plan content/token is recorded in artifacts; error is sanitized.
                    _,err=p.communicate(); raise RuntimeError('PAIRING_BEFORE_BOUNDARY_FAILED: '+safe_error(err))
                if time.monotonic()>deadline:raise RuntimeError('PAIRING_BOUNDARY_TIMEOUT_'+pause)
            p.kill();p.wait(20);p.communicate();p=None;endpoint.release.set()
            assert checkpoint.is_file() and statepath.is_file()
            pending=json.loads(statepath.read_text(encoding='utf-8-sig'))
            if pause=='exchange':
                assert not pending['paired'] and not pending.get('pending_pairing_id')
                assert all(status(n)=='Stopped' and not disabled(n) for n in created)
                assert t['exchange']==1 and not t['confirmed']
                token_hash=None
            else:
                assert pending['pending_pairing_id']==t['id'] and not pending['paired']
                assert pending['pairing_phase']==('confirm_pending' if pause=='confirm' else 'confirmed_start_pending')
                assert all(status(n)=='Stopped' and disabled(n) for n in created)
                assert t['exchange']==1 and t['confirmed']
                token_hash=sha(data/'print-worker/secret.dat')
            old_hash=sha(checkpoint)
            p=launch(plan('',''));out,err=p.communicate(timeout=120);exit_code=p.returncode;p=None
            if exit_code:raise RuntimeError('PAIRING_RESUME_FAILED: '+safe_error(err))
            final=json.loads(statepath.read_text(encoding='utf-8-sig'))
            assert final['paired'] and final['pairing_phase']=='confirmed' and final['last_pairing_id']==t['id']
            assert final['format']=='sokna-windows-services-install-state-v2' and final['transaction_id']=='ci-native-original' and final['component_actions'][0]['action']=='KEEP'
            assert not checkpoint.exists() and (token_hash is None or sha(data/'print-worker/secret.dat')==token_hash)
            assert all(status(n)=='Running' for n in created) and t['exchange']==(2 if pause=='exchange' else 1) and t['confirm']==(1 if pause=='exchange' else 2) and t['probe']>=1
            checks.append(dict(boundary=pause,actual_process_killed=True,scm_fenced_before_retry=pause!='exchange',same_ticket_confirmed=True,exchange_count=t['exchange'],credential_ciphertext_unchanged=token_hash is not None,checkpoint_removed=True,native_services_running=True,v2_receipt_preserved=True,checkpoint_sha256=old_hash))
        # Re-provision with the old DPAPI file held open without delete sharing.
        # Actual File.Move in SecretStore fails after config/runtime token writes.
        import ctypes
        from ctypes import wintypes
        k32=ctypes.WinDLL('kernel32',use_last_error=True)
        k32.CreateFileW.argtypes=[wintypes.LPCWSTR,wintypes.DWORD,wintypes.DWORD,wintypes.LPVOID,wintypes.DWORD,wintypes.DWORD,wintypes.HANDLE]
        k32.CreateFileW.restype=wintypes.HANDLE
        k32.CloseHandle.argtypes=[wintypes.HANDLE];k32.CloseHandle.restype=wintypes.BOOL
        secret=data/'print-worker/secret.dat'
        old_secret=sha(secret);old_runtime=sha(data/'runtime/runtime-token.private')
        code,t=endpoint.issue('')
        h=k32.CreateFileW(str(secret),0x80000000,1,None,3,0,None)
        assert h not in (None,ctypes.c_void_p(-1).value),'FIXTURE_LOCK_FAILED'
        try:
            p=launch(plan(code,endpoint.origin));out,err=p.communicate(timeout=120);exit_code=p.returncode;p=None
            assert exit_code!=0 and checkpoint.is_file(),'PROVISION_FAILURE_NOT_OBSERVED'
            pending=json.loads(statepath.read_text(encoding='utf-8-sig'))
            assert pending['pairing_phase']=='credentials_pending' and pending['pending_pairing_id']==t['id'] and not pending['paired']
            assert all(status(n)=='Stopped' and disabled(n) for n in created)
            assert sha(secret)==old_secret and sha(data/'runtime/runtime-token.private')!=old_runtime
            assert t['exchange']==1 and t['confirm']==0
        finally:k32.CloseHandle(h)
        p=launch(plan('',''));out,err=p.communicate(timeout=120);exit_code=p.returncode;p=None
        if exit_code:raise RuntimeError('PARTIAL_PROVISION_RESUME_FAILED: '+safe_error(err))
        final=json.loads(statepath.read_text(encoding='utf-8-sig'))
        assert final['paired'] and final['last_pairing_id']==t['id'] and final['transaction_id']=='ci-native-original'
        assert not checkpoint.exists() and sha(secret)!=old_secret and t['exchange']==1 and t['confirm']==1
        assert all(status(n)=='Running' for n in created)
        checks.append(dict(boundary='actual_dpapi_file_sharing_failure',partial_runtime_provision=True,scm_fenced_before_retry=True,same_ticket_confirmed=True,exchange_count=1,checkpoint_removed=True,native_services_running=True))
        (result/'receipt.json').write_text(json.dumps(dict(status='PASS_NATIVE_PAIRING_PROCESS_RESUME_SYNTHETIC_HTTP_ONLY',source_commit=os.environ['GITHUB_SHA'],accepted_component_version='1.1.32',runtime_sha256=sha(runtime),print_sha256=sha(printer),checks=checks,actual_scm=True,actual_dpapi=True,actual_product_db=False,actual_recovery_gui=False,actual_spool=False,operational_ready=False,production_authorized=False),indent=2))
    finally:
        if p is not None and p.poll() is None:p.kill();p.wait(20)
        endpoint.close()
        for n in reversed(created):
            subprocess.run(['sc.exe','stop',n],capture_output=True,timeout=30);subprocess.run(['sc.exe','delete',n],capture_output=True,timeout=30)
        try:winreg.DeleteKeyEx(winreg.HKEY_LOCAL_MACHINE,key,winreg.KEY_WOW64_64KEY)
        except FileNotFoundError:pass

if __name__=='__main__':run_native(Path(sys.argv[1]))
