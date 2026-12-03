# Plan: moving onto the component kit, and off Bulma

Written 2026-12-01 against shared-components-vue v0.16.1, from TarotGen.io's code. The kit's own plan, and the order every app moves in, is shared-components-vue's `PLAN.md`; this file covers only what is TarotGen.io's. It closes the Layout departure in AGENTS.md (§13), where Bulma's helpers "go when the app adopts the component kit".

**Status:** not started. It waits for the change now uncommitted (180 entries) to ship: beside the American English sweep it renames `artefact` to `artifact` in the API, a breaking change with its migration (`20261201000000_artifact_report_reason.php`), and the standards keep a kit move apart from any backend change (components.md).

## What TarotGen.io gains

- **Bulma and its copies leave.** Bulma is already a modular build (`assets/bulma.scss`, only the modules in use), so the page weight falls less than the Gallery's: the built stylesheet is 258 KB with the app's own. What goes is the work of keeping it: `tokens.css` points 44 of Bulma's variables at the `--myst-*` palette, `bulma-helpers.css` copies 41 of its helpers with `!important`, and `contrast.spec.ts` compiles `bulma.scss` on every run to measure the colors.
- **About 15 wrappers go.** BaseModal, ConfirmDialog, BaseSelect, DeckComboBox, SpreadComboBox, NumberField, SegmentedControl, ToggleSwitch, Tooltip, ToastContainer, TagInput, IconButton, LoadingOverlay, PageHeader and TurnstileWidget, with the admin's SortableTh, AdminListPage, AdminSearchField and ChangelogDialog.
- **Three things that fall short of the standards are fixed on the way.** The favorite star no key reaches (AUDIT.md §6.1) becomes KitIconButton's `pressed`; ReadingView's copy that says it copied when it didn't takes `copyText()`'s answer; and the passkeys' rename through `window.prompt` becomes the kit's dialog, with `usePasskeys.ts`'s 244 lines and their own base64url conversion replaced by `usePasskeys()`.
- **The editor reaches the standard's package.** MarkdownEditor turns Markdown into HTML with `marked` on the way in and back with `turndown` on the way out; KitMarkdownEditor stores Markdown through TipTap's own package, as `standards/packages.md` asks, and `turndown` goes.
- `useUnsavedChanges` becomes `useLeaveGuard()`, and the eight sortable admin tables KitDataTable, its readings paged by the server (`total`), which AGENTS.md records as a departure, as the kit's plan says.

## Bulma: what it does today, and what takes its place

Measured from the templates and scripts (128 files, specs left out):

| What TarotGen.io uses Bulma for | Classes, files | After |
| --- | --- | --- |
| Buttons, fields, notifications, tags | 15 classes in 54 files (`button` 43, `field` 32, `label` 30, `input` 27, `is-loading` 27, `control` 20, `help` 20, `notification` 20, `buttons` 15, `has-icons-left` 12, …) | The kit's components |
| A grid and the page's frame | 24 in 44 (`columns` and `column` 29, `section` and `container` 26, `is-centered` 23, `is-fullwidth` 17, sizes such as `is-10-desktop` and `is-11-tablet`, `level`, `box`) | TarotGen.io's layout stylesheet, with the breakpoints its column sizes use |
| Type | 17 in 43 (`has-text-grey` 31, `is-size-7` 21, `content` 10, `has-text-centered` 10, the state colors that `tokens.css` already points at `--myst-*-text`) | Its type helpers; `content`, which draws rendered Markdown, becomes a prose class of its own |
| Spacing and flex | 26 in about 40 (`mt-4` 16, `mb-4` 14, `mb-3` 13, `is-flex`, …) | Its space and flex helpers |
| Tables | 4 in 12 (`table`, `is-hoverable`, `is-striped`, `table-container`) | KitDataTable for the eight sortable lists; a table class of its own for the rest |

`bulma-helpers.css` goes with the helpers; the 44 `--bulma-*` lines in `tokens.css` go with Bulma; and the four files that read Bulma's variables read `--myst-*` directly.

**The layout stylesheet** (`layout.css`) is the standards' other choice beside Tailwind: one stylesheet of object and helper classes (css.md, With object classes), on the `--myst-*` tokens, holding what the templates use and no more. AGENTS.md's §13 departure then becomes the line that says TarotGen.io lays out with object classes.

**Each template changes once.** A screen moves to the kit's components and from Bulma's layout classes to `layout.css` in the same step; Bulma comes out when nothing names it, and ESLint refuses `bulma` from then on (packages.md).

## Colors

TarotGen.io has one scheme, dark, and a darker palette for print. `kit-theme.css`, unlayered on `:root`:

| Kit token | TarotGen.io's |
| --- | --- |
| `surface`, `surface-raised`, `surface-sunken` | `--myst-bg`, `--myst-surface-2`, `--myst-surface` |
| `text`, `text-muted` | `--myst-text`, `--myst-text-muted` |
| `accent`, `on-accent` | **new** `--myst-aqua-light` (`#6bccc2`), `--myst-on-aqua` |
| `focus-ring` | `--myst-focus-ring` (the gold) |
| `danger`, `on-danger` | `--myst-danger-text`, `--myst-bg` |
| `success`, `warning`, `info` | `--myst-success-text`, `--myst-warning-text`, `--myst-info-text` |
| `control-border` | `--myst-control-border`, moved to `#6e6e79` |
| `hairline` | `--myst-border` |

Measured with the kit's `pairRatio()`, against the page's gradient at its lightest (the background with 5% of white over it), this passes all 81 of the kit's pairs. As TarotGen.io's colors stand today, 15 fail:

- **The aqua over the kit's tints.** The aqua reads 7:1 on the panels, but the kit's alerts lay a 6% tint under it and its quiet buttons a 6% hover, and there it falls to 5.7 to 6.8:1. The brighter `--myst-aqua-bright` still misses by a little (6.5:1). Moved 15% toward the text, it passes everywhere, with the dark ink on it at 8.9:1, and that is the kit's accent (decided 2026-12-01). The new token holds it, with a value for print beside the rest, and joins a pair in `contrast.spec.ts`, which fails a `--myst-*` token in none. It stays the one pop of color, a shade lighter.
- **The control border inside an alert.** `#676773` reaches 3:1 on the panels but 2.7:1 over an alert's tint. Moved 5% toward the text, to `#6e6e79`, it passes; the app's own field edges take the same value, so one edge shows.

What changes on screen: a danger button is the light pink TarotGen.io already writes danger in (`#e99fad`) with dark ink, where today it is filled `#d95a72` with black ink. And the gold "link" buttons (`is-link`) have no kit variant: a secondary action becomes the kit's secondary button, on the raised surface with an edge, and the gold stays the focus ring's, the headings' and the links'.

`contrast.spec.ts` builds the colors from `tokens.css` alone once Bulma is gone, rather than compiling `bulma.scss`, and runs the kit's `TOKEN_PAIRS` beside its own 200 pairs, in the screen's colors and in print's.

## Shapes, type and stacking

- The kit's `--kit-radius-md` is 0.5rem, the 8 px most of TarotGen.io's components write; `--kit-radius-sm` takes Bulma's small radius (0.4rem) as a `--myst-*` token. The radii the app's own components write by hand (8, 10 and 16 px) move onto tokens as those components are touched.
- `--kit-font-heading: var(--myst-heading-font)` (Crucial); the body stays the system stack the kit's matches.
- TarotGen.io's overlays sit at z-index 10,600 to 11,000; the kit's at 30 to 70. Until the last of its own modals goes, `--kit-layer-*` sits above them.
- `body { padding-right: 0 !important }`, which takes away the padding Reka's scroll lock adds, stays.

## The cascade

- `bulma.scss` loads its modules into `@layer base` (`meta.load-css()` inside `@layer base { }`), after `layers.css` declares `@layer base, kit;`. Bulma's button and link resets, its minireset and its generic rules then sit under the kit, and the app's own rules, which are unlayered, still beat Bulma, so nothing changes until a screen moves. The `--bulma-*` variables its theme writes also land in `base`, under `tokens.css`'s, which is what the app wants.
- The app's own element rules (`a` and `a:hover` in gold, `html`, `body`, `button.home-action`) move into `@layer base` too.
- `App.vue` already hands the page's nonce to Reka's `ConfigProvider`.

## The editor and its packages

KitMarkdownEditor brings TipTap 3.35.1, pinned, and `@tiptap/markdown`, which takes `marked` ^17. TarotGen.io has TipTap 3.34 and `marked` 18, which `utils/markdown.ts` also uses, with DOMPurify, to draw a reading's Markdown. So in the step that moves the editor, the app's own `@tiptap/*` packages go (the kit's editor brings them), and `marked` moves to TipTap's range, so the app carries one copy, not two. `turndown` goes. The three places the editor is used are each checked to read and write a reading's text unchanged (the kit's round-trip specs hold the kit's side).

## What the kit's components don't do the same

- **The lightbox.** LightboxOverlay (557 lines, used once, by ReadingView) against KitLightbox:

  | What LightboxOverlay does | On KitLightbox |
  | --- | --- |
  | Shows a face-down card as the deck's back, named only by its number, so paging can't turn it over early; and the back itself first | The image list the page passes: the back's picture, with alt "Face-down card 3". No kit change |
  | Report a card's image | The `actions` slot. No kit change |
  | Arrow keys and swiping between cards | Its own. No kit change |
  | A reversed card drawn upside down, with a button to see it upright | **Needs the kit:** an image drawn turned (`turned` on KitLightboxImage). The page's own pressed button in the `actions` slot ("Show upright", its words unchanged as it turns on and off) passes the image again unturned, and the alt says "reversed" |
  | The master PNG while a deck's display WebP isn't made yet | **Needs the kit:** a `fallback` the image takes if its `src` fails to load |
  | Zoom from 1 to 4 times by pinching, a double tap at the point, the wheel and buttons | **Needs the kit:** today it shows an image at its own size ("Full size") and leaves a pinch to the browser, which zooms the whole page, the bar and its buttons with it, and leaves the reader to pinch it back |

  TarotGen.io is made for phones, so pinching into a card is a must (decided 2026-12-01), and it is no more TarotGen.io's than a swipe is: the Gallery is a gallery, and Kindred's photos and Fantasy Dossier's art are looked at on phones too. So the kit's lightbox learns it, rather than TarotGen.io keeping a viewer of its own: a pinch zooms the image itself, from its fitted size to four times, about the point between the fingers; one finger pans it while it is zoomed, and swipes to the next card only while it isn't; a double tap zooms in at the tap and back out; a laptop's trackpad pinch, which a browser sends as a wheel turned with Ctrl held, does the same; and it starts again at the fitted size on every new image. Full size stays as the way in by a button and by the keys, which WCAG 2.5.1 asks beside a pinch. It starts from LightboxOverlay's own pinch and pan, moved onto the pointer events KitLightbox already uses, and the kit's end-to-end run pinches with two touches in Chromium. The two changes above are optional fields on the image, so no other app sees a difference, and both are general: any viewer may hold a scan that came in upside down, or a picture whose smaller copy isn't made yet.

  What TarotGen.io gives up is the zoom-in and zoom-out buttons and the plain mouse wheel, which a phone doesn't have; Full size answers them on a desktop. Decided 2026-12-01: the kit learns the pinch, the double tap, `turned` and `fallback` in a release before this move, and the viewer moves onto KitLightbox.
- **The favorite in a combobox.** An option takes no focus of its own, so the kit's combobox holds no button inside one (the kit's AGENTS.md); the favorite star shows beside the chosen deck instead.
- **Dialog widths.** Twelve dialogs run from 26 to 60rem; the kit has four widths, each a token. Each dialog takes the nearest, and `--kit-width-dialog-*` can be set to TarotGen.io's own.

These stay TarotGen.io's: SpreadCanvasEditor, SpreadLayoutPreview, the StarField and AstrolabeMotif, CookieBanner, CardFrequencyPanel, the card list in DeckCardListEditor (its open-and-close-all on KitAccordion), and `print.css`.

## Tests

- **About 70 queries find a part the kit replaces by its class:** `.notification` 13, `.myst-combobox__*` 9, `.tag-input__*` 8, `.myst-segmented*` 7, `.page-header*` 6, `.tag` 5, `.is-danger` 5, `.myst-modal-overlay`, `.help` and `.lightbox-*` 3 each, `.toast-message` 2, and 14 `findComponent` calls on wrappers that go. Each moves to role and name before its component does, so the spec passes before and after.
- **The admin gets end-to-end tests with axe.** The smoke test already signs an admin in to find a reported card; the same sign-in walks the admin's 14 views with axe's AAA rules, and one flow each for a sortable list, the spread editor's form, a deck's card list and the changelog.

## Steps

1. Ship the uncommitted change.
2. Vue to 3.5.46 or later and Reka UI to 2.12.0, the kit's.
3. The class queries move to role and name; the admin end-to-end specs, green on today's screens.
4. `layers.css`, and `bulma.scss` into `@layer base`; install the kit from its release file; `--myst-aqua-light` and the control border's new value; `kit-theme.css` with its spec; `contrast.spec.ts` runs the kit's pairs; the kit's `style.css`; the toast, confirm and lightbox hosts. Nothing on screen changes yet.
5. `layout.css`, empty to start; it grows as screens move.
6. The shared pieces: dialogs and `confirm()`, toasts, alerts, the loading overlay and spinners, the page header, the tooltip, the skip link.
7. Screen by screen, the public pages first: buttons and fields onto the kit, layout and type onto `layout.css`; the selects and comboboxes, segments, switch, number fields, tag input, the date filters onto KitDateRangePicker, the favorite onto `pressed`, the copy onto `copyText()`, Turnstile in its six views, the passkeys and their rename.
8. The admin: the sortable lists onto KitDataTable, the changelog onto KitAccordion, Move up and Move down onto KitReorderList.
9. The editor, with its packages, in a step of its own.
10. Bulma comes out with its last class, with `bulma-helpers.css` and the `--bulma-*` lines; ESLint refuses `bulma`; AGENTS.md's Styling notes and §13 are rewritten.

## Decisions for the owner

None open. Decided 2026-12-01:

- **The kit's accent is `--myst-aqua-light`, `#6bccc2`**, the bright aqua moved 15% toward the text, rather than today's aqua with the kit's alert and hover pairs recorded as AA exceptions.
- **The pinch stays, in the kit.** The app is made for phones, so pinching into a card is a must. KitLightbox learns pinch zoom, a double tap, an image drawn turned and a fallback file, and LightboxOverlay moves onto it, giving up only its zoom buttons and plain mouse wheel.
