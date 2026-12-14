namespace TarotGen.Plugin.Core;

/// <summary>
/// Drives the browser account-link flow: opens the site's /authorize page
/// (<see cref="LoopbackCodeFlow"/>), then exchanges the code for an account token
/// via POST /api/plugin/token.
/// </summary>
public sealed class LinkService : IDisposable
{
    private readonly TarotApiClient api;
    private readonly ICredentialStore credentials;
    private readonly Action<string> openBrowser;
    private readonly Action<string> warn;
    private readonly TimeProvider time;

    private CancellationTokenSource? flowCts;

    /// <param name="openBrowser">Opens a URL in the player's browser.</param>
    /// <param name="warn">Where a failed link is logged.</param>
    public LinkService(
        TarotApiClient api, ICredentialStore credentials, Action<string> openBrowser, Action<string> warn, TimeProvider? time = null)
    {
        this.api = api;
        this.credentials = credentials;
        this.openBrowser = openBrowser;
        this.warn = warn;
        this.time = time ?? TimeProvider.System;
        api.AccountLinkRefused += this.OnLinkRefused;
    }

    /// <summary>True while a link attempt is in flight.</summary>
    public bool IsBusy { get; private set; }

    /// <summary>Last status/error message for the UI (may be null).</summary>
    public string? Status { get; private set; }

    /// <summary>The site stopped taking this install's account link, and no other has been made since.</summary>
    public bool LinkLost { get; private set; }

    /// <summary>Begin linking (non-blocking; opens the browser). No-op if already busy.</summary>
    public void StartLink()
    {
        if (this.IsBusy)
            return;

        this.IsBusy = true;
        this.Status = "Waiting for you to connect in your browser…";
        this.flowCts = new CancellationTokenSource();
        _ = Task.Run(this.RunAsync);
    }

    /// <summary>Abort an in-flight link attempt.</summary>
    public void Cancel() => this.flowCts?.Cancel();

    /// <summary>
    /// Stops an in-flight link when the plugin unloads. The flow's own
    /// <c>finally</c> releases the token source.
    /// </summary>
    public void Dispose()
    {
        this.api.AccountLinkRefused -= this.OnLinkRefused;
        this.Cancel();
    }

    public void Unlink()
    {
        this.credentials.Clear();
        this.Status = null;
    }

    private void OnLinkRefused()
    {
        this.LinkLost = true;
        if (!this.IsBusy)
            this.Status = "TarotGen.io no longer accepts this plugin's link to your account. Connect again to get your readings back.";
    }

    private async Task RunAsync()
    {
        var cts = this.flowCts!;
        try
        {
            var returned = await LoopbackCodeFlow.RunAsync(
                this.api.SiteUrl + "/authorize",
                "response_type=code&client_id=plugin&scope=account&",
                "Return to the game to finish linking your account. You can close this tab.",
                this.openBrowser,
                this.time,
                cts.Token).ConfigureAwait(false);
            if (returned is null)
            {
                this.Status = cts.IsCancellationRequested ? "Link canceled." : "Link timed out — try again.";
                return;
            }

            var grant = await this.api.ExchangeAccountCodeAsync(returned.Code, returned.Verifier, cts.Token)
                .ConfigureAwait(false);
            if (grant?.Token is not { Length: > 0 } token)
                throw new InvalidOperationException("The server did not return a token.");

            this.credentials.Save(token, grant.DisplayName ?? string.Empty);
            this.LinkLost = false;
            this.Status = $"Linked as {this.credentials.LinkedName}";
        }
        catch (Exception ex)
        {
            // A Cancel() surfaces here (the listener was stopped) — report it as such.
            this.Status = cts.IsCancellationRequested ? "Link canceled." : $"Link failed: {ErrorMessage.From(ex)}";
            if (!cts.IsCancellationRequested)
                this.warn($"Account link failed: {ex.Message}");
        }
        finally
        {
            this.flowCts = null;
            cts.Dispose();
            this.IsBusy = false;
        }
    }
}
