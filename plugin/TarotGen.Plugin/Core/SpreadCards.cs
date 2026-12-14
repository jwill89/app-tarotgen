namespace TarotGen.Plugin.Core;

/// <summary>A spread's position and the card drawn for it; null when the draw ran short.</summary>
public sealed record PlacedCard(SpreadPosition Position, DrawCard? Card);

/// <summary>
/// A spread reading's cards by where they lie. More can be drawn into a reading on the
/// website than its spread has positions for, and they have none until its owner places
/// them there.
/// </summary>
public sealed record SpreadCards(IReadOnlyList<PlacedCard> Placed, IReadOnlyList<DrawCard> Unplaced)
{
    public static SpreadCards Of(SpreadSnapshot spread, IReadOnlyList<DrawCard> draw)
    {
        var placed = spread.Positions
            .OrderBy(p => p.Order)
            .Select((position, i) => new PlacedCard(position, i < draw.Count ? draw[i] : null))
            .ToList();
        return new SpreadCards(placed, draw.Skip(placed.Count).ToList());
    }
}
