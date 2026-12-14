using Dalamud.Interface.Textures.TextureWraps;
using TarotGen.Plugin.Core;

namespace TarotGen.Plugin.Windows;

/// <summary>Where the windows get a card's face from.</summary>
public interface ICardTextures
{
    /// <summary>The face texture for a card, good for this frame only: ask again on the next.</summary>
    CardImage<IDalamudTextureWrap> GetCard(int deckId, int cardId, CardSize size);

    /// <summary>Try a card that couldn't be loaded again now.</summary>
    void Retry(int deckId, int cardId);
}
