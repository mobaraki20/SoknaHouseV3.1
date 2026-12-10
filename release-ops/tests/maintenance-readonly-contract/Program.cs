using System.IO.Compression;
using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using Sokna.Maintenance.Core;

// Read-only verifier regression. All archives, identity values and keys are
// ephemeral synthetic test inputs. No application, production package,
// operator inbox, installer, staging or activation is used.
if (Environment.GetEnvironmentVariable("GITHUB_ACTIONS") != "true" ||
    Environment.GetEnvironmentVariable("RUNNER_OS") != "Windows" ||
    Environment.GetEnvironmentVariable("SOKNA_READONLY_FIXTURE") != "YES")
    throw new InvalidOperationException("Disposable Windows CI only.");

var root = Path.Combine(Path.GetTempPath(), "sokna-readonly-fixture-" + Guid.NewGuid().ToString("N"));
var paths = new MaintenancePaths(Path.Combine(root, "fixture-state"));
Directory.CreateDirectory(paths.ReleaseSigningTrustRoot);
using var signer = ECDsa.Create(ECCurve.NamedCurves.nistP256);
using var unrelatedSigner = ECDsa.Create(ECCurve.NamedCurves.nistP256);
const string keyId = "ephemeral-unit-test";
File.WriteAllText(Path.Combine(paths.ReleaseSigningTrustRoot, keyId + ".spki.pem"), signer.ExportSubjectPublicKeyInfoPem());
var verifier = new ReleaseSetVerifierStager(paths);
var data = Encoding.UTF8.GetBytes("SYNTHETIC READ-ONLY UNIT TEST BYTES - NOT PRODUCT");
var baseline = new ReleaseComponentIdentity("fixture-origin", "fixture-0", new string('a',64), "fixture-schema", "fixture-head");
var identity = new InstalledReleaseIdentity(baseline, null, "0.3.30", "0.3.30", null, null);
var artifact = new ReleaseArtifact("artifacts/local/web.zip", ReleaseSetCanonicalizer.Sha256Hex(data), data.Length, "local-web", "web-tree-zip-v1");
var emptyArray = JsonSerializer.SerializeToElement(Array.Empty<string>());
var emptyObject = JsonSerializer.SerializeToElement(new Dictionary<string,string>());
var now = DateTimeOffset.UtcNow;
var manifest = new ReleaseSetManifest(
    ReleaseSetVerifierStager.Format, ReleaseSetVerifierStager.SchemaVersion,
    "QA_ONLY_NOT_INSTALL", "synthetic-readonly-unit-test", 1, "local_only",
    now.AddMinutes(-1), now.AddHours(1), false, false,
    new ReleaseSetSignature(ReleaseSetVerifierStager.SignatureAlgorithm, keyId, ""),
    new ReleaseSetRequirements("0.3.29", "0.3.29", null, null),
    new[] { new ReleaseBaseline(baseline, null) }, emptyObject,
    new Dictionary<string,ReleaseArtifact> { ["local-web"] = artifact }, emptyObject,
    new[] { new InstallPlanStep("preflight", "local", false) },
    new ReleaseCompatibility(emptyArray, 0, emptyObject, emptyObject),
    new ReleaseMutationPolicy("block", "block", "block"),
    new ReleaseDatabase(new ReleaseDatabaseSide(emptyArray, "db", "forbidden"), new ReleaseDatabaseSide(emptyArray, "db", "forbidden")),
    new ReleaseRecovery("rollback_or_discard_allowed", "retain_target_updater_forward_recovery_only",
        "authority_epoch_reenrollment_required", "clean_target_only", "fresh_reprovision_required", "credential_rotation_and_authority_epoch_required"),
    new ReleaseQualification("synthetic-not-qualified", false, false, false, false, false, false, false, false, 0),
    new PreUpdateBackupPolicy(true, 60, false, true, "reject_pre_mutation"));

int passed = 0;
void Check(bool ok, string name) {
    if (!ok) throw new Exception("FAIL " + name);
    Console.WriteLine("PASS " + name);
    passed++;
}
string StateFingerprint() {
    var files = Directory.EnumerateFiles(paths.DataRoot,"*",SearchOption.AllDirectories)
        .OrderBy(x=>x,StringComparer.Ordinal)
        .Select(x=>Path.GetRelativePath(paths.DataRoot,x)+":"+ReleaseSetCanonicalizer.Sha256Hex(File.ReadAllBytes(x)));
    var dirs = Directory.EnumerateDirectories(paths.DataRoot,"*",SearchOption.AllDirectories)
        .OrderBy(x=>x,StringComparer.Ordinal).Select(x=>Path.GetRelativePath(paths.DataRoot,x));
    return string.Join("\n",files.Concat(dirs));
}
var initialState = StateFingerprint();
string MakeFixture(string name, ReleaseSetManifest input, byte[]? content = null, bool extra = false, bool invalidSignature = false) {
    if(input.ForInstall || input.ProductionPass || input.Status != "QA_ONLY_NOT_INSTALL")
        throw new InvalidOperationException("Noninstallable synthetic fixtures only.");
    var blank = input with { Signature = input.Signature with { Value = "" } };
    var canonical = ReleaseSetCanonicalizer.CanonicalBytesWithBlankSignatureValue(JsonSerializer.SerializeToUtf8Bytes(blank,AtomicFile.JsonOptions));
    var sig = (invalidSignature ? unrelatedSigner : signer).SignData(canonical,HashAlgorithmName.SHA256,DSASignatureFormat.IeeeP1363FixedFieldConcatenation);
    var final = blank with { Signature = blank.Signature with { Value = Convert.ToBase64String(sig) } };
    var path = Path.Combine(root,name+".zip");
    using var zip=ZipFile.Open(path,ZipArchiveMode.Create);
    void Add(string p,byte[] b) { using var f=zip.CreateEntry(p).Open(); f.Write(b); }
    Add("release-set.json",JsonSerializer.SerializeToUtf8Bytes(final,AtomicFile.JsonOptions));
    Add("artifacts/local/web.zip",content??data);
    if(extra)Add("fixture-extra.txt",new byte[]{1});
    return path;
}
void Reject(string name, string expected, string path, InstalledReleaseIdentity? installed = null) {
    var before=StateFingerprint();
    try { verifier.VerifyOnly(path,installed??identity); }
    catch(InvalidDataException e) {
        Check(e.Message.Contains(expected,StringComparison.Ordinal),name);
        Check(StateFingerprint()==before,name+" leaves fixture state unchanged");
        return;
    }
    throw new Exception("FAIL unexpected read-only acceptance: "+name);
}
ReleaseSetManifest WithArtifact(ReleaseArtifact item) => manifest with { Artifacts = new Dictionary<string,ReleaseArtifact>{{"local-web",item}} };
try {
    var good=MakeFixture("valid-qa",manifest);
    var result=verifier.VerifyOnly(good,identity);
    Check(result.SignatureVerified && result.ArtifactIntegrityVerified && result.ExactBaselineVerified==true,
        "real Core read-only verifier accepts intact synthetic QA archive");
    Check(!result.PanelActivationReady && !result.SignedInstallIntent && !result.OperatorAuthorized &&
        !result.StagePerformed && !result.ActivationPerformed && !result.DatabaseMutationPerformed,
        "read-only QA result gives no installation or activation permission");
    Check(StateFingerprint()==initialState,"valid inspection leaves all fixture state unchanged");
    Reject("missing artifact component","Artifact identity/component/kind is invalid",MakeFixture("empty-component",WithArtifact(artifact with { Component = null! })));
    Reject("missing artifact kind","Artifact identity/component/kind is invalid",MakeFixture("empty-kind",WithArtifact(artifact with { Kind = null! })));
    Reject("changed payload hash","Artifact SHA256 mismatch",MakeFixture("changed-bytes",manifest,Enumerable.Repeat((byte)42,data.Length).ToArray()));
    Reject("changed payload length","Artifact size mismatch",MakeFixture("changed-length",manifest,new byte[]{1}));
    Reject("undeclared member","Unexpected file",MakeFixture("unexpected",manifest,extra:true));
    Reject("untrusted signature","signature verification failed",MakeFixture("untrusted",manifest,invalidSignature:true));
    Reject("wrong baseline","does not match any exact supported baseline",good,identity with { Local = baseline with { ManagedTreeSha256 = new string('b',64) } });
    Reject("older Supervisor","Maintenance Supervisor does not meet",good,identity with { MaintenanceSupervisorVersion = "0.3.28" });
    Reject("older Engine","Update Engine does not meet",good,identity with { UpdateEngineVersion = "0.3.28" });
    Reject("invalid backup failure policy","Pre-update backup failure policy must reject",MakeFixture("bad-backup",manifest with { PreUpdateBackupPolicy=manifest.PreUpdateBackupPolicy with { OnFailure="fixture-invalid" }}));
    Reject("rollback after DB boundary","Rollback after DB forward boundary must be forbidden",MakeFixture("bad-boundary",manifest with { Database=manifest.Database with { Local=manifest.Database.Local with { RollbackAfterBoundary="fixture-invalid" } }}));
    Check(StateFingerprint()==initialState && !Directory.Exists(paths.StagingRoot) && !Directory.Exists(paths.UpdateRoot) &&
        !File.Exists(paths.ReleaseSequenceStatePath) && !Directory.Exists(paths.OperationsRoot),
        "no stage, anti-rollback sequence, operation or update directory created");
    Console.WriteLine($"PASS {passed} controls: real Core VerifyOnly synthetic contract regression; actual HH, panel, activation, Native acceptance and release qualification NOT_RUN");
} finally {
    Directory.Delete(root,true);
}
