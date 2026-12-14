using Dalamud.Interface.Textures;
using Dalamud.Interface.Textures.TextureWraps;
using Dalamud.Plugin.Services;
using TarotGen.Plugin.Core;
using TarotGen.Plugin.Windows;

namespace TarotGen.Plugin.Services;

/// <summary>
/// Card art as ImGui textures: <see cref="CardImageCache{TTexture}"/> decides what is loaded,
/// kept and let go, and this makes the textures, through <see cref="ITextureProvider"/> and
/// off the framework thread.
/// </summary>
public sealed class CardTextureCache : ICardTextures, IDisposable
{
    // Every card of a whole-deck draw at the small size (about 90 MB), and a few opened ones.
    private const long MemoryBudget = 160L * 1024 * 1024;

    private readonly ITextureProvider textures;
    private readonly IPluginLog log;
    private readonly CardImageCache<IDalamudTextureWrap> cache;

    /// <param name="http">A client with no timeout of its own (see <see cref="CardImageStore"/>).</param>
    public CardTextureCache(HttpClient http, ITextureProvider textures, IPluginLog log, string diskDir)
    {
        this.textures = textures;
        this.log = log;
        var store = new CardImageStore(http, Configuration.SiteUrl, diskDir, message => log.Debug(message));
        var readsWebP = new Lazy<bool>(this.ReadsWebP);
        var loader = new CardImageLoader<IDalamudTextureWrap>(store, this.DecodeAsync, () => readsWebP.Value);
        this.cache = new CardImageCache<IDalamudTextureWrap>(
            loader.LoadAsync,
            texture => 4L * texture.Width * texture.Height,
            MemoryBudget,
            message => log.Warning(message));
    }

    /// <inheritdoc/>
    public CardImage<IDalamudTextureWrap> GetCard(int deckId, int cardId, CardSize size)
        => this.cache.Get(new CardImageKey(deckId, cardId, size));

    /// <inheritdoc/>
    public void Retry(int deckId, int cardId)
    {
        this.cache.Retry(new CardImageKey(deckId, cardId, CardSize.Small));
        this.cache.Retry(new CardImageKey(deckId, cardId, CardSize.Full));
    }

    /// <summary>Called as each frame begins, whether or not the window is open.</summary>
    public void NewFrame() => this.cache.NewFrame();

    public void Dispose() => this.cache.Dispose();

    /// <summary>
    /// Dalamud decodes through Windows' own image codecs, and WebP's is an extension that
    /// not every Windows has, nor Wine.
    /// </summary>
    private bool ReadsWebP()
    {
        try
        {
            return this.textures.GetSupportedImageDecoderInfos()
                .Any(codec => codec.Extensions.Contains(".webp", StringComparer.OrdinalIgnoreCase));
        }
        catch (Exception ex)
        {
            this.log.Debug($"Couldn't list the image codecs, so card art loads as PNG: {ex.Message}");
            return false;
        }
    }

    private async Task<IDalamudTextureWrap> DecodeAsync(byte[] bytes, CardImageKey key, CancellationToken ct)
    {
        var name = $"TarotGen deck {key.DeckId} card {key.CardId}";
        var scan = await this.textures.CreateFromImageAsync(bytes, name, ct).ConfigureAwait(false);
        var (width, height) = CardImageFile.FitSmall(scan.Width, scan.Height);
        if (key.Size == CardSize.Full || width == scan.Width)
            return scan;

        // A whole scan takes up to 25 MB as a texture, so a small one is made from it.
        try
        {
            var small = await this.textures.CreateFromExistingTextureAsync(
                scan,
                new TextureModificationArgs { NewWidth = width, NewHeight = height },
                leaveWrapOpen: true,
                name,
                ct).ConfigureAwait(false);
            scan.Dispose();
            return small;
        }
        catch (Exception ex) when (ex is not OperationCanceledException)
        {
            this.log.Debug($"Couldn't make a small texture of {name}: {ex.Message}");
            return scan;
        }
    }
}
