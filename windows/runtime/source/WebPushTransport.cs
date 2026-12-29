using System.Collections.Concurrent;
using System.Globalization;
using System.Text.Encodings.Web;
using System.Net;
using System.Net.Http.Headers;
using System.Security.Cryptography;
using System.Text;
using System.Text.Json;

namespace Sokna.Runtime;

/// <summary>
/// First-party Web Push transport hosted by SoknaRuntime. It accepts requests
/// only on the Runtime loopback listener; it does not persist subscriptions,
/// queue notifications, or expose a public HTTP endpoint.
/// </summary>
internal static class WebPushTransport
{
    private const int MaxRequestBytes = 262144;
    private const int MaxSubscriptions = 20;
    private const int EndpointTimeoutMilliseconds = 2100;
    private static readonly JsonSerializerOptions JsonOptions = new() { PropertyNamingPolicy = JsonNamingPolicy.CamelCase, Encoder = JavaScriptEncoder.UnsafeRelaxedJsonEscaping };
    private static readonly HashSet<string> ExactHosts = new(StringComparer.OrdinalIgnoreCase)
    {
        "fcm.googleapis.com",
        "updates.push.services.mozilla.com",
        "push.services.mozilla.com",
        "web.push.apple.com",
        "notify.windows.com"
    };
    private static readonly HttpClient PushHttp = new(new HttpClientHandler
    {
        AllowAutoRedirect = false,
        UseCookies = false,
        AutomaticDecompression = DecompressionMethods.None
    }) { Timeout = Timeout.InfiniteTimeSpan };

    private sealed record Subscription(string EndpointHash, string EndpointUrl, string P256dh, string Auth);
    private sealed record EndpointResult(string endpoint_hash, int status_code, string state);
    private sealed record Endpoint(string Host, Uri Uri, string Audience);
    private sealed class PushException(string code) : Exception(code)
    {
        public string Code { get; } = code;
    }

    public static async Task HandleRequestAsync(HttpListenerContext context, CancellationToken cancellationToken)
    {
        if (!string.Equals(context.Request.HttpMethod, "POST", StringComparison.OrdinalIgnoreCase))
        {
            await WriteJson(context, 405, new { success = false, code = "method_not_allowed" });
            return;
        }
        if (context.Request.ContentLength64 > MaxRequestBytes)
        {
            await WriteJson(context, 413, new { success = false, code = "push_request_too_large" });
            return;
        }
        var contentType = context.Request.ContentType ?? "";
        if (!contentType.StartsWith("application/json", StringComparison.OrdinalIgnoreCase))
        {
            await WriteJson(context, 415, new { success = false, code = "push_content_type_invalid" });
            return;
        }

        try
        {
            var raw = await ReadLimited(context.Request.InputStream, cancellationToken);
            using var document = JsonDocument.Parse(raw);
            var root = document.RootElement;
            if (root.ValueKind != JsonValueKind.Object) throw new PushException("push_request_invalid");

            var publicKey = RequiredString(root, "vapid_public_key", 256);
            var privatePem = RequiredPem(root, "vapid_private_pem", 8192);
            var subject = RequiredString(root, "vapid_subject", 512);
            ValidateCredentials(publicKey, privatePem, subject);

            var notificationElement = RequiredObject(root, "notification");
            var title = OptionalString(notificationElement, "title", 360, "سکنا", true);
            var body = OptionalString(notificationElement, "body", 1200, "", true);
            var url = OptionalString(notificationElement, "url", 2048, "/");
            if (url.Length == 0) url = "/";
            if (body.Length == 0 || !url.StartsWith("/", StringComparison.Ordinal) || url.StartsWith("//", StringComparison.Ordinal) || url.Contains('\\'))
                throw new PushException("push_notification_invalid");

            var actions = new List<JsonElement>();
            if (notificationElement.TryGetProperty("actions", out var actionArray) && actionArray.ValueKind == JsonValueKind.Array)
            {
                foreach (var action in actionArray.EnumerateArray().Take(2))
                {
                    if (action.ValueKind == JsonValueKind.Object) actions.Add(action.Clone());
                }
            }

            var idempotencyKey = RequiredString(root, "idempotency_key", 128);
            var urgency = OptionalString(root, "urgency", 16, "normal");
            if (urgency is not ("very-low" or "low" or "normal" or "high")) urgency = "normal";
            if (!root.TryGetProperty("ttl_seconds", out var ttlElement) || !ttlElement.TryGetInt32(out var ttlValue) || ttlValue <= 0)
                throw new PushException("push_ttl_invalid");
            var ttl = Math.Min(ttlValue, 86400);
            if (!root.TryGetProperty("budget_ms", out var budgetElement) || !budgetElement.TryGetInt32(out var budget) || budget < 150 || budget > 2700)
                throw new PushException("push_budget_invalid");
            using var batchDeadline = CancellationTokenSource.CreateLinkedTokenSource(cancellationToken);
            batchDeadline.CancelAfter(budget);

            var subscriptionsElement = RequiredArray(root, "subscriptions");
            var subscriptions = new List<Subscription>();
            foreach (var item in subscriptionsElement.EnumerateArray())
            {
                if (item.ValueKind != JsonValueKind.Object) throw new PushException("push_subscription_invalid");
                var endpointUrl = RequiredString(item, "endpoint_url", 3000);
                var p256dh = RequiredString(item, "p256dh_key", 255);
                var auth = RequiredString(item, "auth_secret", 255);
                var endpointHash = OptionalString(item, "endpoint_hash", 64, "");
                var calculatedHash = Convert.ToHexString(SHA256.HashData(Encoding.UTF8.GetBytes(endpointUrl.Trim()))).ToLowerInvariant();
                if (endpointHash.Length == 0) endpointHash = calculatedHash;
                if (endpointHash.Length != 64 || !FixedEquals(endpointHash.ToLowerInvariant(), calculatedHash))
                    throw new PushException("push_subscription_hash_invalid");
                if (subscriptions.Any(x => x.EndpointHash == endpointHash.ToLowerInvariant())) throw new PushException("push_subscription_duplicate");
                subscriptions.Add(new Subscription(endpointHash.ToLowerInvariant(), endpointUrl.Trim(), p256dh, auth));
                if (subscriptions.Count > MaxSubscriptions) throw new PushException("push_batch_limit_exceeded");
            }

            if (subscriptions.Count == 0)
            {
                await WriteJson(context, 200, new { results = Array.Empty<EndpointResult>() });
                return;
            }

            var results = new ConcurrentBag<EndpointResult>();
            var notification = new
            {
                title,
                body,
                url,
                actions = actions.ToArray()
            };
            var payload = JsonSerializer.SerializeToUtf8Bytes(new
            {
                notification,
                idempotency_key = idempotencyKey
            }, JsonOptions);

            if (payload.Length > 3000) throw new PushException("push_payload_too_large");

            try { await Parallel.ForEachAsync(
                subscriptions,
                new ParallelOptions { MaxDegreeOfParallelism = MaxSubscriptions, CancellationToken = batchDeadline.Token },
                async (subscription, token) =>
                {
                    results.Add(await SendOne(subscription, payload, publicKey, privatePem, subject, idempotencyKey, ttl, urgency, token));
                }); } catch (OperationCanceledException) when (batchDeadline.IsCancellationRequested) { }

            var returned = results.ToDictionary(x => x.endpoint_hash, StringComparer.Ordinal);
            var ordered = subscriptions.Select(x => returned.TryGetValue(x.EndpointHash, out var result) ? result : new EndpointResult(x.EndpointHash, 0, "transient")).ToArray();
            await WriteJson(context, 200, new { results = ordered });
        }
        catch (JsonException)
        {
            await WriteJson(context, 400, new { success = false, code = "push_request_invalid" });
        }
        catch (PushException ex)
        {
            await WriteJson(context, 422, new { success = false, code = ex.Code });
        }
        catch (OperationCanceledException) when (cancellationToken.IsCancellationRequested)
        {
            await WriteJson(context, 503, new { success = false, code = "runtime_stopping" });
        }
        catch
        {
            await WriteJson(context, 503, new { success = false, code = "push_sender_unavailable" });
        }
    }

    private static async Task<EndpointResult> SendOne(
        Subscription subscription,
        byte[] payload,
        string vapidPublic,
        string vapidPrivate,
        string subject,
        string idempotencyKey,
        int ttl,
        string urgency,
        CancellationToken serviceCancellation)
    {
        try
        {
            var endpoint = ParseEndpoint(subscription.EndpointUrl);
            var body = EncryptPayload(payload, subscription.P256dh, subscription.Auth);
            var jwt = BuildVapidJwt(endpoint.Audience, vapidPrivate, subject);
            var topic = Base64Url(SHA256.HashData(Encoding.UTF8.GetBytes(idempotencyKey)).AsSpan(0, 16).ToArray());

            using var request = new HttpRequestMessage(HttpMethod.Post, endpoint.Uri);
            request.Content = new ByteArrayContent(body);
            request.Content.Headers.ContentType = new MediaTypeHeaderValue("application/octet-stream");
            request.Content.Headers.ContentEncoding.Add("aes128gcm");
            request.Headers.TryAddWithoutValidation("Authorization", "vapid t=" + jwt + ", k=" + vapidPublic);
            request.Headers.TryAddWithoutValidation("TTL", ttl.ToString(CultureInfo.InvariantCulture));
            request.Headers.TryAddWithoutValidation("Urgency", urgency);
            request.Headers.TryAddWithoutValidation("Topic", topic);
            request.Headers.TryAddWithoutValidation("User-Agent", "SOKNA-WebPush/1.0");

            using var timeout = CancellationTokenSource.CreateLinkedTokenSource(serviceCancellation);
            timeout.CancelAfter(EndpointTimeoutMilliseconds);
            using var response = await PushHttp.SendAsync(request, HttpCompletionOption.ResponseHeadersRead, timeout.Token);
            var status = (int)response.StatusCode;
            var state = status is 404 or 410 ? "gone"
                : status is >= 200 and < 300 ? "accepted"
                : status is 408 or 425 or 429 || status >= 500 ? "transient"
                : status is >= 400 and < 500 ? "fatal"
                : "transient";
            return new EndpointResult(subscription.EndpointHash, status, state);
        }
        catch (PushException)
        {
            return new EndpointResult(subscription.EndpointHash, 0, "fatal");
        }
        catch (OperationCanceledException)
        {
            return new EndpointResult(subscription.EndpointHash, 0, "transient");
        }
        catch (HttpRequestException)
        {
            return new EndpointResult(subscription.EndpointHash, 0, "transient");
        }
        catch
        {
            return new EndpointResult(subscription.EndpointHash, 0, "transient");
        }
    }

    private static Endpoint ParseEndpoint(string value)
    {
        if (string.IsNullOrWhiteSpace(value) || value.Length > 3000 || value.Any(c => c <= 0x20 || c == 0x7f || c == '\\'))
            throw new PushException("push_endpoint_invalid");
        if (!Uri.TryCreate(value, UriKind.Absolute, out var uri)
            || uri.Scheme != Uri.UriSchemeHttps
            || uri.Port != 443
            || !string.IsNullOrEmpty(uri.UserInfo)
            || !string.IsNullOrEmpty(uri.Fragment)
            || Uri.CheckHostName(uri.Host) != UriHostNameType.Dns
            || IPAddress.TryParse(uri.Host, out _))
            throw new PushException("push_endpoint_invalid");

        var host = uri.IdnHost.TrimEnd('.').ToLowerInvariant();
        var allowed = ExactHosts.Contains(host) || host.EndsWith(".notify.windows.com", StringComparison.OrdinalIgnoreCase);
        if (!allowed) throw new PushException("push_endpoint_provider_unsupported");

        var builder = new UriBuilder(Uri.UriSchemeHttps, host, 443, uri.AbsolutePath)
        {
            Query = uri.Query.TrimStart('?')
        };
        return new Endpoint(host, builder.Uri, "https://" + host);
    }

    private static byte[] EncryptPayload(byte[] payload, string p256dh, string auth)
    {
        var receiverPublic = Base64UrlDecode(p256dh);
        var authSecret = Base64UrlDecode(auth);
        if (receiverPublic.Length != 65 || receiverPublic[0] != 0x04 || authSecret.Length is < 16 or > 64)
            throw new PushException("push_subscription_key_invalid");

        using var server = ECDiffieHellman.Create(ECCurve.NamedCurves.nistP256);
        var serverPublic = UncompressedPoint(server.ExportParameters(false));
        using var receiver = ECDiffieHellman.Create(new ECParameters
        {
            Curve = ECCurve.NamedCurves.nistP256,
            Q = new ECPoint
            {
                X = receiverPublic.AsSpan(1, 32).ToArray(),
                Y = receiverPublic.AsSpan(33, 32).ToArray()
            }
        });

        // DeriveKeyFromHmac performs HMAC(auth_secret, raw ECDH secret), which is
        // the first RFC 8291 extract step; HKDF expansion below remains explicit.
        var prkKey = server.DeriveKeyFromHmac(receiver.PublicKey, HashAlgorithmName.SHA256, authSecret, null, null);
        var info = Combine(Encoding.UTF8.GetBytes("WebPush: info\0"), receiverPublic, serverPublic);
        var ikm = HkdfExpand(prkKey, info, 32);
        var salt = RandomNumberGenerator.GetBytes(16);
        var prk = Hmac(salt, ikm);
        var cek = HkdfExpand(prk, Encoding.UTF8.GetBytes("Content-Encoding: aes128gcm\0"), 16);
        var nonce = HkdfExpand(prk, Encoding.UTF8.GetBytes("Content-Encoding: nonce\0"), 12);
        var plaintext = Combine(payload, new byte[] { 0x02 });
        var ciphertext = new byte[plaintext.Length];
        var tag = new byte[16];
        using (var aes = new AesGcm(cek, 16)) aes.Encrypt(nonce, plaintext, ciphertext, tag);

        using var output = new MemoryStream();
        output.Write(salt);
        output.Write(new byte[] { 0x00, 0x00, 0x10, 0x00 }); // record size 4096
        output.WriteByte((byte)serverPublic.Length);
        output.Write(serverPublic);
        output.Write(ciphertext);
        output.Write(tag);
        return output.ToArray();
    }

    private static string BuildVapidJwt(string audience, string privatePem, string subject)
    {
        using var key = ECDsa.Create();
        key.ImportFromPem(privatePem);
        var parameters = key.ExportParameters(false);
        var derivedPublic = Base64Url(UncompressedPoint(parameters));
        var header = Base64Url(JsonSerializer.SerializeToUtf8Bytes(new { typ = "JWT", alg = "ES256" }));
        var payload = Base64Url(JsonSerializer.SerializeToUtf8Bytes(new
        {
            aud = audience,
            exp = DateTimeOffset.UtcNow.ToUnixTimeSeconds() + 43200,
            sub = subject
        }));
        var signingInput = header + "." + payload;
        var signature = key.SignData(Encoding.ASCII.GetBytes(signingInput), HashAlgorithmName.SHA256,
            DSASignatureFormat.IeeeP1363FixedFieldConcatenation);
        if (signature.Length != 64 || derivedPublic.Length != 87) throw new PushException("push_vapid_sign_failed");
        return signingInput + "." + Base64Url(signature);
    }

    private static void ValidateCredentials(string publicKey, string privatePem, string subject)
    {
        var rawPublic = Base64UrlDecode(publicKey);
        if (rawPublic.Length != 65 || rawPublic[0] != 0x04 || !ValidSubject(subject))
            throw new PushException("push_vapid_credentials_invalid");
        using var key = ECDsa.Create();
        try { key.ImportFromPem(privatePem); }
        catch { throw new PushException("push_vapid_credentials_invalid"); }
        var parameters = key.ExportParameters(false);
        if (!string.Equals(parameters.Curve.Oid.Value, "1.2.840.10045.3.1.7", StringComparison.Ordinal)
            || !CryptographicOperations.FixedTimeEquals(rawPublic, UncompressedPoint(parameters)))
            throw new PushException("push_vapid_credentials_invalid");
    }

    private static bool ValidSubject(string value)
    {
        if (value.StartsWith("mailto:", StringComparison.OrdinalIgnoreCase))
            return value.Length > 7 && value.Length <= 512 && value[7..].Contains('@') && !value.Any(char.IsControl);
        return Uri.TryCreate(value, UriKind.Absolute, out var uri)
            && uri.Scheme == Uri.UriSchemeHttps
            && string.IsNullOrEmpty(uri.UserInfo)
            && string.IsNullOrEmpty(uri.Fragment)
            && !string.IsNullOrWhiteSpace(uri.Host);
    }

    private static byte[] UncompressedPoint(ECParameters parameters)
    {
        var x = parameters.Q.X ?? throw new PushException("push_vapid_credentials_invalid");
        var y = parameters.Q.Y ?? throw new PushException("push_vapid_credentials_invalid");
        if (x.Length > 32 || y.Length > 32) throw new PushException("push_vapid_credentials_invalid");
        return Combine(new byte[] { 0x04 }, LeftPad(x, 32), LeftPad(y, 32));
    }

    private static byte[] LeftPad(byte[] value, int length)
    {
        if (value.Length > length) throw new PushException("push_crypto_invalid");
        var output = new byte[length];
        Buffer.BlockCopy(value, 0, output, length - value.Length, value.Length);
        return output;
    }

    private static byte[] Hmac(byte[] key, byte[] value)
    {
        using var hmac = new HMACSHA256(key);
        return hmac.ComputeHash(value);
    }

    private static byte[] HkdfExpand(byte[] prk, byte[] info, int length)
    {
        var output = new List<byte>(length);
        var previous = Array.Empty<byte>();
        for (byte counter = 1; output.Count < length; counter++)
        {
            previous = Hmac(prk, Combine(previous, info, new[] { counter }));
            output.AddRange(previous);
            if (counter == 255) break;
        }
        return output.Take(length).ToArray();
    }

    private static byte[] Combine(params byte[][] parts)
    {
        var length = parts.Sum(x => x.Length);
        var output = new byte[length];
        var offset = 0;
        foreach (var part in parts) { Buffer.BlockCopy(part, 0, output, offset, part.Length); offset += part.Length; }
        return output;
    }

    private static string Base64Url(byte[] value) =>
        Convert.ToBase64String(value).TrimEnd('=').Replace('+', '-').Replace('/', '_');

    private static byte[] Base64UrlDecode(string value)
    {
        if (string.IsNullOrWhiteSpace(value) || value.Length > 4096
            || value.Any(c => !(char.IsAsciiLetterOrDigit(c) || c is '-' or '_' or '=')))
            throw new PushException("push_encoding_invalid");
        var normalized = value.TrimEnd('=').Replace('-', '+').Replace('_', '/');
        normalized += new string('=', (4 - normalized.Length % 4) % 4);
        try { return Convert.FromBase64String(normalized); }
        catch { throw new PushException("push_encoding_invalid"); }
    }

    private static string RequiredPem(JsonElement obj, string name, int maxLength)
    {
        if (!obj.TryGetProperty(name, out var value) || value.ValueKind != JsonValueKind.String)
            throw new PushException("push_request_invalid");
        var result = value.GetString() ?? "";
        if (result.Length == 0 || result.Length > maxLength || result.Any(c => char.IsControl(c) && c is not ('\r' or '\n')))
            throw new PushException("push_request_invalid");
        return result;
    }

    private static string RequiredString(JsonElement obj, string name, int maxLength)
    {
        if (!obj.TryGetProperty(name, out var value) || value.ValueKind != JsonValueKind.String)
            throw new PushException("push_request_invalid");
        var result = value.GetString() ?? "";
        if (result.Length == 0 || result.Length > maxLength || result.Any(char.IsControl))
            throw new PushException("push_request_invalid");
        return result;
    }

    private static string OptionalString(JsonElement obj, string name, int maxLength, string fallback, bool multiline = false)
    {
        if (!obj.TryGetProperty(name, out var value) || value.ValueKind == JsonValueKind.Null) return fallback;
        if (value.ValueKind != JsonValueKind.String) throw new PushException("push_request_invalid");
        var result = value.GetString() ?? "";
        if (result.Length > maxLength || result.Any(c => char.IsControl(c) && !(multiline && c is '\r' or '\n' or '\t'))) throw new PushException("push_request_invalid");
        return result;
    }

    private static JsonElement RequiredObject(JsonElement obj, string name)
    {
        if (!obj.TryGetProperty(name, out var value) || value.ValueKind != JsonValueKind.Object)
            throw new PushException("push_request_invalid");
        return value;
    }

    private static JsonElement RequiredArray(JsonElement obj, string name)
    {
        if (!obj.TryGetProperty(name, out var value) || value.ValueKind != JsonValueKind.Array)
            throw new PushException("push_request_invalid");
        return value;
    }

    private static async Task<byte[]> ReadLimited(Stream stream, CancellationToken cancellationToken)
    {
        using var output = new MemoryStream();
        var buffer = new byte[8192];
        while (true)
        {
            var read = await stream.ReadAsync(buffer, cancellationToken);
            if (read == 0) break;
            if (output.Length + read > MaxRequestBytes) throw new PushException("push_request_too_large");
            output.Write(buffer, 0, read);
        }
        return output.ToArray();
    }

    private static async Task WriteJson(HttpListenerContext context, int status, object value)
    {
        var bytes = JsonSerializer.SerializeToUtf8Bytes(value, JsonOptions);
        context.Response.StatusCode = status;
        context.Response.ContentType = "application/json; charset=utf-8";
        context.Response.ContentLength64 = bytes.Length;
        await context.Response.OutputStream.WriteAsync(bytes);
    }

    private static bool FixedEquals(string left, string right)
    {
        var a = Encoding.UTF8.GetBytes(left);
        var b = Encoding.UTF8.GetBytes(right);
        return a.Length == b.Length && CryptographicOperations.FixedTimeEquals(a, b);
    }

    public static void SelfTest()
    {
        using var vapid = ECDsa.Create(ECCurve.NamedCurves.nistP256);
        var privatePem = vapid.ExportPkcs8PrivateKeyPem();
        var publicKey = Base64Url(UncompressedPoint(vapid.ExportParameters(false)));
        const string subject = "https://example.invalid/";
        ValidateCredentials(publicKey, privatePem, subject);

        using var receiver = ECDiffieHellman.Create(ECCurve.NamedCurves.nistP256);
        var receiverPublic = UncompressedPoint(receiver.ExportParameters(false));
        var auth = RandomNumberGenerator.GetBytes(16);
        var notification = JsonSerializer.SerializeToUtf8Bytes(new { notification = new { title = "SOKNA", body = "runtime push self test", url = "/" } });
        var encrypted = EncryptPayload(notification, Base64Url(receiverPublic), Base64Url(auth));
        if (encrypted.Length < 16 + 4 + 1 + 65 + 16) throw new InvalidOperationException("runtime_push_envelope_invalid");

        var salt = encrypted.AsSpan(0, 16).ToArray();
        var recordSize = (encrypted[16] << 24) | (encrypted[17] << 16) | (encrypted[18] << 8) | encrypted[19];
        var keyLength = encrypted[20];
        if (recordSize != 4096 || keyLength != 65) throw new InvalidOperationException("runtime_push_record_header_invalid");
        var serverPublic = encrypted.AsSpan(21, keyLength).ToArray();
        var ciphertextAndTag = encrypted.AsSpan(21 + keyLength).ToArray();
        var ciphertext = ciphertextAndTag.AsSpan(0, ciphertextAndTag.Length - 16).ToArray();
        var tag = ciphertextAndTag.AsSpan(ciphertextAndTag.Length - 16).ToArray();
        using var serverPublicKey = ECDiffieHellman.Create(new ECParameters
        {
            Curve = ECCurve.NamedCurves.nistP256,
            Q = new ECPoint { X = serverPublic.AsSpan(1, 32).ToArray(), Y = serverPublic.AsSpan(33, 32).ToArray() }
        });
        var prkKey = Hmac(auth, receiver.DeriveRawSecretAgreement(serverPublicKey.PublicKey));
        var ikm = HkdfExpand(prkKey, Combine(Encoding.UTF8.GetBytes("WebPush: info\0"), receiverPublic, serverPublic), 32);
        var prk = Hmac(salt, ikm);
        var cek = HkdfExpand(prk, Encoding.UTF8.GetBytes("Content-Encoding: aes128gcm\0"), 16);
        var nonce = HkdfExpand(prk, Encoding.UTF8.GetBytes("Content-Encoding: nonce\0"), 12);
        var plain = new byte[ciphertext.Length];
        using (var aes = new AesGcm(cek, 16)) aes.Decrypt(nonce, ciphertext, tag, plain);
        if (plain.Length != notification.Length + 1 || plain[^1] != 0x02
            || !plain.AsSpan(0, notification.Length).SequenceEqual(notification))
            throw new InvalidOperationException("runtime_push_rfc8291_roundtrip_failed");

        var jwt = BuildVapidJwt("https://fcm.googleapis.com", privatePem, subject);
        var jwtParts = jwt.Split('.');
        if (jwtParts.Length != 3) throw new InvalidOperationException("runtime_push_vapid_jwt_invalid");
        var signingInput = Encoding.ASCII.GetBytes(jwtParts[0] + "." + jwtParts[1]);
        var signature = Base64UrlDecode(jwtParts[2]);
        using var verify = ECDsa.Create(vapid.ExportParameters(false));
        if (!verify.VerifyData(signingInput, signature, HashAlgorithmName.SHA256, DSASignatureFormat.IeeeP1363FixedFieldConcatenation))
            throw new InvalidOperationException("runtime_push_vapid_signature_invalid");

        _ = ParseEndpoint("https://fcm.googleapis.com/fcm/send/fixture");
        try { _ = ParseEndpoint("https://attacker.example/push"); throw new InvalidOperationException("runtime_push_provider_allowlist_failed"); }
        catch (PushException ex) when (ex.Code == "push_endpoint_provider_unsupported") { }
    }
}
