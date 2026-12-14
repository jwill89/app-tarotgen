using System.Net;
using System.Net.Http.Headers;
using System.Net.Http.Json;
using System.Text.Json;
using System.Text.Json.Serialization;
using System.Text.RegularExpressions;

namespace TarotGen.Plugin.Core;

/// <summary>
/// Thin async wrapper over the TarotGen REST API. All calls run off the framework
/// thread; callers marshal results back before touching ImGui. A linked account's
/// Bearer token (from the <see cref="ICredentialStore"/>) is attached to every request — the
/// server treats it as optional on public reads and required on account routes.
/// An unlinked install sends its draw key instead, on draws only: that is all the
/// key is for.
/// </summary>
public sealed class TarotApiClient : IDisposable
{
    /// <summary>How every body is read and written: the API's snake_case, nulls left out.</summary>
    internal static readonly JsonSerializerOptions Json = new()
    {
        PropertyNamingPolicy = JsonNamingPolicy.SnakeCaseLower,
        PropertyNameCaseInsensitive = true,
        DefaultIgnoreCondition = JsonIgnoreCondition.WhenWritingNull,
    };

    /// <summary>How long a call may take, answer and all, before it is given up on.</summary>
    internal static readonly TimeSpan RequestTimeout = TimeSpan.FromSeconds(30);

    private readonly HttpClient http;
    private readonly ICredentialStore credentials;
    private readonly Action<string> warn;
    private readonly TimeProvider time;
    private readonly CancellationTokenSource cts = new();

    /// <param name="http">A client with no timeout of its own: <see cref="RequestTimeout"/> is the limit.</param>
    /// <param name="siteUrl">The site's origin: REST calls go to <c>{siteUrl}/api</c>.</param>
    /// <param name="warn">Where a failed call is logged.</param>
    public TarotApiClient(
        HttpClient http, ICredentialStore credentials, string siteUrl, Action<string> warn, TimeProvider? time = null)
    {
        this.http = http;
        this.credentials = credentials;
        this.SiteUrl = siteUrl.TrimEnd('/');
        this.warn = warn;
        this.time = time ?? TimeProvider.System;
    }

    /// <summary>Raised, off the framework thread, when the site refuses the account link it was sent.</summary>
    public event Action? AccountLinkRefused;

    /// <summary>The site's origin, with no trailing slash.</summary>
    public string SiteUrl { get; }

    /// <summary>The plugin's linked cancellation token (canceled on dispose).</summary>
    public CancellationToken Token => this.cts.Token;

    /// <summary>An account token is present: owner options, locking and My Readings work.</summary>
    public bool IsLinked => !string.IsNullOrEmpty(this.credentials.Token);

    /// <summary>The account link requests are made with; null when there is none.</summary>
    internal string? AccountToken => this.credentials.Token;

    /// <summary>A draw key is present: an unlinked install can draw.</summary>
    public bool HasDrawKey => !string.IsNullOrEmpty(this.credentials.DrawKey);

    /// <summary>
    /// The site lets this install draw: a linked account, or a draw key. Without
    /// either, the New Reading tab offers to get a key instead of drawing.
    /// </summary>
    public bool CanDraw => this.IsLinked || this.HasDrawKey;

    public string LinkedName => this.credentials.LinkedName;

    private string ApiBase => this.SiteUrl + "/api";

    // ── Catalog ──────────────────────────────────────────────────────────────

    public async Task<IReadOnlyList<Deck>> GetDecksAsync(CancellationToken ct = default)
        => await this.GetJsonAsync<List<Deck>>("/decks", this.credentials.Token, ct).ConfigureAwait(false) ?? [];

    public async Task<IReadOnlyList<Spread>> GetSpreadsAsync(CancellationToken ct = default)
        => await this.GetJsonAsync<List<Spread>>("/spreads", this.credentials.Token, ct).ConfigureAwait(false) ?? [];

    // ── Readings (anonymous; token-aware) ────────────────────────────────────

    /// <summary>
    /// Draw a reading, as the linked account or with this install's draw key,
    /// whichever the site then still takes (<see cref="WithCredentialAsync"/>).
    /// </summary>
    public Task<Reading?> GenerateAsync(GenerateRequest request, CancellationToken ct = default)
    {
        var credential = this.IsLinked ? this.credentials.Token
            : this.HasDrawKey ? this.credentials.DrawKey
            : null;
        return this.WithCredentialAsync(
            credential,
            () => this.PostJsonAsync<GenerateRequest, Reading>("/readings/generate", request, credential, ct));
    }

    public Task<Reading?> GetReadingAsync(string readingId, CancellationToken ct = default)
        => this.GetJsonAsync<Reading>($"/readings/{Uri.EscapeDataString(readingId)}", this.credentials.Token, ct);

    public Task<Reading?> UnlockReadingAsync(string readingId, string password, CancellationToken ct = default)
        => this.PostJsonAsync<object, Reading>(
            $"/readings/{Uri.EscapeDataString(readingId)}/unlock",
            new { Password = password },
            this.credentials.Token,
            ct);

    /// <summary>
    /// Report a problem with a card's image, with a <see cref="CardReportReason"/>
    /// key and optional details (required for "other"). Returns the server status
    /// ("reported" or "already_reported"); throws <see cref="TarotApiException"/>
    /// when the server rejects it (validation, or rate-limited with a 429).
    /// </summary>
    public async Task<string?> ReportCardAsync(
        int deckId, int cardId, string cardName, string reason, string details, CancellationToken ct = default)
    {
        var ack = await this.PostJsonAsync<object, CardReportAck>(
            "/card-reports",
            new { DeckId = deckId, CardId = cardId, CardName = cardName, Reason = reason, Details = details },
            this.credentials.Token,
            ct).ConfigureAwait(false);
        return ack?.Status;
    }

    // ── Account (require a linked token) ─────────────────────────────────────

    public Task<List<Reading>?> GetMyReadingsAsync(CancellationToken ct = default)
    {
        var token = this.credentials.Token;
        return this.WithCredentialAsync(token, () => this.GetJsonAsync<List<Reading>>("/account/readings", token, ct));
    }

    public Task<Reading?> FinalizeReadingAsync(string readingId, CancellationToken ct = default)
    {
        var token = this.credentials.Token;
        return this.WithCredentialAsync(token, () => this.PostJsonAsync<object, Reading>(
            $"/readings/{Uri.EscapeDataString(readingId)}/finalize", new { }, token, ct));
    }

    // ── The browser flows' code exchanges (no credential sent) ──────────────

    /// <summary>Swap the account link's one-time code and PKCE verifier for the account token.</summary>
    public Task<AccountTokenGrant?> ExchangeAccountCodeAsync(string code, string verifier, CancellationToken ct = default)
        => this.PostJsonAsync<object, AccountTokenGrant>(
            "/plugin/token", new { Code = code, CodeVerifier = verifier }, null, ct);

    /// <summary>Swap the draw-key page's one-time code and PKCE verifier for the draw key.</summary>
    public Task<DrawKeyGrant?> ExchangeDrawKeyCodeAsync(string code, string verifier, CancellationToken ct = default)
        => this.PostJsonAsync<object, DrawKeyGrant>(
            "/plugin/draw-keys/token", new { Code = code, CodeVerifier = verifier }, null, ct);

    /// <summary>
    /// Pull a reading id out of a raw code or a share URL
    /// (e.g. https://tarotgen.io/reading/ab12cd34ef). reading_id is 10 hex chars.
    /// </summary>
    public static string? ExtractReadingId(string input)
    {
        if (string.IsNullOrWhiteSpace(input))
            return null;

        input = input.Trim();
        var idx = input.IndexOf("/reading/", StringComparison.OrdinalIgnoreCase);
        if (idx >= 0)
            input = input[(idx + "/reading/".Length)..];

        input = input.Split('?', '#')[0].Trim('/');
        var segment = input.Contains('/') ? input[(input.LastIndexOf('/') + 1)..] : input;

        return Regex.IsMatch(segment, "^[0-9a-fA-F]{6,}$") ? segment.ToLowerInvariant()
             : segment.Length > 0 ? segment
             : null;
    }

    public void Dispose()
    {
        this.cts.Cancel();
        this.cts.Dispose();
    }

    // ── HTTP plumbing ────────────────────────────────────────────────────────

    /// <summary>
    /// Makes a call that needs <paramref name="credential"/>. A 401 means the site no
    /// longer takes it (a revoked account link or draw key), so it is forgotten, unless a
    /// new one has arrived meanwhile, and the server's message is rethrown for the UI.
    /// </summary>
    private async Task<T?> WithCredentialAsync<T>(string? credential, Func<Task<T?>> call)
    {
        try
        {
            return await call().ConfigureAwait(false);
        }
        catch (TarotApiException ex) when (ex.StatusCode == (int)HttpStatusCode.Unauthorized && credential is not null)
        {
            if (credential == this.credentials.Token)
            {
                this.credentials.Clear();
                this.AccountLinkRefused?.Invoke();
            }
            else if (credential == this.credentials.DrawKey)
            {
                this.credentials.ClearDrawKey();
            }

            throw;
        }
    }

    private async Task<T?> GetJsonAsync<T>(string path, string? bearer, CancellationToken ct)
    {
        using var request = new HttpRequestMessage(HttpMethod.Get, this.ApiBase + path);
        AddAuth(request, bearer);
        return await this.SendAsync<T>(request, ct).ConfigureAwait(false);
    }

    private async Task<TOut?> PostJsonAsync<TIn, TOut>(string path, TIn body, string? bearer, CancellationToken ct)
    {
        using var request = new HttpRequestMessage(HttpMethod.Post, this.ApiBase + path)
        {
            Content = JsonContent.Create(body, options: Json),
        };
        AddAuth(request, bearer);
        return await this.SendAsync<TOut>(request, ct).ConfigureAwait(false);
    }

    private async Task<T?> SendAsync<T>(HttpRequestMessage request, CancellationToken ct)
    {
        using var timeout = new CancellationTokenSource(RequestTimeout, this.time);
        using var linked = CancellationTokenSource.CreateLinkedTokenSource(ct, this.cts.Token, timeout.Token);
        try
        {
            using var resp = await this.http.SendAsync(request, linked.Token).ConfigureAwait(false);
            return await this.ReadOrThrow<T>(resp, linked.Token).ConfigureAwait(false);
        }
        catch (OperationCanceledException ex) when (timeout.IsCancellationRequested && !ct.IsCancellationRequested)
        {
            throw new TimeoutException($"no answer in {RequestTimeout.TotalSeconds:0} seconds", ex);
        }
    }

    private static void AddAuth(HttpRequestMessage request, string? bearer)
    {
        if (!string.IsNullOrEmpty(bearer))
            request.Headers.Authorization = new AuthenticationHeaderValue("Bearer", bearer);
    }

    private async Task<T?> ReadOrThrow<T>(HttpResponseMessage resp, CancellationToken ct)
    {
        if (resp.StatusCode == HttpStatusCode.NoContent)
            return default;

        if (resp.IsSuccessStatusCode)
            return await resp.Content.ReadFromJsonAsync<T>(Json, ct).ConfigureAwait(false);

        var status = (int)resp.StatusCode;
        var body = await resp.Content.ReadAsStringAsync(ct).ConfigureAwait(false);
        var message = ErrorMessage.From(status, body);
        this.warn($"TarotGen API {status}: {message}");
        throw new TarotApiException(status, message);
    }
}

/// <summary>Thrown when the API returns a non-2xx status; carries the server message.</summary>
public sealed class TarotApiException : Exception
{
    public int StatusCode { get; }

    public TarotApiException(int statusCode, string message) : base(message)
        => this.StatusCode = statusCode;
}
