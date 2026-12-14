namespace TarotGen.Plugin.Core;

/// <summary>A card's image as it stands this frame.</summary>
/// <param name="Texture">What to draw; null while it loads or when it couldn't be loaded.</param>
/// <param name="Failed">The last try failed, and the next one hasn't started.</param>
public readonly record struct CardImage<TTexture>(TTexture? Texture, bool Failed)
    where TTexture : class;

/// <summary>
/// The card textures in memory. <c>Draw</c> asks for what it shows on every frame, and that
/// is what schedules everything: a card is loaded once a slot is free and it is still being
/// asked for, tried again after a growing wait when it fails, and let go, the longest unused
/// first, when the textures outgrow their budget.
/// </summary>
public sealed class CardImageCache<TTexture> : IDisposable
    where TTexture : class, IDisposable
{
    /// <summary>Loads at one time, whatever their size.</summary>
    internal const int MaxLoads = 4;

    // One slot is kept for the card the player has opened, so a full table never holds it up.
    private const int MaxSmallLoads = MaxLoads - 1;

    internal static readonly TimeSpan FirstRetry = TimeSpan.FromSeconds(5);
    internal static readonly TimeSpan LastRetry = TimeSpan.FromMinutes(5);
    internal static readonly TimeSpan MissingRetry = TimeSpan.FromHours(1);

    private readonly Func<CardImageKey, CancellationToken, Task<LoadedCard<TTexture>>> load;
    private readonly Func<TTexture, long> sizeOf;
    private readonly long budget;
    private readonly Action<string> warn;
    private readonly TimeProvider time;
    private readonly CancellationTokenSource closing = new();
    private readonly CancellationToken closed;

    private readonly Lock gate = new();
    private readonly Dictionary<CardImageKey, Entry> entries = [];
    private readonly List<(TTexture Texture, long Frame)> replaced = [];

    // Files are compared with the site's one at a time, so a reading looked at again the
    // next day asks for its cards politely.
    private readonly SemaphoreSlim refreshes = new(1, 1);

    private long frame;
    private long bytes;
    private int loads;
    private int smallLoads;

    /// <param name="sizeOf">The memory a texture takes, in bytes.</param>
    /// <param name="budget">How much the textures may take. What is on screen is never let go, even past it.</param>
    /// <param name="warn">Where a failed load is logged.</param>
    public CardImageCache(
        Func<CardImageKey, CancellationToken, Task<LoadedCard<TTexture>>> load,
        Func<TTexture, long> sizeOf,
        long budget,
        Action<string> warn,
        TimeProvider? time = null)
    {
        this.load = load;
        this.sizeOf = sizeOf;
        this.budget = budget;
        this.warn = warn;
        this.time = time ?? TimeProvider.System;
        this.closed = this.closing.Token;
    }

    /// <summary>The image for <paramref name="key"/>, whose load this starts when there is room for it.</summary>
    public CardImage<TTexture> Get(CardImageKey key)
    {
        Entry? entry;
        lock (this.gate)
        {
            if (this.closed.IsCancellationRequested)
                return default;

            if (!this.entries.TryGetValue(key, out entry))
                this.entries[key] = entry = new Entry();
            entry.LastFrame = this.frame;
            if (entry.Texture is not null)
                return new CardImage<TTexture>(entry.Texture, Failed: false);

            var hasRoom = this.loads < MaxLoads && (key.Size == CardSize.Full || this.smallLoads < MaxSmallLoads);
            if (entry.Loading || !hasRoom || this.time.GetUtcNow() < entry.RetryAt)
                return new CardImage<TTexture>(null, Failed: !entry.Loading && entry.Failures > 0);

            entry.Loading = true;
            this.CountLoad(key, 1);
        }

        _ = Task.Run(() => this.LoadAsync(key, entry), CancellationToken.None);
        return default;
    }

    /// <summary>Forgets that <paramref name="key"/> failed, so it is tried again at once.</summary>
    public void Retry(CardImageKey key)
    {
        lock (this.gate)
        {
            if (this.entries.TryGetValue(key, out var entry))
                (entry.Failures, entry.RetryAt) = (0, default);
        }
    }

    /// <summary>
    /// Called as each frame begins, before anything is drawn. Lets textures go when they
    /// have outgrown the budget, but never one drawn on the frame before: it is still on
    /// screen, and would only be loaded again.
    /// </summary>
    public void NewFrame()
    {
        List<TTexture> done;
        lock (this.gate)
        {
            this.frame++;
            done = this.replaced.Where(r => r.Frame < this.frame - 1).Select(r => r.Texture).ToList();
            this.replaced.RemoveAll(r => r.Frame < this.frame - 1);

            if (this.bytes > this.budget)
            {
                var idle = this.entries
                    .Where(e => e.Value.Texture is not null && e.Value.LastFrame < this.frame - 1)
                    .OrderBy(e => e.Value.LastFrame)
                    .ToList();
                foreach (var (key, entry) in idle)
                {
                    if (this.bytes <= this.budget)
                        break;
                    done.Add(entry.Texture!);
                    this.bytes -= entry.Bytes;
                    this.entries.Remove(key);
                }
            }
        }

        done.ForEach(texture => texture.Dispose());
    }

    public void Dispose()
    {
        List<TTexture> held;
        lock (this.gate)
        {
            if (this.closed.IsCancellationRequested)
                return;
            this.closing.Cancel();
            held = [.. this.entries.Values.Select(e => e.Texture).OfType<TTexture>(), .. this.replaced.Select(r => r.Texture)];
            this.entries.Clear();
            this.replaced.Clear();
        }

        held.ForEach(texture => texture.Dispose());
        this.closing.Dispose();
    }

    private async Task LoadAsync(CardImageKey key, Entry entry)
    {
        Func<CancellationToken, Task<TTexture?>>? refresh = null;
        try
        {
            var loaded = await this.load(key, this.closed).ConfigureAwait(false);
            this.Publish(key, entry, loaded.Texture);
            refresh = loaded.Refresh;
        }
        catch (Exception) when (this.closed.IsCancellationRequested)
        {
            // The plugin is unloading.
        }
        catch (Exception ex)
        {
            lock (this.gate)
            {
                entry.Failures++;
                entry.RetryAt = this.time.GetUtcNow() + WaitAfter(ex, entry.Failures);
            }

            this.warn($"Couldn't load card {key.CardId} of deck {key.DeckId}: {ex.Message}");
        }
        finally
        {
            lock (this.gate)
            {
                entry.Loading = false;
                this.CountLoad(key, -1);
            }
        }

        if (refresh is not null)
            await this.RefreshAsync(key, entry, refresh).ConfigureAwait(false);
    }

    /// <summary>A file the site doesn't have isn't likely to turn up soon; anything else may pass in a moment.</summary>
    private static TimeSpan WaitAfter(Exception failure, int failures)
    {
        if (failure is CardImageMissingException)
            return MissingRetry;

        var wait = FirstRetry * Math.Pow(2, Math.Min(failures - 1, 10));
        return wait < LastRetry ? wait : LastRetry;
    }

    private async Task RefreshAsync(CardImageKey key, Entry entry, Func<CancellationToken, Task<TTexture?>> refresh)
    {
        try
        {
            await this.refreshes.WaitAsync(this.closed).ConfigureAwait(false);
            try
            {
                if (await refresh(this.closed).ConfigureAwait(false) is { } changed)
                    this.Publish(key, entry, changed);
            }
            finally
            {
                this.refreshes.Release();
            }
        }
        catch (Exception) when (this.closed.IsCancellationRequested)
        {
            // The plugin is unloading.
        }
        catch (Exception ex)
        {
            // The kept image is still good to show; its next load asks again.
            this.warn($"Couldn't check card {key.CardId} of deck {key.DeckId} for a newer scan: {ex.Message}");
        }
    }

    private void Publish(CardImageKey key, Entry entry, TTexture texture)
    {
        lock (this.gate)
        {
            if (!this.closed.IsCancellationRequested && this.entries.TryGetValue(key, out var held) && held == entry)
            {
                // The one it takes the place of may be in what this frame has already drawn.
                if (entry.Texture is not null)
                    this.replaced.Add((entry.Texture, this.frame));
                this.bytes += this.sizeOf(texture) - entry.Bytes;
                (entry.Texture, entry.Bytes, entry.Failures) = (texture, this.sizeOf(texture), 0);
                return;
            }
        }

        texture.Dispose();
    }

    private void CountLoad(CardImageKey key, int change)
    {
        this.loads += change;
        if (key.Size == CardSize.Small)
            this.smallLoads += change;
    }

    private sealed class Entry
    {
        public TTexture? Texture { get; set; }

        public long Bytes { get; set; }

        public long LastFrame { get; set; }

        public bool Loading { get; set; }

        public int Failures { get; set; }

        public DateTimeOffset RetryAt { get; set; }
    }
}
