namespace TarotGen.Plugin.Core;

/// <summary>
/// The linked account's readings. What was loaded belongs to the account link it was
/// loaded with: under another one, or none, the list, its error and any answer still on
/// its way count for nothing.
/// </summary>
public sealed class MyReadings
{
    private static readonly State Nothing = new(null, [], null, Version: 0, Loading: false);

    private readonly TarotApiClient api;
    private readonly Lock gate = new();

    private State state = Nothing;
    private int wanted = 1;

    public MyReadings(TarotApiClient api) => this.api = api;

    public IReadOnlyList<Reading> Items => this.Current.Items;

    public string? Error => this.Current.Error;

    public bool Loading => this.Current.Loading;

    // Null stands for no link, which has no readings of its own.
    private State Current => this.state is { Token: not null } held && held.Token == this.api.AccountToken ? held : Nothing;

    /// <summary>
    /// Loads the list when this account's hasn't been, or something has been drawn since;
    /// cheap enough to call on every frame. A load that failed waits for
    /// <see cref="RefreshAsync"/>. The task never fails.
    /// </summary>
    public Task EnsureLoadedAsync() => this.Current.Version == this.wanted ? Task.CompletedTask : this.RefreshAsync();

    /// <summary>Loads the list again, unless it already is being.</summary>
    public Task RefreshAsync()
    {
        State asked;
        lock (this.gate)
        {
            if (this.api.AccountToken is not { } token || this.Current.Loading)
                return Task.CompletedTask;
            this.state = asked = this.Current with { Token = token, Error = null, Version = this.wanted, Loading = true };
        }

        return Task.Run(() => this.LoadAsync(asked));
    }

    /// <summary>The site has a reading the list doesn't: load it again when it is next looked at.</summary>
    public void MarkStale()
    {
        lock (this.gate)
            this.wanted++;
    }

    private async Task LoadAsync(State asked)
    {
        State answered;
        try
        {
            var items = await this.api.GetMyReadingsAsync(this.api.Token).ConfigureAwait(false);
            answered = asked with { Items = items ?? [], Loading = false };
        }
        catch (Exception ex)
        {
            answered = asked with { Items = [], Error = ErrorMessage.From(ex), Loading = false };
        }

        lock (this.gate)
        {
            if (ReferenceEquals(this.state, asked))
                this.state = answered;
        }
    }

    /// <param name="Token">The account link this was loaded with.</param>
    /// <param name="Version">Which of the wanted loads this is.</param>
    private sealed record State(string? Token, IReadOnlyList<Reading> Items, string? Error, int Version, bool Loading);
}
