using System.Numerics;
using Dalamud.Bindings.ImGui;
using Dalamud.Interface;
using Dalamud.Interface.Textures.TextureWraps;
using Dalamud.Interface.Utility;
using Dalamud.Interface.Utility.Raii;
using Dalamud.Utility;
using TarotGen.Plugin.Core;

namespace TarotGen.Plugin.Windows;

/// <summary>
/// Renders a single reading inside the main window's "Reading" tab. For a spread
/// it lays the cards out on a square canvas at their spread positions (matching
/// the web layout) and lists each position's meaning; for a free draw it shows a
/// wrapped grid. Cards are always face-up; clicking one opens a full-res lightbox.
/// What is on show, and what may replace it, is <see cref="ReadingSession"/>'s.
/// </summary>
public sealed class ReadingPanel
{
    private static readonly Vector4 AccentColor = new(0.85f, 0.75f, 0.5f, 1f);

    // A card's place while its image is on its way, and once it couldn't be had.
    private const uint LoadingEdge = 0x55FFFFFFu;
    private const uint FailedEdge = 0xCC6E6EFFu;
    private const uint FailedText = 0xFF8C8CFFu;

    private readonly TarotApiClient api;
    private readonly CatalogSession catalog;
    private readonly ICardTextures textures;
    private readonly CardReports reports;

    // What is typed in the password box, and the locked reading it is for.
    private string passwordBuffer = "";
    private ShownReading? passwordFor;

    private LightboxCard? lightbox;
    private bool lightboxShowReversed;
    private bool openLightboxRequest;

    // The lightbox's report form: which reason is picked (an index into
    // CardReportReason.All, -1 = none yet) and what the user has written.
    private bool reportFormOpen;
    private int reportReason = -1;
    private string reportDetails = "";

    public ReadingPanel(TarotApiClient api, CatalogSession catalog, ICardTextures textures)
    {
        this.api = api;
        this.catalog = catalog;
        this.textures = textures;
        this.reports = new CardReports(api);
        this.Session = new ReadingSession(api);
    }

    /// <summary>The reading on show, and the requests that change it.</summary>
    public ReadingSession Session { get; }

    /// <summary>Whether a load, an unlock, a lock or a report is still waiting on the site.</summary>
    internal bool Busy => this.Session.Loading || this.Session.Shown is { Locking: true } || this.reports.Busy;

    public void Draw()
    {
        this.DrawContent();

        // Process a card-click from this frame, then render the lightbox popup.
        if (this.openLightboxRequest)
        {
            ImGui.OpenPopup("##cardLightbox");
            this.openLightboxRequest = false;
        }

        this.DrawLightbox();
    }

    private void DrawContent()
    {
        var code = this.Session.Code;
        ImGui.SetNextItemWidth(220 * ImGuiHelpers.GlobalScale);
        if (ImGui.InputTextWithHint("##code", "reading code or share URL", ref code, 256))
            this.Session.Code = code;
        ImGui.SameLine();
        using (ImRaii.Disabled(this.Session.Loading || string.IsNullOrWhiteSpace(code)))
        {
            if (Ui.Button("Open"))
                _ = this.Session.OpenAsync(code);
        }

        ImGui.Separator();

        if (this.Session.Error is { } error)
            Ui.Wrapped(Ui.ErrorColor, error);

        if (this.Session.Loading)
        {
            ImGui.AlignTextToFramePadding();
            ImGui.TextUnformatted("Loading…");
            ImGui.SameLine();
            if (Ui.Button("Cancel"))
                this.Session.Cancel();
            return;
        }

        if (this.Session.Shown is not { } shown)
        {
            if (this.Session.Previous is { } before)
            {
                if (Ui.Button($"Back to \"{ReadingFormat.Title(before.Reading)}\""))
                    this.Session.GoBack();
                return;
            }

            ImGui.TextDisabled("Generate a reading, or open one by its share code above.");
            return;
        }

        if (shown != this.passwordFor)
            (this.passwordFor, this.passwordBuffer) = (shown, "");

        if (shown.Reading.Locked)
            this.DrawLocked(shown.Reading);
        else
            this.DrawReading(shown);
    }

    private void DrawLocked(Reading locked)
    {
        ImGui.TextWrapped($"\"{locked.ReadingName ?? "This reading"}\" is password protected.");
        ImGui.SetNextItemWidth(200 * ImGuiHelpers.GlobalScale);
        ImGui.InputText("##pw", ref this.passwordBuffer, 128, ImGuiInputTextFlags.Password);
        ImGui.SameLine();
        using (ImRaii.Disabled(string.IsNullOrEmpty(this.passwordBuffer)))
        {
            if (Ui.Button("Unlock"))
                _ = this.Session.UnlockAsync(this.passwordBuffer);
        }
    }

    private void DrawReading(ShownReading shown)
    {
        var r = shown.Reading;
        var info = r.ReadingInfo;

        ImGui.TextWrapped(ReadingFormat.Title(r));
        var meta = $"by {r.Reader ?? "Guest"}";
        if (info?.Spread != null)
            meta += $"  ·  {info.Spread.Name}";
        if (!string.IsNullOrEmpty(r.ReadingTime))
            meta += $"  ·  {ReadingFormat.Time(r.ReadingTime)}";
        ImGui.TextDisabled(meta);

        if (shown.Notice != null)
            Ui.Wrapped(Ui.WarnColor, shown.Notice);
        this.DrawLockWarning(shown);

        var url = $"{this.api.SiteUrl}/reading/{r.ReadingId}";
        ImGui.Spacing();
        if (r.IsPrivate)
        {
            Ui.Icon(FontAwesomeIcon.Lock);
            ImGui.SameLine();
            ImGui.TextWrapped("Private: only you can open this reading.");
        }
        else
        {
            DrawShareRow(r.ReadingId, url);
        }

        if (Ui.Button("Open in browser"))
            Util.OpenLink(url);

        if (info?.Spread != null && !string.IsNullOrWhiteSpace(info.Spread.Description))
        {
            ImGui.Spacing();
            ImGui.TextWrapped(info.Spread.Description);
        }

        ImGui.Separator();
        ImGui.TextDisabled("Click a card to view it full size.");

        if (info == null || info.Draw.Count == 0)
        {
            ImGui.TextDisabled("This reading has no cards.");
            return;
        }

        if (info.Spread is { Positions.Count: > 0 } spread)
            this.DrawSpread(info.DeckId, SpreadCards.Of(spread, info.Draw), r.IsOwner);
        else
            this.DrawGrid(info.DeckId, info.Draw, 1);
    }

    /// <summary>
    /// A drawn reading is locked as soon as it is on show, so there is nothing to say of
    /// one that is; this is for when the site didn't do it.
    /// </summary>
    private void DrawLockWarning(ShownReading shown)
    {
        if (shown.LockError is not { } reason)
            return;

        Ui.Wrapped(Ui.WarnColor, $"This reading isn't locked yet, so cards can still be added to it on the website. {reason}");
        if (Ui.Button("Lock it"))
            _ = this.Session.LockAsync(shown);
    }

    /// <summary>The share code is what people paste into a /tell or party chat.</summary>
    private static void DrawShareRow(string readingId, string url)
    {
        ImGui.AlignTextToFramePadding();
        Ui.Label("Share code:");
        ImGui.SameLine();
        ImGui.AlignTextToFramePadding();
        ImGui.TextColored(AccentColor, readingId);
        ImGui.SameLine();
        if (Ui.IconButton("copycode", FontAwesomeIcon.Copy, "Copy code"))
            ImGui.SetClipboardText(readingId);
        ImGui.SameLine();
        if (Ui.IconButton("copylink", FontAwesomeIcon.Link, "Copy link"))
            ImGui.SetClipboardText(url);
        ImGui.SameLine();
        ImGui.AlignTextToFramePadding();
        Ui.HelpMarker("Paste the code into a /tell or party chat — anyone can open it with /tarot <code> or on the website.");
    }

    // ── Spread reading: positioned canvas + per-position details ──────────────

    private void DrawSpread(int deckId, SpreadCards cards, bool isOwner)
    {
        this.DrawPlaced(deckId, cards.Placed);
        if (cards.Unplaced.Count == 0)
            return;

        Ui.Section(FontAwesomeIcon.Plus, "Not on the spread yet");
        Ui.HelpWrapped("Drawn into the reading after its spread was laid out."
            + (isOwner ? " Open it in the browser to place them." : string.Empty));
        this.DrawGrid(deckId, cards.Unplaced, cards.Placed.Count + 1);
    }

    private void DrawPlaced(int deckId, IReadOnlyList<PlacedCard> placed)
    {
        // Two columns: the positioned canvas on the left, the per-position card
        // meanings on the right — mirroring the website and the New Reading preview.
        using var table = ImRaii.Table("##readingspread", 2,
            ImGuiTableFlags.BordersInnerV | ImGuiTableFlags.Resizable);
        if (!table)
        {
            this.DrawSpreadCanvas(deckId, placed);
            Ui.Section(FontAwesomeIcon.ListUl, "Card Details");
            DrawDetails(placed);
            return;
        }

        ImGui.TableSetupColumn("Spread", ImGuiTableColumnFlags.WidthStretch, 0.58f);
        ImGui.TableSetupColumn("Details", ImGuiTableColumnFlags.WidthStretch, 0.42f);
        ImGui.TableNextRow();

        ImGui.TableNextColumn();
        this.DrawSpreadCanvas(deckId, placed);

        ImGui.TableNextColumn();
        Ui.Section(FontAwesomeIcon.ListUl, "Card Details");
        DrawDetails(placed);
    }

    private void DrawSpreadCanvas(int deckId, IReadOnlyList<PlacedCard> placed)
    {
        var fit = SpreadLayout.ComputeFit(placed.Select(c => c.Position).ToList());
        var sizePct = SpreadLayout.CardSizePct(fit);

        var scale = ImGuiHelpers.GlobalScale;
        var avail = ImGui.GetContentRegionAvail().X;
        var canvas = Math.Clamp(avail, 180f, 460f * scale);

        var origin = ImGui.GetCursorScreenPos();
        ImGui.InvisibleButton("##spreadcanvas", new Vector2(canvas, canvas));
        var canvasClicked = ImGui.IsItemClicked();

        var dl = ImGui.GetWindowDrawList();
        dl.AddRect(origin, origin + new Vector2(canvas, canvas), 0x22FFFFFFu, 6f);

        var cardWpx = sizePct.X / 100f * canvas;
        var cardHpx = sizePct.Y / 100f * canvas;

        Vector2 CenterOf(SpreadPosition p)
        {
            var proj = SpreadLayout.Project(fit, p.X, p.Y);
            return origin + new Vector2(proj.X / 100f * canvas, proj.Y / 100f * canvas);
        }

        foreach (var (position, card) in placed)
        {
            var center = CenterOf(position);
            var image = card != null ? this.textures.GetCard(deckId, card.CardId, CardSize.Small) : default;

            if (image.Texture != null)
            {
                SpreadDraw.RotatedImage(dl, image.Texture.Handle, center, cardWpx, cardHpx, position.Rotation, card!.Reversed);
            }
            else
            {
                SpreadDraw.RotatedRect(dl, center, cardWpx, cardHpx, position.Rotation, image.Failed ? FailedEdge : LoadingEdge);
                if (image.Failed)
                    SpreadDraw.CenteredText(dl, center, "Couldn't\nload", FailedText);
            }
        }

        foreach (var (position, _) in placed)
        {
            var badge = CenterOf(position) + new Vector2(-cardWpx / 2f + 9f * scale, -cardHpx / 2f + 9f * scale);
            SpreadDraw.OrderBadge(dl, badge, position.Order, scale);
        }

        // Click → lightbox (topmost card wins).
        if (canvasClicked)
        {
            var mouse = ImGui.GetMousePos();
            var hit = placed.LastOrDefault(c =>
                c.Card != null && SpreadGeometry.HitTest(mouse, CenterOf(c.Position), cardWpx, cardHpx, c.Position.Rotation));
            if (hit is { Card: { } card })
                this.OpenLightbox(deckId, card, hit.Position.Title);
        }
    }

    private static void DrawDetails(IReadOnlyList<PlacedCard> placed)
    {
        foreach (var (p, card) in placed)
        {
            ImGui.TextColored(AccentColor, $"{p.Order}.");
            ImGui.SameLine();
            if (!string.IsNullOrWhiteSpace(p.Title))
            {
                ImGui.TextUnformatted(p.Title);
                ImGui.SameLine();
                ImGui.TextDisabled("—");
                ImGui.SameLine();
            }

            if (card != null)
                ImGui.TextUnformatted(card.CardName + (card.Reversed ? "  (reversed)" : ""));
            else
                ImGui.TextDisabled("—");

            // What the position asks, when the spread says: under its line, never in place of the title.
            if (!string.IsNullOrWhiteSpace(p.Description))
            {
                using (Ui.Body())
                    Ui.HelpWrapped(p.Description);
            }
        }
    }

    // ── Cards with no position: a wrapped grid ────────────────────────────────

    /// <param name="firstOrder">The number the first card gets; the rest count on from it.</param>
    private void DrawGrid(int deckId, IReadOnlyList<DrawCard> cards, int firstOrder)
    {
        var deck = this.catalog.Current.DeckById(deckId);
        var aw = deck?.CardAspectW ?? 5.0;
        var ah = deck?.CardAspectH ?? 8.6;
        var scale = ImGuiHelpers.GlobalScale;
        var cardW = 100f * scale;
        var cardH = (float)(cardW * (ah / aw));
        var spacing = ImGui.GetStyle().ItemSpacing.X;
        var avail = ImGui.GetContentRegionAvail().X;
        var perRow = Math.Max(1, (int)(avail / (cardW + spacing)));

        for (var i = 0; i < cards.Count; i++)
        {
            if (i % perRow != 0)
                ImGui.SameLine();
            this.DrawGridCard(deckId, firstOrder + i, cards[i], cardW, cardH);
        }
    }

    private void DrawGridCard(int deckId, int order, DrawCard card, float cardW, float cardH)
    {
        ImGui.BeginGroup();

        var size = new Vector2(cardW, cardH);
        var topLeft = ImGui.GetCursorScreenPos();
        ImGui.InvisibleButton($"##gcard{deckId}_{order}_{card.CardId}", size);
        var clicked = ImGui.IsItemClicked();

        var dl = ImGui.GetWindowDrawList();
        var image = this.textures.GetCard(deckId, card.CardId, CardSize.Small);
        if (image.Texture != null)
        {
            var uvMin = card.Reversed ? new Vector2(1, 1) : Vector2.Zero;
            var uvMax = card.Reversed ? Vector2.Zero : Vector2.One;
            dl.AddImage(image.Texture.Handle, topLeft, topLeft + size, uvMin, uvMax, 0xFFFFFFFFu);
        }
        else
        {
            dl.AddRectFilled(topLeft, topLeft + size, 0x40303030u, 4f);
            dl.AddRect(topLeft, topLeft + size, image.Failed ? FailedEdge : LoadingEdge, 4f);
            if (image.Failed)
                SpreadDraw.CenteredText(dl, topLeft + (size / 2f), "Couldn't\nload", FailedText);
        }

        var scale = ImGuiHelpers.GlobalScale;
        SpreadDraw.OrderBadge(dl, topLeft + new Vector2(9f * scale, 9f * scale), order, scale);

        ImGui.PushTextWrapPos(ImGui.GetCursorPosX() + cardW);
        ImGui.TextUnformatted(card.CardName + (card.Reversed ? "  (rev)" : ""));
        ImGui.PopTextWrapPos();

        ImGui.EndGroup();

        if (clicked)
            this.OpenLightbox(deckId, card);
    }

    // ── Lightbox ──────────────────────────────────────────────────────────────

    internal void OpenLightbox(int deckId, DrawCard card, string? positionTitle = null)
    {
        this.lightbox = new LightboxCard(deckId, card.CardId, card.CardName, card.Reversed, positionTitle);
        this.lightboxShowReversed = card.Reversed;
        this.reports.ClearFailure(deckId, card.CardId);
        this.reportFormOpen = false;
        this.reportReason = -1;
        this.reportDetails = "";
        this.openLightboxRequest = true;
    }

    private void DrawLightbox()
    {
        var vp = ImGui.GetMainViewport();
        // Re-centered every frame (the popup can't be moved anyway) so it stays on
        // screen as the report form grows and shrinks it.
        ImGui.SetNextWindowPos(vp.WorkPos + (vp.WorkSize / 2f), ImGuiCond.Always, new Vector2(0.5f, 0.5f));

        using var popup = ImRaii.Popup("##cardLightbox", ImGuiWindowFlags.NoMove | ImGuiWindowFlags.AlwaysAutoResize);
        if (!popup)
        {
            this.lightbox = null;
            return;
        }

        if (this.lightbox is not { } lb)
        {
            ImGui.CloseCurrentPopup();
            return;
        }

        // Once the report goes through the card counts as reported, which hides the form.
        var reported = this.reports.IsReported(lb.DeckId, lb.CardId);
        var showReportForm = this.reportFormOpen && !reported;

        this.DrawLightboxCard(lb, showReportForm);

        // Card name with its position meaning, plus orientation.
        var caption = lb.Name;
        if (!string.IsNullOrWhiteSpace(lb.PositionTitle))
            caption = $"{lb.PositionTitle}  ·  {caption}";
        if (lb.Reversed)
            caption += this.lightboxShowReversed ? "  (Reversed)" : "  (shown upright)";
        ImGui.TextWrapped(caption);

        if (lb.Reversed)
        {
            if (Ui.Button(this.lightboxShowReversed ? "Flip upright" : "Show reversed"))
                this.lightboxShowReversed = !this.lightboxShowReversed;
            ImGui.SameLine();
        }

        if (Ui.Button("Close"))
            ImGui.CloseCurrentPopup();

        ImGui.SameLine();
        using (ImRaii.Disabled(this.reports.IsSending(lb.DeckId, lb.CardId) || reported))
        {
            if (Ui.Button(reported ? "Reported" : "Report a problem"))
                this.reportFormOpen = !this.reportFormOpen;
        }

        if (showReportForm)
            this.DrawReportForm(lb);

        if (this.reports.Status(lb.DeckId, lb.CardId) is { } status)
            ImGui.TextDisabled(status);
    }

    /// <summary>The card, at the size of the screen: its small image stands in while the whole scan is on its way.</summary>
    private void DrawLightboxCard(LightboxCard lb, bool showReportForm)
    {
        var full = this.textures.GetCard(lb.DeckId, lb.CardId, CardSize.Full);
        var image = full.Texture ?? this.textures.GetCard(lb.DeckId, lb.CardId, CardSize.Small).Texture;
        if (image != null)
            this.DrawScan(image, showReportForm);

        if (full.Failed)
        {
            ImGui.AlignTextToFramePadding();
            ImGui.TextColored(Ui.ErrorColor, image is null ? "Couldn't load this card's image." : "Couldn't load the full-size image.");
            ImGui.SameLine();
            if (Ui.Button("Try again"))
                this.textures.Retry(lb.DeckId, lb.CardId);
        }
        else if (full.Texture is null)
        {
            ImGui.TextUnformatted(image is null ? "Loading…" : "Loading the full-size image…");
        }
    }

    private void DrawScan(IDalamudTextureWrap image, bool showReportForm)
    {
        var vp = ImGui.GetMainViewport();
        var nat = image.Size;
        // Give the report form room below the card while it's open.
        var maxH = vp.WorkSize.Y * (showReportForm ? 0.5f : 0.82f);
        var maxW = vp.WorkSize.X * 0.9f;
        var scale = Math.Min(maxH / Math.Max(1f, nat.Y), maxW / Math.Max(1f, nat.X));
        var display = new Vector2(nat.X * scale, nat.Y * scale);

        var uvMin = this.lightboxShowReversed ? new Vector2(1, 1) : Vector2.Zero;
        var uvMax = this.lightboxShowReversed ? Vector2.Zero : Vector2.One;
        ImGui.Image(image.Handle, display, uvMin, uvMax);
    }

    /// <summary>
    /// What's wrong with the card, and where: the reason tells the admins what kind
    /// of fix it needs (a re-scan, a re-crop, a different image), the details where
    /// to look. "Something else" needs details, since it says nothing on its own.
    /// </summary>
    private void DrawReportForm(LightboxCard lb)
    {
        var scale = ImGuiHelpers.GlobalScale;
        var width = Math.Max(ImGui.GetContentRegionAvail().X, 340f * scale);

        ImGui.Spacing();
        ImGui.Separator();
        Ui.Label("What's wrong?");
        for (var i = 0; i < CardReportReason.All.Count; i++)
        {
            var option = CardReportReason.All[i];
            if (ImGui.RadioButton($"{option.Label}##reason{i}", this.reportReason == i))
                this.reportReason = i;
            ImGui.SameLine();
            Ui.Help(option.Hint);
        }

        var chosen = this.reportReason >= 0 ? CardReportReason.All[this.reportReason] : null;

        ImGui.Spacing();
        Ui.Label(chosen?.RequiresDetails == true ? "Details (required)" : "Details (optional)");
        Ui.Help(chosen?.Prompt ?? "Anything that helps us find the problem");
        // ImGui caps the buffer in UTF-8 bytes, so non-ASCII text stops a little short
        // of the server's character limit — never past it.
        ImGui.InputTextMultiline(
            "##reportDetails",
            ref this.reportDetails,
            CardReportReason.MaxDetailsLength,
            new Vector2(width, ImGui.GetTextLineHeight() * 4.5f));
        ImGui.TextDisabled($"{this.reportDetails.Length} / {CardReportReason.MaxDetailsLength}");

        var canSend = chosen != null && (!chosen.RequiresDetails || !string.IsNullOrWhiteSpace(this.reportDetails));
        using (ImRaii.Disabled(this.reports.IsSending(lb.DeckId, lb.CardId) || !canSend))
        {
            if (Ui.PrimaryButton("Send report"))
                this.SendReport();
        }

        ImGui.SameLine();
        if (Ui.Button("Cancel"))
            this.reportFormOpen = false;
    }

    /// <summary>Open the lightbox's report form with a reason picked and details written.</summary>
    internal void FillReport(int reason, string details)
    {
        this.reportFormOpen = true;
        this.reportReason = reason;
        this.reportDetails = details;
    }

    /// <summary>Send the report form for the card in the lightbox.</summary>
    internal void SendReport()
    {
        if (this.lightbox is not { } lb || this.reportReason < 0)
            return;

        var chosen = CardReportReason.All[this.reportReason];
        _ = this.reports.SendAsync(lb.DeckId, lb.CardId, lb.Name, chosen.Key, this.reportDetails.Trim());
    }

    private readonly record struct LightboxCard(int DeckId, int CardId, string Name, bool Reversed, string? PositionTitle);
}
