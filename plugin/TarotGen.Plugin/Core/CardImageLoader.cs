namespace TarotGen.Plugin.Core;

/// <summary>A card's texture, ready to draw.</summary>
/// <param name="Refresh">
/// Compares the file it was made from with the site's, and gives the texture of the new
/// one when it has changed. Null when that isn't due.
/// </param>
public sealed record LoadedCard<TTexture>(TTexture Texture, Func<CancellationToken, Task<TTexture?>>? Refresh)
    where TTexture : class;

/// <summary>
/// Makes a card's texture from the best of its files that can be had and read
/// (<see cref="CardImageFile.For"/>).
/// </summary>
public sealed class CardImageLoader<TTexture>
    where TTexture : class
{
    private readonly CardImageStore store;
    private readonly Func<byte[], CardImageKey, CancellationToken, Task<TTexture>> decode;
    private readonly Func<bool> readsWebP;

    /// <param name="decode">Makes a texture of a file's bytes; throws when it can't read them.</param>
    /// <param name="readsWebP">Whether this machine has a codec for WebP. Asked on a background thread.</param>
    public CardImageLoader(
        CardImageStore store,
        Func<byte[], CardImageKey, CancellationToken, Task<TTexture>> decode,
        Func<bool> readsWebP)
    {
        this.store = store;
        this.decode = decode;
        this.readsWebP = readsWebP;
    }

    public async Task<LoadedCard<TTexture>> LoadAsync(CardImageKey key, CancellationToken ct)
    {
        var files = CardImageFile.For(key, this.readsWebP());
        foreach (var file in files.SkipLast(1))
        {
            try
            {
                return await this.LoadFileAsync(file, key, ct).ConfigureAwait(false);
            }
            catch (Exception ex) when (ex is CardImageMissingException or InvalidDataException)
            {
                // The next file shows the same card. A site that can't be reached is not
                // caught: the larger file would fare no better.
            }
        }

        return await this.LoadFileAsync(files[^1], key, ct).ConfigureAwait(false);
    }

    /// <exception cref="InvalidDataException">What the site sent can't be read as an image.</exception>
    private async Task<LoadedCard<TTexture>> LoadFileAsync(CardImageFile file, CardImageKey key, CancellationToken ct)
    {
        var image = await this.store.ReadAsync(file, ct).ConfigureAwait(false);
        if (image.FromDisk)
        {
            try
            {
                var texture = await this.decode(image.Bytes, key, ct).ConfigureAwait(false);
                return new LoadedCard<TTexture>(texture, image.CheckDue ? token => this.RefreshAsync(file, key, token) : null);
            }
            catch (Exception ex) when (ex is not OperationCanceledException && !ct.IsCancellationRequested)
            {
                // Damaged on disk. The site has a good one.
                this.store.Discard(file);
                image = await this.store.ReadAsync(file, ct).ConfigureAwait(false);
            }
        }

        var made = await this.DecodeNewAsync(file, image.Bytes, key, ct).ConfigureAwait(false);
        if (file.Supersedes is { } larger)
            this.store.Discard(larger);
        return new LoadedCard<TTexture>(made, Refresh: null);
    }

    private async Task<TTexture?> RefreshAsync(CardImageFile file, CardImageKey key, CancellationToken ct)
        => await this.store.RefreshAsync(file, ct).ConfigureAwait(false) is { } changed
            ? await this.DecodeNewAsync(file, changed, key, ct).ConfigureAwait(false)
            : null;

    /// <summary>Decodes what the site just sent, which stays on disk only if it can be read.</summary>
    private async Task<TTexture> DecodeNewAsync(CardImageFile file, byte[] bytes, CardImageKey key, CancellationToken ct)
    {
        try
        {
            return await this.decode(bytes, key, ct).ConfigureAwait(false);
        }
        catch (Exception ex) when (ex is not OperationCanceledException && !ct.IsCancellationRequested)
        {
            this.store.Discard(file);
            throw new InvalidDataException($"{file.Address} can't be read as an image: {ex.Message}", ex);
        }
    }
}
