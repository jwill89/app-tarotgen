using System.Collections.Concurrent;

namespace TarotGen.Plugin.Core;

/// <summary>
/// The reports sent about cards' images, each with its own progress, so one that comes back
/// after the player has opened another card says nothing about that card.
/// </summary>
public sealed class CardReports
{
    private readonly TarotApiClient api;
    private readonly ConcurrentDictionary<(int DeckId, int CardId), Report> reports = new();

    public CardReports(TarotApiClient api) => this.api = api;

    /// <summary>True while any report is on its way.</summary>
    public bool Busy => this.reports.Values.Any(r => r.Sending);

    /// <summary>How the report about this card stands, for the player; null when there is none.</summary>
    public string? Status(int deckId, int cardId) => this.Of(deckId, cardId)?.Status;

    public bool IsSending(int deckId, int cardId) => this.Of(deckId, cardId) is { Sending: true };

    /// <summary>Whether the site has this card's report, so it needn't be sent again.</summary>
    public bool IsReported(int deckId, int cardId) => this.Of(deckId, cardId) is { Received: true };

    /// <summary>Forgets how a report that failed went.</summary>
    public void ClearFailure(int deckId, int cardId)
    {
        if (this.Of(deckId, cardId) is { Sending: false, Received: false } failed)
            this.reports.TryRemove(new((deckId, cardId), failed));
    }

    /// <summary>Sends a report. The task never fails.</summary>
    public Task SendAsync(int deckId, int cardId, string cardName, string reason, string details)
    {
        if (this.IsSending(deckId, cardId))
            return Task.CompletedTask;

        this.reports[(deckId, cardId)] = new Report("Sending report…", Sending: true, Received: false);
        return Task.Run(async () =>
        {
            Report answered;
            try
            {
                var status = await this.api.ReportCardAsync(deckId, cardId, cardName, reason, details, this.api.Token)
                    .ConfigureAwait(false);
                answered = new Report(
                    status == "already_reported"
                        ? "You've already reported this card recently. Thanks!"
                        : "Thanks! Your report has been sent.",
                    Sending: false,
                    Received: true);
            }
            catch (Exception ex)
            {
                answered = new Report(ErrorMessage.From(ex), Sending: false, Received: false);
            }

            this.reports[(deckId, cardId)] = answered;
        });
    }

    private Report? Of(int deckId, int cardId) => this.reports.GetValueOrDefault((deckId, cardId));

    private sealed record Report(string Status, bool Sending, bool Received);
}
