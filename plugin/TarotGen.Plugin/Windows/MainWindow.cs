using System.Numerics;
using Dalamud.Bindings.ImGui;
using Dalamud.Interface;
using Dalamud.Interface.Utility;
using Dalamud.Interface.Utility.Raii;
using Dalamud.Interface.Windowing;
using Dalamud.Utility;
using TarotGen.Plugin.Core;

namespace TarotGen.Plugin.Windows;

/// <summary>
/// The single plugin window. Everything lives here as tabs — New Reading, Reading
/// (hosted by <see cref="ReadingPanel"/>), My Readings, and Account.
/// </summary>
public sealed class MainWindow : Window, IDisposable
{
    private readonly TarotApiClient api;
    private readonly CatalogSession catalog;
    private readonly ReadingPanel readingPanel;
    private readonly DrawSession draw;
    private readonly MyReadings myReadings;
    private readonly LinkService linkService;
    private readonly DrawKeyService drawKeys;
    private readonly Configuration config;
    private readonly Action saveConfig;

    private bool onboardingShown;
    private bool drawKeyNoticeShown;

    private static readonly string PluginVersion =
        typeof(MainWindow).Assembly.GetName().Version?.ToString(3) ?? "0.0.0";

    private int defaultFreeDrawCount; // Settings default; New Reading's own count starts on it
    private DateTime defaultsSavedAt = DateTime.MinValue; // drives the transient "Saved ✓"

    private string myReadingsFilter = string.Empty;

    // The tab the next frame selects, once.
    private Tab? requestedTab;

    /// <param name="saveConfig">Persists <paramref name="config"/>.</param>
    public MainWindow(
        TarotApiClient api,
        CatalogSession catalog,
        ReadingPanel readingPanel,
        LinkService linkService,
        DrawKeyService drawKeys,
        Configuration config,
        Action saveConfig)
        : base("TarotGen###TarotGenMain")
    {
        this.api = api;
        this.catalog = catalog;
        this.readingPanel = readingPanel;
        this.myReadings = new MyReadings(api);
        this.draw = new DrawSession(api, readingPanel.Session, catalog, this.myReadings, config, saveConfig)
        {
            FreeDrawCount = config.FreeDrawCount,
        };
        this.draw.Shown += () => this.requestedTab = Tab.Reading;
        this.linkService = linkService;
        this.drawKeys = drawKeys;
        this.config = config;
        this.saveConfig = saveConfig;
        this.defaultFreeDrawCount = Math.Max(1, config.FreeDrawCount);
        this.Size = new Vector2(680, 780);
        this.SizeCondition = ImGuiCond.FirstUseEver;
        this.SizeConstraints = new WindowSizeConstraints
        {
            MinimumSize = new Vector2(460, 420),
            MaximumSize = new Vector2(1400, 2000),
        };
    }

    /// <summary>The window's tabs.</summary>
    internal enum Tab
    {
        Reading,
        NewReading,
        MyReadings,
        Settings,
    }

    /// <summary>Whether the catalog, a draw or My Readings is still waiting on the site.</summary>
    internal bool Busy => this.catalog.Loading || this.draw.Drawing || this.myReadings.Loading || this.readingPanel.Busy;

    /// <summary>Draw a reading with the New Reading tab's options (its Generate button).</summary>
    internal void StartGenerate() => _ = this.draw.StartAsync();

    /// <summary>Open a reading by code and switch to the Reading tab.</summary>
    public void ShowReading(string idOrUrl)
    {
        _ = this.readingPanel.Session.OpenAsync(idOrUrl);
        this.Show(Tab.Reading);
    }

    /// <summary>Open the window on the Settings tab (the config/gear button).</summary>
    public void ShowSettings() => this.Show(Tab.Settings);

    /// <summary>Open the window on <paramref name="tab"/>.</summary>
    internal void Show(Tab tab)
    {
        this.requestedTab = tab;
        this.IsOpen = true;
    }

    public override void Draw()
    {
        _ = this.catalog.EnsureFreshAsync(this.config.DefaultDeckId, this.config.DefaultSpreadId);

        // First-run onboarding — shown once, ever. The popup id must match the
        // PopupModal below exactly (### makes only the trailing id part hash).
        if (!this.config.OnboardingComplete && !this.onboardingShown)
        {
            this.onboardingShown = true;
            ImGui.OpenPopup("Welcome to TarotGen###onboarding");
        }

        // Set up before draw keys existed: tell the player once why drawing stopped
        // and how to get a key. A linked install can still draw, so it never asks.
        if (this.config.OnboardingComplete && !this.config.DrawKeyNoticeSeen && !this.drawKeyNoticeShown)
        {
            this.drawKeyNoticeShown = true;
            if (this.api.CanDraw)
                this.MarkDrawKeyNoticeSeen();
            else
                ImGui.OpenPopup("Drawing now needs a draw key###drawKeyNotice");
        }

        using (var tabs = ImRaii.TabBar("##tarotgen-tabs"))
        {
            if (tabs)
            {
                var requested = this.requestedTab;
                this.requestedTab = null;
                ImGuiTabItemFlags Flags(Tab tab) => requested == tab ? ImGuiTabItemFlags.SetSelected : ImGuiTabItemFlags.None;

                using (var t = ImRaii.TabItem("Reading", Flags(Tab.Reading)))
                {
                    if (t)
                        this.readingPanel.Draw();
                }

                using (var t = ImRaii.TabItem("New Reading", Flags(Tab.NewReading)))
                {
                    if (t)
                        this.DrawNewReadingTab();
                }

                // My Readings is a linked account's. It stays when the site drops the link,
                // so a player on it is told rather than moved.
                if (this.api.IsLinked || this.linkService.LinkLost)
                {
                    using var t = ImRaii.TabItem("My Readings", Flags(Tab.MyReadings));
                    if (t)
                        this.DrawMyReadingsTab();
                }

                using (var t = ImRaii.TabItem("Settings", Flags(Tab.Settings)))
                {
                    if (t)
                        this.DrawSettingsTab();
                }
            }
        }

        this.DrawOnboarding();
        this.DrawDrawKeyNotice();
    }

    private void DrawOnboarding()
    {
        var vp = ImGui.GetMainViewport();
        var scale = ImGuiHelpers.GlobalScale;
        ImGui.SetNextWindowPos(vp.WorkPos + (vp.WorkSize / 2f), ImGuiCond.Appearing, new Vector2(0.5f, 0.5f));
        ImGui.SetNextWindowSize(new Vector2(440 * scale, 0), ImGuiCond.Appearing);

        using var popup = ImRaii.PopupModal("Welcome to TarotGen###onboarding", ImGuiWindowFlags.AlwaysAutoResize);
        if (!popup)
            return;

        ImGui.PushTextWrapPos(420 * scale);
        ImGui.TextWrapped("Draw and view TarotGen.io tarot readings without leaving the game.");
        ImGui.Spacing();
        ImGui.TextColored(Ui.SectionColor, "How it works");
        ImGui.BulletText("New Reading: pick a deck + spread (or a free draw) and draw.");
        ImGui.BulletText("Without an account, your first draw asks for a draw key: a quick check in your browser.");
        ImGui.BulletText("Reading: view the cards, click one for full-res, copy the share code.");
        ImGui.BulletText("Share a reading's code in chat — anyone can open it with /tarot <code>.");
        ImGui.Spacing();
        ImGui.TextColored(Ui.SectionColor, "Optional: connect your account");
        ImGui.TextWrapped(
            "Link your TarotGen.io account to give readings a title or a password, and to list them on My Readings.");
        ImGui.PopTextWrapPos();

        ImGui.Spacing();
        ImGui.Separator();

        if (Ui.PrimaryButton("Connect to TarotGen.io"))
        {
            this.StartLink();
            this.CompleteOnboarding();
        }

        ImGui.SameLine();
        if (Ui.Button("Maybe later"))
            this.CompleteOnboarding();
    }

    /// <summary>Link an account, on the tab that shows how it is going.</summary>
    internal void StartLink()
    {
        this.linkService.StartLink();
        this.requestedTab = Tab.Settings;
    }

    private void CompleteOnboarding()
    {
        this.config.OnboardingComplete = true;
        // Onboarding already explains draw keys; the upgrade notice is not for this install.
        this.config.DrawKeyNoticeSeen = true;
        this.saveConfig();
        ImGui.CloseCurrentPopup();
    }

    private void DrawDrawKeyNotice()
    {
        var vp = ImGui.GetMainViewport();
        var scale = ImGuiHelpers.GlobalScale;
        ImGui.SetNextWindowPos(vp.WorkPos + (vp.WorkSize / 2f), ImGuiCond.Appearing, new Vector2(0.5f, 0.5f));
        ImGui.SetNextWindowSize(new Vector2(460 * scale, 0), ImGuiCond.Appearing);

        using var popup = ImRaii.PopupModal("Drawing now needs a draw key###drawKeyNotice", ImGuiWindowFlags.AlwaysAutoResize);
        if (!popup)
            return;

        ImGui.PushTextWrapPos(440 * scale);
        ImGui.TextWrapped(
            "To keep bots out, TarotGen.io now asks for a quick check that you're a person before drawing "
            + "without an account. The game can't show that check, so this plugin needs a draw key. You get "
            + "one once:");
        ImGui.Spacing();
        ImGui.TextColored(Ui.SectionColor, "How to get one");
        ImGui.BulletText("Click \"Get a draw key\" below (it's on the New Reading tab too).");
        ImGui.BulletText("Your browser opens TarotGen.io: pass the check, then click \"Get Draw Key\".");
        ImGui.BulletText("Come back to the game. The plugin keeps the key and draws as before.");
        ImGui.Spacing();
        ImGui.TextWrapped(
            "Or link your TarotGen.io account instead: a linked plugin draws without a key, and your "
            + "readings go to My Readings.");
        ImGui.PopTextWrapPos();

        ImGui.Spacing();
        ImGui.Separator();

        if (Ui.PrimaryButton("Get a draw key"))
        {
            this.drawKeys.StartGetKey();
            // Its progress and any error show on the New Reading tab.
            this.requestedTab = Tab.NewReading;
            this.CloseDrawKeyNotice();
        }

        ImGui.SameLine();
        if (Ui.Button("Link my account"))
        {
            this.StartLink();
            this.CloseDrawKeyNotice();
        }

        ImGui.SameLine();
        if (Ui.Button("Later"))
            this.CloseDrawKeyNotice();
    }

    private void CloseDrawKeyNotice()
    {
        this.MarkDrawKeyNoticeSeen();
        ImGui.CloseCurrentPopup();
    }

    private void MarkDrawKeyNoticeSeen()
    {
        this.config.DrawKeyNoticeSeen = true;
        this.saveConfig();
    }

    // ── New Reading tab ───────────────────────────────────────────────────────

    private void DrawNewReadingTab()
    {
        if (this.catalog.Loading)
        {
            ImGui.TextUnformatted("Loading decks and spreads…");
            return;
        }

        if (this.catalog.Error is { } error)
        {
            Ui.Wrapped(Ui.ErrorColor, error);
            if (Ui.Button("Retry"))
                this.catalog.Expire();
            return;
        }

        if (this.catalog.Notice is { } notice)
            Ui.Wrapped(Ui.WarnColor, notice);

        Ui.Section(FontAwesomeIcon.LayerGroup, "Deck");
        using (Ui.Body())
        {
            this.DrawDeckCombo();
            if (this.catalog.SelectedDeck is { AdditionalCards: > 0 } deck)
            {
                var additional = this.draw.UseAdditionalCards;
                if (ImGui.Checkbox($"Include this deck's {deck.AdditionalCards} extra card(s)", ref additional))
                    this.draw.UseAdditionalCards = additional;
            }
        }

        Ui.Section(FontAwesomeIcon.Table, "Spread");
        using (Ui.Body())
        {
            this.DrawSpreadCombo();
            if (this.catalog.SelectedSpread is { } spread)
                DrawSpreadDetailsColumns(spread);
            else
                this.DrawFreeDrawCount();
        }

        Ui.Section(FontAwesomeIcon.SlidersH, "Options");
        using (Ui.Body())
        {
            var reversals = this.draw.UseReversals;
            if (ImGui.Checkbox("Reversed cards", ref reversals))
                this.draw.UseReversals = reversals;

            if (this.api.IsLinked)
                this.DrawOwnerOptions();
            else
                Ui.Help("Link your account (Settings tab) to set a title, hide your name, or add a password.");
        }

        ImGui.Spacing();
        this.DrawGenerateButton();
    }

    private void DrawOwnerOptions()
    {
        var scale = ImGuiHelpers.GlobalScale;
        var (title, hideUser, password) = (this.draw.Title, this.draw.HideUser, this.draw.Password);
        ImGui.SetNextItemWidth(-1);
        if (ImGui.InputTextWithHint("##rtitle", "Reading title (optional)", ref title, 100))
            this.draw.Title = title;
        if (ImGui.Checkbox("Hide my name", ref hideUser))
            this.draw.HideUser = hideUser;
        ImGui.SetNextItemWidth(240 * scale);
        if (ImGui.InputTextWithHint("##rpw", "Password (optional)", ref password, 128, ImGuiInputTextFlags.Password))
            this.draw.Password = password;
    }

    private void DrawGenerateButton()
    {
        if (!this.api.CanDraw)
        {
            this.DrawGetKeyPrompt();
            return;
        }

        var scale = ImGuiHelpers.GlobalScale;
        using (ImRaii.Disabled(this.draw.Drawing || this.catalog.SelectedDeck == null))
        {
            if (Ui.PrimaryButton("Generate Reading", new Vector2(-1, 36 * scale)))
                this.StartGenerate();
        }

        if (this.draw.Drawing)
            ImGui.TextUnformatted("Drawing…");
        if (this.draw.Error is { } error)
            Ui.Wrapped(Ui.ErrorColor, error);
        if (this.draw.Waiting is { } waiting)
        {
            ImGui.AlignTextToFramePadding();
            ImGui.TextUnformatted($"Drawn: {ReadingFormat.Title(waiting.Reading)}");
            ImGui.SameLine();
            if (Ui.Button("Show it"))
                this.draw.ShowWaiting();
        }
    }

    /// <summary>
    /// An unlinked install without a draw key. The site asks a signed-out draw to
    /// pass a browser challenge, which the game can't show, so the player passes
    /// it once on the site and the install keeps the key it gets.
    /// </summary>
    private void DrawGetKeyPrompt()
    {
        ImGui.TextWrapped(
            "To draw without an account, this install needs a draw key. Getting one opens TarotGen.io in "
            + "your browser for a quick check that you're a person; after that, drawing doesn't ask again.");
        Ui.Help("Or link your account on the Settings tab.");
        ImGui.Spacing();

        using (ImRaii.Disabled(this.drawKeys.IsBusy))
        {
            if (Ui.PrimaryButton("Get a draw key", new Vector2(-1, 36 * ImGuiHelpers.GlobalScale)))
            {
                this.draw.ClearError();
                this.drawKeys.StartGetKey();
            }
        }

        if (this.drawKeys.IsBusy && Ui.Button("Cancel"))
            this.drawKeys.Cancel();

        if (!string.IsNullOrEmpty(this.drawKeys.Status))
            ImGui.TextWrapped(this.drawKeys.Status);
        // Why the key went, when the site turned it down on a draw.
        if (this.draw.Error is { } error)
            Ui.Wrapped(Ui.ErrorColor, error);
    }

    private void DrawDeckCombo()
    {
        var selected = this.catalog.SelectedDeck;
        var label = selected?.Name ?? "Select a deck…";
        ImGui.SetNextItemWidth(-1);
        using var combo = ImRaii.Combo("##deck", label);
        if (!combo)
            return;

        var first = true;
        foreach (var group in this.catalog.Current.DeckGroups)
        {
            if (!first)
                ImGui.Separator();
            first = false;

            ImGui.TextDisabled(group.Header);
            foreach (var d in group.Decks)
            {
                var extra = d.AdditionalCards > 0 ? $"  (+{d.AdditionalCards})" : string.Empty;
                var artist = string.IsNullOrWhiteSpace(d.Artist) ? string.Empty : $"   ·  {d.Artist}";
                if (ImGui.Selectable($"{d.Name}{artist}{extra}##deck{d.DeckId}", d.DeckId == selected?.DeckId))
                    this.draw.SelectDeck(d);
            }
        }
    }

    private void DrawSpreadCombo()
    {
        var selected = this.catalog.SelectedSpread;
        var label = selected?.Name ?? "Free draw";
        ImGui.SetNextItemWidth(-1);
        using var combo = ImRaii.Combo("##spread", label);
        if (!combo)
            return;

        if (ImGui.Selectable("Free draw", selected == null))
            this.catalog.SelectSpread(null);

        this.DrawSpreadItems("spread", s => s.SpreadId == selected?.SpreadId, this.catalog.SelectSpread);
    }

    /// <summary>
    /// A spread picker's list after its "Free draw": each category's heading over
    /// its spreads, or one list with no headings when the API sent no categories.
    /// </summary>
    private void DrawSpreadItems(string id, Func<Spread, bool> isSelected, Action<Spread> pick)
    {
        foreach (var group in this.catalog.Current.SpreadGroups)
        {
            if (group.Header != null)
            {
                ImGui.Separator();
                ImGui.TextDisabled(group.Header);
            }

            foreach (var s in group.Spreads)
            {
                var cards = s.CardCount == 1 ? "1 card" : $"{s.CardCount} cards";
                if (ImGui.Selectable($"{s.Name}   ({cards})##{id}{s.SpreadId}", isSelected(s)))
                    pick(s);
            }
        }
    }

    private void DrawFreeDrawCount()
    {
        if (this.catalog.SelectedDeck is not { } deck)
            return;

        var count = this.draw.FreeDrawCount;
        ImGui.SetNextItemWidth(200 * ImGuiHelpers.GlobalScale);
        if (ImGui.SliderInt("Number of cards", ref count, 1, deck.MaxDrawCount(this.draw.UseAdditionalCards)))
            this.draw.FreeDrawCount = count;
    }

    private static void DrawSpreadDetailsColumns(Spread spread)
    {
        var positions = spread.Positions.OrderBy(p => p.Order).ToList();

        using var table = ImRaii.Table("##spreaddetail", 2, ImGuiTableFlags.BordersInnerV);
        if (!table)
            return;

        ImGui.TableSetupColumn("Preview", ImGuiTableColumnFlags.WidthStretch, 0.55f);
        ImGui.TableSetupColumn("Details", ImGuiTableColumnFlags.WidthStretch, 0.45f);
        ImGui.TableNextRow();

        ImGui.TableNextColumn();
        DrawSpreadPreview(positions);

        ImGui.TableNextColumn();
        ImGui.TextDisabled(spread.CardCount == 1 ? "1 card" : $"{spread.CardCount} cards");
        if (!string.IsNullOrWhiteSpace(spread.Description))
            ImGui.TextWrapped(spread.Description);
        ImGui.Spacing();
        foreach (var p in positions)
        {
            var title = string.IsNullOrWhiteSpace(p.Title) ? $"Position {p.Order}" : p.Title;
            ImGui.TextWrapped($"{p.Order}. {title}");
            if (!string.IsNullOrWhiteSpace(p.Description))
            {
                using (Ui.Body())
                    Ui.HelpWrapped(p.Description);
            }
        }
    }

    private static void DrawSpreadPreview(List<SpreadPosition> positions)
    {
        if (positions.Count == 0)
            return;

        var fit = SpreadLayout.ComputeFit(positions);
        var sizePct = SpreadLayout.CardSizePct(fit);
        var scale = ImGuiHelpers.GlobalScale;
        var canvas = Math.Clamp(ImGui.GetContentRegionAvail().X, 120f, 440f * scale);

        var origin = ImGui.GetCursorScreenPos();
        ImGui.Dummy(new Vector2(canvas, canvas));
        var dl = ImGui.GetWindowDrawList();
        dl.AddRect(origin, origin + new Vector2(canvas, canvas), 0x22FFFFFFu, 4f);
        var cardWpx = sizePct.X / 100f * canvas;
        var cardHpx = sizePct.Y / 100f * canvas;

        foreach (var p in positions)
        {
            var proj = SpreadLayout.Project(fit, p.X, p.Y);
            var center = origin + new Vector2(proj.X / 100f * canvas, proj.Y / 100f * canvas);
            SpreadDraw.RotatedRect(dl, center, cardWpx, cardHpx, p.Rotation, 0x66FFFFFFu);
            SpreadDraw.OrderNumber(dl, center, p.Order);
        }
    }

    // ── My Readings tab ───────────────────────────────────────────────────────

    private void DrawMyReadingsTab()
    {
        if (!this.api.IsLinked)
        {
            this.DrawLinkLost();
            return;
        }

        _ = this.myReadings.EnsureLoadedAsync();

        using (ImRaii.Disabled(this.myReadings.Loading))
        {
            if (Ui.Button("Refresh"))
                _ = this.myReadings.RefreshAsync();
        }

        ImGui.SameLine();
        ImGui.SetNextItemWidth(-1);
        ImGui.InputTextWithHint("##filter", "Filter by title, deck, or ID…", ref this.myReadingsFilter, 100);

        if (this.myReadings.Loading)
        {
            ImGui.TextUnformatted("Loading…");
            return;
        }

        if (this.myReadings.Error is { } error)
        {
            Ui.Wrapped(Ui.ErrorColor, error);
            return;
        }

        var q = this.myReadingsFilter.Trim();
        var rows = this.myReadings.Items.Where(r => ReadingFormat.Matches(r, this.DeckName(r), q)).ToList();
        if (rows.Count == 0)
        {
            ImGui.TextDisabled(q.Length > 0 ? "No readings match your filter." : "No saved readings yet.");
            return;
        }

        using var table = ImRaii.Table("##myreadings", 4,
            ImGuiTableFlags.RowBg | ImGuiTableFlags.Borders | ImGuiTableFlags.Resizable | ImGuiTableFlags.SizingStretchProp);
        if (!table)
            return;

        ImGui.TableSetupColumn("Title");
        ImGui.TableSetupColumn("Reading ID", ImGuiTableColumnFlags.WidthFixed, 110 * ImGuiHelpers.GlobalScale);
        ImGui.TableSetupColumn("Deck");
        ImGui.TableSetupColumn("Date", ImGuiTableColumnFlags.WidthFixed, 150 * ImGuiHelpers.GlobalScale);
        ImGui.TableHeadersRow();

        foreach (var r in rows)
        {
            ImGui.TableNextRow();
            ImGui.TableNextColumn();
            if (ImGui.Selectable($"{ReadingFormat.Title(r)}##row{r.ReadingId}", false, ImGuiSelectableFlags.SpanAllColumns))
                this.ShowReading(r.ReadingId);
            ImGui.TableNextColumn();
            ImGui.TextUnformatted(r.ReadingId);
            ImGui.TableNextColumn();
            ImGui.TextUnformatted(this.DeckName(r));
            ImGui.TableNextColumn();
            ImGui.TextUnformatted(ReadingFormat.Time(r.ReadingTime));
        }
    }

    private string DeckName(Reading r) => this.catalog.Current.DeckById(r.ReadingInfo?.DeckId)?.Name ?? "—";

    /// <summary>In place of the list, when the site has stopped taking this install's account link.</summary>
    private void DrawLinkLost()
    {
        if (this.linkService.Status is { Length: > 0 } status)
            Ui.Wrapped(Ui.WarnColor, status);
        ImGui.Spacing();
        using (ImRaii.Disabled(this.linkService.IsBusy))
        {
            if (Ui.PrimaryButton("Connect to TarotGen.io"))
                this.linkService.StartLink();
        }

        if (this.linkService.IsBusy)
        {
            ImGui.SameLine();
            if (Ui.Button("Cancel"))
                this.linkService.Cancel();
        }
    }

    // ── Account tab ───────────────────────────────────────────────────────────

    private void DrawSettingsTab()
    {
        // ── Defaults ────────────────────────────────────────────────────────
        var defaultsOpen = Ui.CollapsingSection(FontAwesomeIcon.Bookmark, "Defaults");
        ImGui.SameLine();
        Ui.HelpMarker(
            "The deck, spread, and card count a New Reading starts on. Your picks on the "
            + "New Reading tab are temporary and never overwrite these.");
        if (defaultsOpen)
        {
            using (Ui.Body())
                this.DrawDefaultsSection();
        }

        // ── Connection ──────────────────────────────────────────────────────
        if (Ui.CollapsingSection(FontAwesomeIcon.Plug, "Connection"))
        {
            using (Ui.Body())
                this.DrawConnectionSection();
        }

        // ── Links (never collapsed) ────────────────────────────
        DrawLinksSection();
    }

    private void DrawDefaultsSection()
    {
        if (this.catalog.Loading)
        {
            Ui.Help("Loading decks and spreads…");
            return;
        }

        if (this.catalog.Error is { } error)
        {
            Ui.Wrapped(Ui.ErrorColor, error);
            return;
        }

        Ui.Label("Default deck");
        this.DrawDefaultDeckCombo();
        Ui.Label("Default spread");
        this.DrawDefaultSpreadCombo();
        Ui.Label("Default cards on free draw");
        ImGui.SetNextItemWidth(200 * ImGuiHelpers.GlobalScale);
        // Clamped, as a number typed in with Ctrl+click may otherwise be any.
        ImGui.SliderInt("##defcards", ref this.defaultFreeDrawCount, 1, 78, "%d", ImGuiSliderFlags.AlwaysClamp);
        if (ImGui.IsItemDeactivatedAfterEdit())
            this.SaveDefaults();

        // Defaults already save on change; this button + confirmation is purely for
        // peace of mind, so it can never be "unsaved".
        ImGui.Spacing();
        if (Ui.Button("Save defaults"))
            this.SaveDefaults();
        if ((DateTime.UtcNow - this.defaultsSavedAt).TotalSeconds < 2.5)
        {
            ImGui.SameLine();
            Ui.Icon(FontAwesomeIcon.Check, Ui.SuccessColor);
            ImGui.SameLine(0, ImGui.GetStyle().ItemInnerSpacing.X);
            ImGui.TextColored(Ui.SuccessColor, "Saved");
        }
    }

    private void SaveDefaults()
    {
        this.config.FreeDrawCount = this.defaultFreeDrawCount;
        this.saveConfig();
        this.defaultsSavedAt = DateTime.UtcNow;
    }

    private void DrawDefaultDeckCombo()
    {
        var current = this.catalog.Current.DeckById(this.config.DefaultDeckId);
        ImGui.SetNextItemWidth(-1);
        using var combo = ImRaii.Combo("##defaultdeck", current?.Name ?? "Select a deck…");
        if (!combo)
            return;

        var first = true;
        foreach (var group in this.catalog.Current.DeckGroups)
        {
            if (!first)
                ImGui.Separator();
            first = false;

            ImGui.TextDisabled(group.Header);
            foreach (var d in group.Decks)
            {
                var extra = d.AdditionalCards > 0 ? $"  (+{d.AdditionalCards})" : string.Empty;
                var artist = string.IsNullOrWhiteSpace(d.Artist) ? string.Empty : $"   ·  {d.Artist}";
                if (ImGui.Selectable($"{d.Name}{artist}{extra}##ddeck{d.DeckId}", d.DeckId == this.config.DefaultDeckId))
                {
                    this.config.DefaultDeckId = d.DeckId;
                    this.saveConfig();
                    this.defaultsSavedAt = DateTime.UtcNow;
                }
            }
        }
    }

    private void DrawDefaultSpreadCombo()
    {
        var current = this.catalog.Current.SpreadById(this.config.DefaultSpreadId);
        ImGui.SetNextItemWidth(-1);
        using var combo = ImRaii.Combo("##defaultspread", current?.Name ?? "Free draw");
        if (!combo)
            return;

        if (ImGui.Selectable("Free draw", this.config.DefaultSpreadId == null))
            this.SaveDefaultSpread(null);

        this.DrawSpreadItems("dspread", s => s.SpreadId == this.config.DefaultSpreadId, s => this.SaveDefaultSpread(s.SpreadId));
    }

    private void SaveDefaultSpread(int? spreadId)
    {
        this.config.DefaultSpreadId = spreadId;
        this.saveConfig();
        this.defaultsSavedAt = DateTime.UtcNow;
    }

    private void DrawConnectionSection()
    {
        if (this.api.IsLinked)
        {
            ImGui.TextColored(Ui.SuccessColor, $"Linked as {this.api.LinkedName}");
            Ui.Help("Your readings are locked as they're drawn, and listed on My Readings.");

            ImGui.Spacing();
            using (ImRaii.Disabled(this.linkService.IsBusy))
            {
                if (Ui.Button("Disconnect"))
                    this.linkService.Unlink();
            }
        }
        else
        {
            ImGui.TextWrapped(
                "Link your TarotGen.io account to give readings a title or a password, have them "
                + "locked as they're drawn, and list them on My Readings. Drawing and viewing "
                + "readings works without an account.");
            Ui.Help(this.api.HasDrawKey
                ? "This install has a draw key, so it draws without an account."
                : "Without an account, drawing needs a draw key: the New Reading tab gets one.");
            ImGui.Spacing();
            using (ImRaii.Disabled(this.linkService.IsBusy))
            {
                if (Ui.PrimaryButton("Connect to TarotGen.io", new Vector2(-1, 34 * ImGuiHelpers.GlobalScale)))
                    this.linkService.StartLink();
            }
        }

        if (this.linkService.IsBusy)
        {
            if (Ui.Button("Cancel"))
                this.linkService.Cancel();
        }

        // Only show the transient link status (progress / errors). Its terminal
        // success message ("Linked as X") duplicates the label above, so suppress
        // the status once we're settled into a linked state.
        if (!string.IsNullOrEmpty(this.linkService.Status) && (this.linkService.IsBusy || !this.api.IsLinked))
        {
            ImGui.Spacing();
            ImGui.TextWrapped(this.linkService.Status);
        }
    }

    private static void DrawLinksSection()
    {
        Ui.Section(FontAwesomeIcon.Link, "Links");

        // Two aligned rows: label + a small colored link button.
        using (var t = ImRaii.Table("##links", 2, ImGuiTableFlags.SizingFixedFit))
        {
            if (t)
            {
                ImGui.TableSetupColumn("l", ImGuiTableColumnFlags.WidthFixed, 92 * ImGuiHelpers.GlobalScale);

                ImGui.TableNextColumn();
                ImGui.AlignTextToFramePadding();
                Ui.Help("Tarot API");
                ImGui.TableNextColumn();
                if (Ui.ColorButton(
                        "TarotGen.io",
                        new Vector4(0.20f, 0.47f, 0.58f, 1f),
                        new Vector4(0.30f, 0.62f, 0.74f, 1f),
                        new Vector4(0.16f, 0.40f, 0.50f, 1f)))
                {
                    Util.OpenLink(Configuration.SiteUrl);
                }

                ImGui.TableNextColumn();
                ImGui.AlignTextToFramePadding();
                Ui.Help("Designed by");
                ImGui.TableNextColumn();
                if (Ui.ColorButton(
                        "MathDad",
                        new Vector4(0.72f, 0.18f, 0.20f, 1f),
                        new Vector4(0.86f, 0.26f, 0.28f, 1f),
                        new Vector4(0.60f, 0.14f, 0.16f, 1f)))
                {
                    Util.OpenLink("https://mathdad.me");
                }
            }
        }

        ImGui.Spacing();
        Ui.Help($"TarotGen plugin  v{PluginVersion}");
    }

    public void Dispose()
    {
    }
}
