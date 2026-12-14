using System.Net;
using System.Net.Http.Headers;
using System.Text.Json;

namespace TarotGen.Plugin.Core;

/// <summary>The site has no such file.</summary>
public sealed class CardImageMissingException(string address) : Exception($"the site has no {address}");

/// <summary>A card image's bytes, and where they came from.</summary>
/// <param name="FromDisk">Read from the disk cache rather than the site.</param>
/// <param name="CheckDue">It's been a day since the disk's copy was compared with the site's.</param>
public sealed record StoredImage(byte[] Bytes, bool FromDisk, bool CheckDue);

/// <summary>
/// Card images from the site, kept on disk. A replaced scan keeps its address, so a kept
/// file is compared with the site's about once a day, by its ETag or its date, which
/// downloads it again only when it has changed.
/// </summary>
public sealed class CardImageStore
{
    /// <summary>How long a download may go without a byte arriving. A slow one that keeps coming is let finish.</summary>
    internal static readonly TimeSpan StallTimeout = TimeSpan.FromSeconds(20);

    internal static readonly TimeSpan CheckEvery = TimeSpan.FromDays(1);

    private readonly HttpClient http;
    private readonly string siteUrl;
    private readonly string folder;
    private readonly Action<string> warn;
    private readonly TimeProvider time;

    /// <param name="http">A client with no timeout of its own: <see cref="StallTimeout"/> is the limit.</param>
    /// <param name="warn">Where a disk that can't be written is logged.</param>
    public CardImageStore(HttpClient http, string siteUrl, string folder, Action<string> warn, TimeProvider? time = null)
    {
        this.http = http;
        this.siteUrl = siteUrl.TrimEnd('/');
        this.folder = folder;
        this.warn = warn;
        this.time = time ?? TimeProvider.System;
    }

    /// <summary>The file from the disk, else from the site, which puts it on the disk.</summary>
    /// <exception cref="CardImageMissingException">The site answered that it has no such file.</exception>
    public async Task<StoredImage> ReadAsync(CardImageFile file, CancellationToken ct)
    {
        if (await this.ReadDiskAsync(file, ct).ConfigureAwait(false) is { } kept)
        {
            var due = this.ReadNote(file) is not { } note || this.time.GetUtcNow() - note.CheckedAt >= CheckEvery;
            return new StoredImage(kept, FromDisk: true, due);
        }

        using var request = new HttpRequestMessage(HttpMethod.Get, this.siteUrl + file.Address);
        var sent = await this.DownloadAsync(request, ct).ConfigureAwait(false);
        if (sent.Status != HttpStatusCode.OK)
            throw Refused(sent.Status, file);

        await this.KeepAsync(file, sent.Bytes, sent.Note, ct).ConfigureAwait(false);
        return new StoredImage(sent.Bytes, FromDisk: false, CheckDue: false);
    }

    /// <summary>The site's file when it differs from the disk's, which it then replaces; null when it doesn't.</summary>
    public async Task<byte[]?> RefreshAsync(CardImageFile file, CancellationToken ct)
    {
        using var request = new HttpRequestMessage(HttpMethod.Get, this.siteUrl + file.Address);
        var kept = this.ReadNote(file);
        if (EntityTagHeaderValue.TryParse(kept?.ETag, out var etag))
            request.Headers.IfNoneMatch.Add(etag);
        // A file with no note beside it is at least as new as the day it was written.
        request.Headers.IfModifiedSince = kept is null ? File.GetLastWriteTimeUtc(this.PathOf(file)) : kept.LastModified;

        var (status, bytes, note) = await this.DownloadAsync(request, ct).ConfigureAwait(false);
        switch (status)
        {
            case HttpStatusCode.OK:
                await this.KeepAsync(file, bytes, note, ct).ConfigureAwait(false);
                return bytes;
            case HttpStatusCode.NotModified:
                this.WriteNote(file, (kept ?? note) with { CheckedAt = this.time.GetUtcNow() });
                return null;
            default:
                throw Refused(status, file);
        }
    }

    /// <summary>Deletes the disk's copy, so the next read downloads it.</summary>
    public void Discard(CardImageFile file)
    {
        this.TryDisk(() =>
        {
            File.Delete(this.NotePathOf(file));
            File.Delete(this.PathOf(file));
        });
    }

    private static Exception Refused(HttpStatusCode status, CardImageFile file)
        => status is HttpStatusCode.NotFound or HttpStatusCode.Gone
            ? new CardImageMissingException(file.Address)
            : new HttpRequestException($"the site answered {(int)status} for {file.Address}", null, status);

    private string PathOf(CardImageFile file) => Path.Combine(this.folder, file.Name);

    private string NotePathOf(CardImageFile file) => this.PathOf(file) + ".json";

    private async Task<(HttpStatusCode Status, byte[] Bytes, Note Note)> DownloadAsync(HttpRequestMessage request, CancellationToken ct)
    {
        using var stall = new CancellationTokenSource(StallTimeout, this.time);
        using var either = CancellationTokenSource.CreateLinkedTokenSource(ct, stall.Token);
        try
        {
            using var response = await this.http.SendAsync(request, HttpCompletionOption.ResponseHeadersRead, either.Token)
                .ConfigureAwait(false);
            var note = new Note(response.Headers.ETag?.ToString(), response.Content.Headers.LastModified, this.time.GetUtcNow());
            if (response.StatusCode != HttpStatusCode.OK)
                return (response.StatusCode, [], note);

            var body = await response.Content.ReadAsStreamAsync(either.Token).ConfigureAwait(false);
            await using (body.ConfigureAwait(false))
            {
                using var bytes = new MemoryStream();
                var buffer = new byte[81920];
                int read;
                while ((read = await body.ReadAsync(buffer, either.Token).ConfigureAwait(false)) > 0)
                {
                    bytes.Write(buffer, 0, read);
                    stall.CancelAfter(StallTimeout);
                }

                return (response.StatusCode, bytes.ToArray(), note);
            }
        }
        catch (OperationCanceledException ex) when (stall.IsCancellationRequested && !ct.IsCancellationRequested)
        {
            throw new TimeoutException($"nothing arrived for {StallTimeout.TotalSeconds:0} seconds", ex);
        }
    }

    private async Task<byte[]?> ReadDiskAsync(CardImageFile file, CancellationToken ct)
    {
        try
        {
            var bytes = await File.ReadAllBytesAsync(this.PathOf(file), ct).ConfigureAwait(false);
            return bytes.Length > 0 ? bytes : null;
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            return null;
        }
    }

    /// <summary>
    /// Writes the file under another name first, so a crash part-way never leaves half an
    /// image under its own. Its note goes before it and comes back after it: a file without
    /// one is compared with the site again, where an old note beside a new file could hide
    /// a change for good.
    /// </summary>
    private async Task KeepAsync(CardImageFile file, byte[] bytes, Note note, CancellationToken ct)
    {
        try
        {
            Directory.CreateDirectory(this.folder);
            var path = this.PathOf(file);
            await File.WriteAllBytesAsync(path + ".tmp", bytes, ct).ConfigureAwait(false);
            File.Delete(this.NotePathOf(file));
            File.Move(path + ".tmp", path, overwrite: true);
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            this.warn($"Couldn't keep {file.Name} on disk: {ex.Message}");
            return;
        }

        this.WriteNote(file, note);
    }

    private Note? ReadNote(CardImageFile file)
    {
        try
        {
            return JsonSerializer.Deserialize<Note>(File.ReadAllBytes(this.NotePathOf(file)));
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException or JsonException)
        {
            return null;
        }
    }

    private void WriteNote(CardImageFile file, Note note)
        => this.TryDisk(() => File.WriteAllBytes(this.NotePathOf(file), JsonSerializer.SerializeToUtf8Bytes(note)));

    private void TryDisk(Action change)
    {
        try
        {
            change();
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            this.warn($"Couldn't update the card cache: {ex.Message}");
        }
    }

    /// <summary>What the site said of a kept file, and when it was last compared with the site's.</summary>
    private sealed record Note(string? ETag, DateTimeOffset? LastModified, DateTimeOffset CheckedAt);
}
