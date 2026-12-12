#!/usr/bin/env python3
"""Extract exact integrated C18 production transfer methods for disposable loopback QA."""
import argparse,hashlib,json,pathlib
D=pathlib.Path(__file__).parent
p=argparse.ArgumentParser();p.add_argument('checkout',type=pathlib.Path);p.add_argument('--out',required=True,type=pathlib.Path);a=p.parse_args()
rel='packaging/prerequisites/setup-ui/Program.cs'
raw=(a.checkout/rel).read_bytes()
blob=hashlib.sha1(b'blob '+str(len(raw)).encode()+b'\0'+raw).hexdigest()
assert blob=='a99d77b0c0e1b5d96cd1ead59d813e7959c40632','EXACT_C18_SOURCE_BLOB_MISMATCH'
source=raw.decode('utf-8')
def section(start,end):
    assert source.count(start)==1,start
    i=source.index(start);k=source.index(end,i+len(start));return source[i:k]
parts={
 'artifact':section('internal sealed class LockedArtifact','internal enum OperationMode'),
 'identity':section('    private sealed record ResumeIdentity','    private readonly TextBox _root'),
 'transfer':section('    private async Task DownloadArtifactResumableAsync','    private void UpdateDownloadUi'),
 'verify':section('    private static bool VerifyFile','    private string? FindMariaServer')}
template=(D/'acquisition-client-harness.cs.txt').read_text(encoding='utf-8')
for key,value in parts.items():
    marker='/*EXACT_'+key.upper()+'*/';assert template.count(marker)==1;template=template.replace(marker,value)
a.out.mkdir(parents=True,exist_ok=False)
(a.out/'Program.cs').write_text(template,encoding='utf-8')
(a.out/'AcquisitionQa.csproj').write_text('<Project Sdk="Microsoft.NET.Sdk"><PropertyGroup><OutputType>Exe</OutputType><TargetFramework>net10.0</TargetFramework><ImplicitUsings>enable</ImplicitUsings><Nullable>enable</Nullable></PropertyGroup></Project>\n',encoding='utf-8')
(a.out/'extraction-receipt.json').write_text(json.dumps({'scope':'EXACT_INTEGRATED_C18_SOURCE_EXTRACTION','git_blob':blob,'source_path':rel,'sections':{k:hashlib.sha256(v.encode()).hexdigest() for k,v in parts.items()},'compiled':False},indent=2),encoding='utf-8')
print('Exact C18 methods extracted; compile and execute now required.')
