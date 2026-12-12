#!/usr/bin/env python3
"""Disposable localhost HTTPS test fixture. No vendor downloads, no operational writes.
The --self-test checks the SERVER contract, not the C# client. The private key
exists only in the temporary fixture directory and is never archived.
"""
import argparse, contextlib, hashlib, http.client, http.server, json, pathlib, ssl, subprocess, tempfile, threading, time, urllib.parse
PAYLOAD = bytes(range(256))*2048
ETAG='"fixture-v1"'
PIN=hashlib.sha256(PAYLOAD).hexdigest()
class Fixture(http.server.ThreadingHTTPServer):
    daemon_threads=True
    def __init__(self,address,handler):
        super().__init__(address,handler);self.trace=[];self.guard=threading.Lock();self.seen={}
class Handler(http.server.BaseHTTPRequestHandler):
    protocol_version='HTTP/1.1'
    def log_message(self,*a): pass
    def do_GET(self):
        path=urllib.parse.urlsplit(self.path).path
        rng=self.headers.get('Range');validator=self.headers.get('If-Range')
        with self.server.guard:
            n=self.server.seen[path]=self.server.seen.get(path,0)+1
            self.server.trace.append({'path':path,'range':rng,'if_range':validator,'attempt':n})
        if path=='/trace':
            with self.server.guard: body=json.dumps(self.server.trace).encode()
            self.send_response(200);self.send_header('Content-Length',str(len(body)));self.end_headers();self.wfile.write(body);return
        if path=='/redirect':
            self.send_response(302);self.send_header('Location','/drop-a' if n==1 else '/drop-b');self.send_header('Content-Length','0');self.end_headers();return
        if path not in ('/drop','/drop-a','/drop-b','/ok','/no-etag','/no-etag-drop','/unsat','/bad-range','/wrong-hash','/ignore-range','/oversize','/gzip','/weak-etag','/weak-etag-drop','/slow'):
            self.send_error(404);return
        start=0
        if rng:
            try:
                assert rng.startswith('bytes=') and rng.endswith('-');start=int(rng[6:-1]);assert 0<=start<len(PAYLOAD)
            except (ValueError,AssertionError):
                self.send_response(416);self.send_header('Content-Range',f'bytes */{len(PAYLOAD)}');self.send_header('Content-Length','0');self.end_headers();return
        if rng and path=='/unsat':
            self.send_response(416);self.send_header('Content-Range',f'bytes */{len(PAYLOAD)}');self.send_header('Content-Length','0');self.end_headers();return
        partial=bool(rng and validator==ETAG and path not in ('/ignore-range','/no-etag','/no-etag-drop','/weak-etag','/weak-etag-drop'))
        if not partial:start=0
        body=PAYLOAD[start:]
        if path=='/wrong-hash':body=bytes([body[0]^1])+body[1:]
        if path=='/oversize':body+=b'X'
        self.send_response(206 if partial else 200)
        if path not in ('/no-etag','/no-etag-drop'):self.send_header('ETag',('W/' if path.startswith('/weak-etag') else '')+ETAG)
        if partial:self.send_header('Content-Range',f'bytes {start+(1 if path=="/bad-range" else 0)}-{len(PAYLOAD)-1}/{len(PAYLOAD)}')
        if path=='/gzip':self.send_header('Content-Encoding','gzip')
        self.send_header('Content-Length',str(len(body)));self.send_header('Content-Type','application/octet-stream')
        broken=path in ('/drop','/drop-a','/no-etag-drop','/weak-etag-drop') and n==1 and not partial
        if broken:self.send_header('Connection','close')
        self.end_headers()
        try:
            if path=='/slow' and not partial:
                for i in range(0,len(body),32768):
                    self.wfile.write(body[i:i+32768]);self.wfile.flush();time.sleep(0.1)
            else:self.wfile.write(body[:len(body)//2] if broken else body);self.wfile.flush()
        except (BrokenPipeError,ConnectionResetError,ssl.SSLError):pass
        if broken:self.close_connection=True
@contextlib.contextmanager
def running():
    with tempfile.TemporaryDirectory(prefix='sokna-acquisition-fixture-') as tmp:
        d=pathlib.Path(tmp);cert=d/'fixture.crt';key=d/'fixture.key'
        subprocess.run(['openssl','req','-x509','-newkey','rsa:2048','-sha256','-nodes','-days','1','-subj','/CN=localhost','-addext','subjectAltName=DNS:localhost,IP:127.0.0.1','-keyout',str(key),'-out',str(cert)],check=True,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
        ctx=ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER);ctx.load_cert_chain(cert,key)
        server=Fixture(('127.0.0.1',0),Handler);server.socket=ctx.wrap_socket(server.socket,server_side=True)
        t=threading.Thread(target=server.serve_forever,daemon=True);t.start()
        try:yield server,cert
        finally:server.shutdown();server.server_close();t.join()
def selftest():
    checks=[]
    def ok(name,value):
        assert value,name;checks.append(name)
    with running() as (srv,cert):
        port=srv.server_address[1];ctx=ssl.create_default_context(cafile=str(cert))
        def req(path,headers=None):
            con=http.client.HTTPSConnection('127.0.0.1',port,context=ctx,timeout=5)
            try:
                con.request('GET',path,headers=headers or {});r=con.getresponse();broken=False
                try:body=r.read()
                except http.client.IncompleteRead as e:body=e.partial;broken=True
                return r.status,dict(r.getheaders()),body,broken
            finally:con.close()
        s,h,b,x=req('/ok');ok('200 exact pinned payload',s==200 and hashlib.sha256(b).hexdigest()==PIN and h['ETag']==ETAG)
        s,h,b,x=req('/drop');ok('actual interrupted HTTPS body',s==200 and x and b==PAYLOAD[:len(PAYLOAD)//2]);prefix=b
        headers={'Range':f'bytes={len(prefix)}-','If-Range':ETAG,'Accept-Encoding':'identity'}
        s,h,b,x=req('/drop',headers);ok('206 correct Content-Range and SHA',s==206 and h['Content-Range']==f'bytes {len(prefix)}-{len(PAYLOAD)-1}/{len(PAYLOAD)}' and hashlib.sha256(prefix+b).hexdigest()==PIN)
        s,h,b,x=req('/unsat',headers);ok('416 range rejected',s==416 and h['Content-Range']==f'bytes */{len(PAYLOAD)}')
        s,h,b,x=req('/unsat');ok('full response after 416',s==200 and b==PAYLOAD)
        s,h,b,x=req('/bad-range',headers);ok('malformed Content-Range fixture',s==206 and h['Content-Range'].startswith(f'bytes {len(prefix)+1}-'))
        s,h,b,x=req('/no-etag-drop');ok('no strong validator on interrupted body',x and 'ETag' not in h)
        s,h,b,x=req('/no-etag-drop');ok('safe full retry without ETag',s==200 and b==PAYLOAD)
        s,h,b,x=req('/weak-etag-drop');ok('weak ETag interruption',x and h['ETag'].startswith('W/'))
        s,h,b,x=req('/weak-etag-drop');ok('weak ETag safe full retry',s==200 and b==PAYLOAD)
        s,h,b,x=req('/ignore-range',headers);ok('range ignored 200 full',s==200 and b==PAYLOAD)
        s,h,b,x=req('/ok',{'Range':headers['Range'],'If-Range':'"stale"'});ok('If-Range mismatch returns complete body',s==200 and b==PAYLOAD)
        s,h,b,x=req('/redirect');ok('first redirect target',s==302 and h['Location']=='/drop-a')
        s,h,b,x=req('/drop-a');ok('first target partial strong ETag',x and h['ETag']==ETAG)
        s,h,b,x=req('/redirect',headers);ok('changed redirect target',s==302 and h['Location']=='/drop-b')
        s,h,b,x=req('/drop-b',headers);ok('different resource may reuse ETag',s==206 and h['ETag']==ETAG)
        s,h,b,x=req('/wrong-hash');ok('same length wrong digest',len(b)==len(PAYLOAD) and hashlib.sha256(b).hexdigest()!=PIN)
        s,h,b,x=req('/oversize');ok('oversize response',len(b)==len(PAYLOAD)+1)
        s,h,b,x=req('/gzip');ok('unexpected content encoding',h['Content-Encoding']=='gzip')
        ok('loopback-only listener',srv.server_address[0]=='127.0.0.1')
        return {'scope':'HTTPS_FIXTURE_SERVER_ONLY_NOT_CSHARP_ACCEPTANCE','payload_size':len(PAYLOAD),'payload_sha256':PIN,'controls':checks,'passed':len(checks),'request_trace':srv.trace,'client_native_executed':False}
if __name__=='__main__':
    p=argparse.ArgumentParser();p.add_argument('--self-test',action='store_true');p.add_argument('--receipt',type=pathlib.Path);a=p.parse_args()
    if a.self_test:
        r=selftest();s=json.dumps(r,indent=2);print(s)
        if a.receipt:a.receipt.write_text(s+'\n')
    else:
        with running() as (srv,cert):
            print(json.dumps({'base_url':f'https://127.0.0.1:{srv.server_address[1]}','cert':str(cert),'payload_sha256':PIN,'payload_size':len(PAYLOAD)}),flush=True)
            # QA process controls lifetime through stdin, not an external server.
            import sys
            sys.stdin.read()
