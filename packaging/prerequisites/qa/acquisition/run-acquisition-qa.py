#!/usr/bin/env python3
"""Run exact-method acquisition acceptance in a qualified .NET SDK environment.
Only disposable loopback traffic, no service installation or live system writes.
"""
import argparse,importlib.util,pathlib,shutil,subprocess,sys
D=pathlib.Path(__file__).parent
p=argparse.ArgumentParser();p.add_argument('checkout',type=pathlib.Path);p.add_argument('--out',required=True,type=pathlib.Path);a=p.parse_args()
if shutil.which('dotnet') is None:raise SystemExit('NOT_RUN: dotnet SDK is unavailable')
if shutil.which('openssl') is None:raise SystemExit('NOT_RUN: fixture OpenSSL unavailable')
subprocess.run([sys.executable,str(D/'prepare-acquisition-qa.py'),str(a.checkout),'--out',str(a.out)],check=True)
spec=importlib.util.spec_from_file_location('fixture',D/'acquisition-https-fixture.py');m=importlib.util.module_from_spec(spec);spec.loader.exec_module(m)
subprocess.run(['dotnet','build',str(a.out/'AcquisitionQa.csproj'),'-c','Release','--nologo'],check=True)
with m.running() as (srv,cert):
    subprocess.run(['dotnet','run','--project',str(a.out/'AcquisitionQa.csproj'),'-c','Release','--no-build','--',f'https://127.0.0.1:{srv.server_address[1]}',str(cert),str((a.out/'client-receipt.json').resolve())],check=True)
