using System.Collections.Concurrent;
using System.Net;
using System.Net.Http.Headers;
using System.Text;

namespace TarotGen.Plugin.Tests;

/// <summary>
/// A pretend TarotGen site's card images: what it has by address, answered with an ETag and
/// a date, and with a 304 to a request that already has it, as Apache does.
/// </summary>
internal sealed class FakeAssets : HttpMessageHandler
{
    private readonly ConcurrentDictionary<string, Func<HttpRequestMessage, HttpResponseMessage>> answers = new();

    /// <summary>The addresses asked for, in order.</summary>
    public ConcurrentQueue<string> Requests { get; } = new();

    /// <summary>The site has <paramref name="image"/> at <paramref name="address"/>, uploaded on that day.</summary>
    public FakeAssets Has(string address, string image, DateTimeOffset? uploaded = null)
    {
        var etag = new EntityTagHeaderValue($"\"{image}\"");
        var date = uploaded ?? new DateTimeOffset(2026, 10, 1, 8, 0, 0, TimeSpan.Zero);
        this.answers[address] = request =>
        {
            // An ETag, when there is one to go by, is what decides (RFC 9110, section 13.2.2).
            var unchanged = request.Headers.IfNoneMatch.Count > 0
                ? request.Headers.IfNoneMatch.Contains(etag)
                : request.Headers.IfModifiedSince >= date;
            var response = new HttpResponseMessage(unchanged ? HttpStatusCode.NotModified : HttpStatusCode.OK);
            response.Headers.ETag = etag;
            if (unchanged)
                return response;
            response.Content = new ByteArrayContent(Encoding.UTF8.GetBytes(image));
            response.Content.Headers.LastModified = date;
            return response;
        };
        return this;
    }

    /// <summary>The site answers <paramref name="address"/> with a bare <paramref name="status"/>.</summary>
    public FakeAssets Refuses(string address, HttpStatusCode status)
    {
        this.answers[address] = _ => new HttpResponseMessage(status);
        return this;
    }

    /// <summary>The site starts sending <paramref name="address"/>, through a stream the test feeds.</summary>
    public FakeAssets Sends(string address, Stream body)
    {
        this.answers[address] = _ => new HttpResponseMessage(HttpStatusCode.OK) { Content = new StreamContent(body) };
        return this;
    }

    protected override Task<HttpResponseMessage> SendAsync(HttpRequestMessage request, CancellationToken cancellationToken)
    {
        var address = request.RequestUri!.AbsolutePath;
        this.Requests.Enqueue(address);
        return Task.FromResult(this.answers.TryGetValue(address, out var answer)
            ? answer(request)
            : new HttpResponseMessage(HttpStatusCode.NotFound));
    }
}

/// <summary>A download as slow as the test likes: each read waits for the next piece.</summary>
internal sealed class SlowBody : Stream
{
    private readonly SemaphoreSlim asked = new(0);
    private readonly SemaphoreSlim sent = new(0);
    private readonly ConcurrentQueue<byte[]?> pieces = new();

    public override bool CanRead => true;

    public override bool CanSeek => false;

    public override bool CanWrite => false;

    public override long Length => throw new NotSupportedException();

    public override long Position
    {
        get => throw new NotSupportedException();
        set => throw new NotSupportedException();
    }

    /// <summary>Waits until the reader has taken every piece so far and wants another.</summary>
    public async Task Wanted() => Assert.True(await this.asked.WaitAsync(Wait.Budget, TestContext.Current.CancellationToken));

    /// <summary>Sends a piece; an empty one is the end, and null a connection that drops.</summary>
    public void Send(string? piece)
    {
        this.pieces.Enqueue(piece is null ? null : Encoding.UTF8.GetBytes(piece));
        this.sent.Release();
    }

    public override async ValueTask<int> ReadAsync(Memory<byte> buffer, CancellationToken cancellationToken = default)
    {
        this.asked.Release();
        await this.sent.WaitAsync(cancellationToken);
        Assert.True(this.pieces.TryDequeue(out var piece));
        if (piece is null)
            throw new IOException("The connection dropped.");
        piece.CopyTo(buffer);
        return piece.Length;
    }

    public override int Read(byte[] buffer, int offset, int count) => throw new NotSupportedException();

    public override void Flush() => throw new NotSupportedException();

    public override long Seek(long offset, SeekOrigin origin) => throw new NotSupportedException();

    public override void SetLength(long value) => throw new NotSupportedException();

    public override void Write(byte[] buffer, int offset, int count) => throw new NotSupportedException();
}
