using System.Collections.Concurrent;
using System.Net;
using System.Text;
using System.Text.Json;
using TarotGen.Plugin.Core;

namespace TarotGen.Plugin.Tests;

/// <summary>One request as the client sent it: read here, since the client lets go of a
/// body once it has its answer.</summary>
internal sealed record Sent(string Method, string Path, string? Authorization, string? Body)
{
    /// <summary>The body's JSON object.</summary>
    public JsonElement Json => JsonDocument.Parse(this.Body ?? "null").RootElement;
}

/// <summary>A request the server is keeping, which it answers as it would have when the request came in.</summary>
internal sealed class Held
{
    private readonly TaskCompletionSource arrived = new(TaskCreationOptions.RunContinuationsAsynchronously);
    private readonly TaskCompletionSource released = new(TaskCreationOptions.RunContinuationsAsynchronously);

    /// <summary>Done once the request is in.</summary>
    public Task Arrived => Wait.For(this.arrived.Task);

    public void Release() => this.released.SetResult();

    public Task Keep(CancellationToken ct)
    {
        this.arrived.SetResult();
        return this.released.Task.WaitAsync(ct);
    }
}

/// <summary>
/// A pretend TarotGen site: canned answers by method and path under /api, taken from the
/// fixtures, and every request kept. Anything not answered is a 404 problem, as the real
/// API sends one.
/// </summary>
internal sealed class FakeServer : HttpMessageHandler
{
    public const string Site = "https://tarotgen.test";

    private readonly ConcurrentDictionary<string, (HttpStatusCode Status, string Body, string Type)> answers = new();
    private readonly ConcurrentDictionary<string, Held> holding = new();

    public ConcurrentQueue<Sent> Requests { get; } = new();

    /// <summary>Runs as each request arrives, before it is answered.</summary>
    public Action? OnRequest { get; set; }

    /// <summary>Answers <paramref name="route"/> ("GET /decks") with a fixture: a JSON body
    /// below 400, a problem details body from 400.</summary>
    public FakeServer Answer(string route, string fixture, HttpStatusCode status = HttpStatusCode.OK)
        => this.AnswerWith(route, status, Fixture(fixture));

    public FakeServer AnswerWith(string route, HttpStatusCode status, string body, string? contentType = null)
    {
        this.answers[route] = (status, body, contentType ?? ((int)status < 400 ? "application/json" : "application/problem+json"));
        return this;
    }

    /// <summary>Keeps the next request for <paramref name="route"/> waiting until it is released.</summary>
    public Held Hold(string route) => this.holding[route] = new Held();

    /// <summary>How many requests have come for <paramref name="route"/>.</summary>
    public int Count(string route) => this.Requests.Count(r => $"{r.Method} {r.Path}" == route);

    /// <summary>A client of this server, holding <paramref name="credentials"/>; what it logs goes
    /// to <paramref name="warnings"/>.</summary>
    public TarotApiClient Client(ICredentialStore credentials, ICollection<string>? warnings = null, TimeProvider? time = null)
        => new(new HttpClient(this) { Timeout = Timeout.InfiniteTimeSpan }, credentials, Site, message => warnings?.Add(message), time);

    public static string Fixture(string name) => File.ReadAllText(Path.Combine(AppContext.BaseDirectory, "Fixtures", name));

    /// <summary>A fixture as the client itself reads it.</summary>
    public static T Fixture<T>(string name) => JsonSerializer.Deserialize<T>(Fixture(name), TarotApiClient.Json)!;

    protected override async Task<HttpResponseMessage> SendAsync(HttpRequestMessage request, CancellationToken cancellationToken)
    {
        var path = request.RequestUri!.PathAndQuery;
        path = path.StartsWith("/api/", StringComparison.Ordinal) ? path["/api".Length..] : path;
        var body = request.Content is null ? null : await request.Content.ReadAsStringAsync(cancellationToken);
        this.Requests.Enqueue(new Sent(request.Method.Method, path, request.Headers.Authorization?.ToString(), body));
        this.OnRequest?.Invoke();

        var route = $"{request.Method.Method} {path}";
        var (status, answer, type) = this.answers.TryGetValue(route, out var found)
            ? found
            : (HttpStatusCode.NotFound,
                """{"type":"about:blank","title":"Not Found","status":404,"detail":"No such route."}""",
                "application/problem+json");
        if (this.holding.TryRemove(route, out var held))
            await held.Keep(cancellationToken);
        return new HttpResponseMessage(status) { Content = new StringContent(answer, Encoding.UTF8, type) };
    }
}

internal static class Wait
{
    /// <summary>Far longer than anything here takes: running out of it is a failure.</summary>
    public static readonly TimeSpan Budget = TimeSpan.FromSeconds(10);

    /// <summary>Awaits something that is to end by itself, so one that never does fails its test rather than hanging it.</summary>
    public static Task For(Task ending) => ending.WaitAsync(Budget, TestContext.Current.CancellationToken);

    /// <inheritdoc cref="For(Task)"/>
    public static Task<T> For<T>(Task<T> ending) => ending.WaitAsync(Budget, TestContext.Current.CancellationToken);

    /// <summary>Waits for something a background task is about to make true.</summary>
    public static async Task Until(Func<bool> met, string what)
    {
        var deadline = DateTime.UtcNow + Budget;
        while (!met())
        {
            if (DateTime.UtcNow > deadline)
                throw new TimeoutException($"never happened: {what}");
            await Task.Delay(10, TestContext.Current.CancellationToken);
        }
    }
}
