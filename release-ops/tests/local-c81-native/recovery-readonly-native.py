#!/usr/bin/env python3
"""Read-only native Recovery Console compatibility, without Web or product installation.
No stage, activation, synthetic qualification or trust changes.
"""
import hashlib, json, os, pathlib, shutil, socket, subprocess, time, urllib.request, urllib.error

P=pathlib.Path
H=lambda p: hashlib.sha256(p.read_bytes()).hexdigest()
PAIR={'SoknaMaintenanceSupervisor.exe':'357d2dfd9b40c3925a8143d1f476f476efed56a658125788794b9e3713170001',
      'SoknaMaintenanceUpdateEngine.exe':'e781be1e8d4cd5c1d3036f11bf6f2d14a30b291e1dcd678667c1eda63db64a04'}
CONSOLE='368ea590a52b895d409d0bbc23926eebd58f512ac73a75dffac8163e5dc682dd'

def need(ok,why):
    if not ok: raise RuntimeError(why)
def main():
    need(os.name=='nt' and os.getenv('GITHUB_ACTIONS')=='true' and os.getenv('RUNNER_ENVIRONMENT')=='github-hosted' and os.getenv('RUNNER_OS')=='Windows','DISPOSABLE_ONLY')
    tmp=P(os.environ['RUNNER_TEMP']).resolve()
    out=tmp/'recovery-readonly-receipt'; out.mkdir()
    lab=tmp/'recovery-readonly-lab'; lab.mkdir()
    root=lab/'state'
    report=dict(status='FAIL',scope='EXACT_PRESERVED_RECOVERY_CONSOLE_AND_0331_SUPERVISOR_READONLY_WEB_ABSENT',checks={},binary_sha256={**PAIR,'SoknaMaintenanceRecoveryConsole.exe':CONSOLE},actual_web_cutover_tested=False,actual_panel_activation_tested=False,distribution_authorized=False)
    def save(): (out/'receipt.json').write_text(json.dumps(report,indent=2)+'\n',encoding='utf-8')
    def check(v,k):
        report['checks'][k]=bool(v);save();need(v,k);print('PASS '+k,flush=True)
    def ps(code):
        r=subprocess.run(['pwsh','-NoProfile','-NonInteractive','-Command',code],capture_output=True,timeout=20)
        need(r.returncode==0,'RUNNER_STATE_QUERY');return r.stdout.decode('utf-8-sig').strip()
    def one(base,name,digest):
        files=list(base.rglob(name));need(len(files)==1 and H(files[0])==digest,'EXACT_BINARY_'+name.split('.')[0]);return files[0]
    def file_digest(p): return H(p) if p.is_file() else None
    def guard_snapshot():
        return {n:file_digest(root/n) for n in ('supervisor-state.json','maintenance-journal.jsonl','control-plane.json','installed-release-identity.json','update/release-sequence.json')}
    def no_package_state():
        return not any((root/n).exists() for n in ('installed-release-identity.json','update/release-sequence.json','staging/release-sets','local-slots/phase3-state.json','local-slots/migration-state.json'))
    def absent_web():
        return ps("@(Get-Process -Name httpd,apache,apache2 -ErrorAction SilentlyContinue).Count")== '0'
    proc=None
    try:
        # Exact preexisting artifact bytes, not a new binary or altered trust store.
        pair=tmp/'recovery-readonly-pair'; con=one(tmp/'recovery-readonly-console','SoknaMaintenanceRecoveryConsole.exe',CONSOLE)
        fixed={name:one(pair,name,digest) for name,digest in PAIR.items()}
        for name,path in fixed.items(): shutil.copyfile(path,lab/name)
        shutil.copyfile(con,lab/con.name)
        check(all(H(lab/n)==h for n,h in report['binary_sha256'].items()),'exact_published_pair_and_preserved_console')
        check(ps("@(Get-Service -Name 'Sokna*' -ErrorAction SilentlyContinue).Count")=='0' and not (P(os.environ['ProgramData'])/'SOKNA').exists() and absent_web(),'fresh_runner_no_sokna_services_or_web')
        with socket.socket() as sock:
            sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
        # An empty separate state directory; application Web is never launched.
        with (lab/'supervisor.stdout').open('wb') as stdout,(lab/'supervisor.stderr').open('wb') as stderr:
            proc=subprocess.Popen([str(lab/'SoknaMaintenanceSupervisor.exe'),'--data-root',str(root),'--port',str(port)],cwd=lab,stdout=stdout,stderr=stderr)
            opener=urllib.request.build_opener(urllib.request.ProxyHandler({}))
            ready=False
            for _ in range(45):
                need(proc.poll() is None,'SUPERVISOR_EXITED')
                try:
                    opener.open(f'http://127.0.0.1:{port}/v1/health',timeout=2).close()
                except urllib.error.HTTPError as e:
                    body=json.loads(e.read());ready=e.code==401 and body.get('code')=='AUTH_HEADERS_INVALID'
                    if ready and (root/'control-plane.json').is_file(): break
                except (urllib.error.URLError,OSError): pass
                time.sleep(1)
            check(ready and (root/'control-plane.json').is_file(),'supervisor_ready_unsigned_read_rejected')
            descriptor=json.loads((root/'control-plane.json').read_bytes())
            check(descriptor['base_url']==f'http://127.0.0.1:{port}/' and descriptor['supervisor_version'].startswith('0.3.31'),'authentic_loopback_descriptor')
            def console(command):
                r=subprocess.run([str(lab/con.name),'--data-root',str(root),command],cwd=lab,capture_output=True,timeout=25)
                try: body=json.loads(r.stdout.decode('utf-8-sig'))
                except Exception: raise RuntimeError('CONSOLE_JSON_'+command.upper()) from None
                return r.returncode,body
            # The real console creates its own authenticated read requests.
            ec,health=console('health')
            # Only bounded protocol/status fields, never instance IDs, paths, credentials, or raw response.
            report['health_observation']={'exit_code':ec,'ok':health.get('ok'),'state':health.get('state'),'code':health.get('code'),'protocol':health.get('protocol'),'data_keys':sorted(health.get('data',{}).keys()),'version':health.get('data',{}).get('supervisor_version'),'loopback_only':health.get('data',{}).get('loopback_only'),'database_mutation_enabled':health.get('data',{}).get('database_mutation_enabled')};save()
            print('HEALTH_OBSERVATION '+json.dumps(report['health_observation']),flush=True)
            check(ec==0 and health.get('ok') is True and health['data']['supervisor_version'].startswith('0.3.31') and health['data']['loopback_only'] is True and health['data']['database_mutation_enabled'] is False,'original_console_authenticated_health')
            snapshot=guard_snapshot()
            ec,status=console('status')
            check(ec==0 and status.get('ok') is True and isinstance(status['data']['authoritative_state'],dict),'original_console_authoritative_status')
            ec,recovery=console('recovery')
            check(ec==0 and recovery.get('ok') is True and recovery['data']['web_required'] is False and recovery['data']['database_mutation_enabled'] is False and 'inspect_status' in recovery['data']['safe_actions'],'original_console_recovery_read_without_web')
            ec,journal=console('journal')
            check(ec==0 and journal.get('ok') is True and journal['data']['last_sequence']>0,'original_console_live_journal_read')
            check(guard_snapshot()==snapshot and no_package_state() and absent_web(),'online_reads_no_durable_mutation')
            # Only the process created by this disposable test is stopped.
            proc.terminate();proc.wait(timeout=15)
            stopped=guard_snapshot()
            ec,offline=console('status')
            check(ec==1 and offline.get('ok') is True and offline['code']=='OFFLINE_READ_ONLY_FALLBACK' and offline['data']['web_required'] is False and offline['data']['mutations_enabled'] is False,'original_console_offline_fallback')
            check(offline['data']['journal_sequence']==journal['data']['last_sequence'] and offline['data']['authoritative_state_snapshot']==status['data']['authoritative_state'],'offline_snapshot_and_journal_match_live_read')
            check(guard_snapshot()==stopped and no_package_state() and absent_web(),'offline_read_no_durable_mutation')
            # An uninitialized isolated root must not be reported healthy.
            empty=lab/'never_initialized'
            r=subprocess.run([str(lab/con.name),'--data-root',str(empty),'status'],cwd=lab,capture_output=True,timeout=25)
            b=json.loads(r.stdout.decode('utf-8-sig'))
            check(r.returncode==3 and b.get('ok') is False and b['code']=='SUPERVISOR_STATE_UNAVAILABLE' and b['data']['mutations_enabled'] is False and not empty.exists(),'uninitialized_root_fail_closed')
        check(ps("@(Get-Service -Name 'Sokna*' -ErrorAction SilentlyContinue).Count")=='0' and not (P(os.environ['ProgramData'])/'SOKNA').exists() and absent_web(),'no_machine_install_or_web_mutation')
        report.update(status='PASS',console_version='0.1.1',supervisor_version='0.3.31',web_started=False,supervisor_stopped=True);save()
    except Exception as e:
        report['failure']=str(e) if isinstance(e,RuntimeError) and str(e).replace('_','').isalnum() else type(e).__name__
        save();raise RuntimeError(report['failure']) from None
    finally:
        if proc is not None and proc.poll() is None: proc.terminate();proc.wait(timeout=15)
        shutil.rmtree(lab,ignore_errors=True)
if __name__=='__main__':main()
