namespace TarotGen.Plugin.Core;

/// <summary>How large a card's image is wanted.</summary>
public enum CardSize
{
    /// <summary>For a spread or a grid: at most <see cref="CardImageFile.SmallWidth"/> pixels wide.</summary>
    Small,

    /// <summary>The whole scan, for the one card the player opens.</summary>
    Full,
}

/// <summary>One card's image at one size.</summary>
public readonly record struct CardImageKey(int DeckId, int CardId, CardSize Size);

/// <summary>
/// A file the site keeps for a card. The master scan is a PNG of several megabytes; the
/// WebP copies made from it, one full size and one <see cref="SmallWidth"/> pixels wide,
/// are a tenth of that or less.
/// </summary>
/// <param name="Address">Where the site serves it, under its origin.</param>
/// <param name="Name">What it is called in the disk cache.</param>
/// <param name="Supersedes">The larger file that needn't stay on disk once this one is there and reads.</param>
public sealed record CardImageFile(string Address, string Name, CardImageFile? Supersedes = null)
{
    /// <summary>How wide the site makes its small copies.</summary>
    public const int SmallWidth = 400;

    /// <summary>
    /// The files that show <paramref name="key"/>, the best first. The master scan comes
    /// last: every card has one, and Windows always reads PNG, where WebP needs a codec
    /// some machines (and Wine) don't have.
    /// </summary>
    public static IReadOnlyList<CardImageFile> For(CardImageKey key, bool readsWebP)
    {
        var deck = $"/assets/decks/{key.DeckId}";
        var card = $"Card_{key.CardId:0000}";
        var name = $"{key.DeckId}_{key.CardId:0000}";
        var master = new CardImageFile($"{deck}/{card}.png", $"{name}.png");
        if (!readsWebP)
            return [master];

        return key.Size == CardSize.Small
            ? [new CardImageFile($"{deck}/thumbs/{card}.webp", $"{name}_small.webp", master), master]
            : [new CardImageFile($"{deck}/{card}.webp", $"{name}.webp", master), master];
    }

    /// <summary>The size a scan is cut down to for <see cref="CardSize.Small"/>, its shape kept.</summary>
    public static (int Width, int Height) FitSmall(int width, int height)
        => width <= SmallWidth
            ? (width, height)
            : (SmallWidth, Math.Max(1, (int)Math.Round((double)height * SmallWidth / width)));
}
