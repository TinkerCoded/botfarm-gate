**Note from the author:** This is a new project based on my own personal experiences. After seeing how crazy the problem really is, I figured my tested solution to stop the signal poisoning might be useful for others. Work in progress. Ideas for features and integrations welcome. Thanks, T.

# BotFarm Gate

A WordPress plugin that stops bot-farm traffic from poisoning your engagement signals, ad quality and analytics.

Built from what a sports news publisher learned the hard way: rented bot farms hit sites every day with fixed screen sizes, rotating residential IPs and plausible user agents. They don't just inflate stats. They load ads billed as invalid traffic and leave as bounces without ever behaving like readers, which feeds the engagement signals search and discovery surfaces use to judge your site. Blocking them at the edge misses most of them (the IPs rotate), and cleaning your analytics after the fact is too late (the ads and signals already fired).

BotFarm Gate catches them **inside the page, before anything else runs**, and at your analytics proxy for farms that never load pages at all.

Not a set-and-forget security plugin. It's for site owners who read their own analytics.

## What it does

- **In-page detector.** Printed first in `<head>`. When a visitor matches an active rule, the page is blanked and loading stops before ads, analytics or Web Vitals start. Real visitors never see it.
- **Beacon gate.** Some farms skip the page entirely and post analytics beacons straight to your tracking endpoint. The gate drops those before they reach your analytics. Works with [Tinker Stats for Rybbit](https://wordpress.org/plugins/tinker-stats-for-rybbit/) 1.6.0+ or any first-party analytics proxy whose beacon is JSON and includes the screen size.
- **Cloudflare IP list (optional).** For farms that reuse IPs, matching IPs are added to a Cloudflare IP List so a WAF rule blocks them at the edge next time. Pruned weekly. Off until you enter your own token.
- **Diagnostics.** For finding a new farm's fingerprint: sample what unmatched visitors' browsers report for chosen screen sizes. Turns itself off after 24 hours.
- **Per-rule counters** in the admin and admin bar.

## Default rules

These rules were developed, run and refined throughout 2026 on a live production site serving over a million pageviews. They are the farms hitting that site as of December 2026. They are not site-specific: the same 800x600 fingerprint, for one, shows up in Rybbit's own codebase as a filter for another site.

| Rule | Matches | Ships as |
|---|---|---|
| `px1280` | 1280x1200 screen, any user agent | on, adds IPs to the Cloudflare list (if set up) |
| `px800` | 800x600 screen, any user agent | on |
| `px375-desktop` | 375x812 (iPhone) screen with a desktop Chrome user agent | on (page and beacon) |
| `px375-android` | 375x812 (iPhone) screen with an Android user agent | on |
| `px375-oldchrome` | 375x812 with Chrome/Chrome for iOS older than 100 | log |
| `px375-crios-ios18` | 375x812, Chrome for iOS 147–151 on iOS 18 | log |

Impossible combinations (no real reader has them) ship **on**. Version-pinned signatures ship as **log**: real readers grow into those versions, so check the counts on your own site before switching them on.

## Modes

- **on**: block (page blanked, or beacon dropped) and count.
- **log**: count only. Every new rule should start here.
- **off**: ignored.

## Rule updates

Rules ship with each release. Between releases, **Settings → BotFarm Gate → Rule Updates** can pull the current default set from this repository. Pulled rules are verified against an Ed25519 signature made with the maintainer's private key (never stored on GitHub); a file that fails the check is rejected, and so is a set older than the one you already have.

Updates, from a release or a pull, only ever **add or correct**:

- New rules arrive in **log** mode.
- Default rules you haven't edited get corrected conditions; your mode is kept.
- Default rules you edited are left alone, with an "Apply update" offer.
- Your own rules are never touched. Nothing is deleted or switched on.

## Install

1. Download `botfarm-gate-vX.Y.Z.zip` from the [latest release](https://github.com/TinkerCoded/botfarm-gate/releases/latest) (not GitHub's "Source code" zip), then **Plugins → Add New → Upload**.
2. **Settings → BotFarm Gate**. Defaults are active immediately.
3. If you use page caching (FastCGI, Cloudflare HTML caching, a caching plugin), purge it so cached pages carry the detector. Administrators are skipped by default, so if your cache stores pages for logged-in users, those cached copies won't carry the detector: keep logged-in users out of the cache (most caches do this already) or untick **Skip detection for administrators**.
4. Optional: Beacon Gate, Cloudflare and Diagnostics tabs.

Requires WordPress 6.3+, PHP 7.4+ with the sodium extension (bundled since 7.2).

After that, updates arrive in **Dashboard → Updates** like any other plugin, auto-updates included. Every release is signed over its version and the zip's SHA-256; an install refuses any update whose signature doesn't check out or that isn't newer than what's installed, so a hijacked GitHub account can't push code to your site or roll it back to an older release.

## Finding your own farm

The method behind the default rules:

1. In your analytics, break down today's sessions by **screen size**. A farm shows up as one size taking a share no real audience would: 800x600, 1280x1200, a single phone size far above its usual share.
2. Check that size against **browser + OS**. A phone screen reporting Windows, macOS or Linux is impossible for a real reader.
3. Check **Web Vitals**. Real page loads send them for a large share of sessions; a cohort that sends almost none is either closing pages instantly or not loading them.
4. Turn on **Diagnostics** for that screen size. Samples tell you what the browser reports. **No samples while the size keeps appearing in analytics** means the clients never load your pages: use a beacon-side rule and the Beacon Gate.
5. Add a rule in **log** mode. Watch the counts for a day. Switch to **on**.

## Cloudflare setup (optional)

1. In your Cloudflare account's **Lists**, create an IP list used only by BotFarm Gate.
2. Create an API token with **Account → Account Filter Lists → Edit**.
3. Add a WAF custom rule: `ip.src in $your_list_name` → **Block**.
4. Enter the token, account ID and list ID in the Cloudflare tab, then **Test connection**.

The report endpoint protects itself: one Cloudflare action per IP per rule per day, a per-IP rate limit, an hourly cap on list additions, and a report can only ever add the IP that sent it.

## For Tinker Stats for Rybbit users

Tinker Stats 1.6.0+ exposes `tinker_stats_track_allow`. BotFarm Gate's must-use drop-in hooks it, so beacon-only farms are dropped by the built-in proxy before Rybbit sees them. Enable it in the Beacon Gate tab.

## Kill switch

`define( 'BFG_DISABLE', true );` in `wp-config.php` bypasses detection, the beacon gate and Cloudflare without deactivating anything.

## Maintainer: signing a rules update

```bash
php bin/bfg-keygen.php ~/.bfg-rules-signing.key   # once; prints the public key for BFG_Updates::PUBKEY
php bin/sign-rules.php ~/.bfg-rules-signing.key   # after every edit to rules/default.json
```

Commit `rules/default.json` and `rules/default.json.sig` together.

## Maintainer: publishing a release

1. Bump the version in `botfarm-gate.php` (header and `BFG_VERSION`).
2. Build `botfarm-gate-vX.Y.Z.zip` with a top folder named `botfarm-gate`.
3. `php bin/sign-release.php ~/.bfg-rules-signing.key /path/to/botfarm-gate-vX.Y.Z.zip`
4. Create a GitHub release tagged `vX.Y.Z` and attach the zip, the `.vsig` and the `.sig` (the `.sig` serves installs on 1.0.4 and older). Release notes become the changelog shown in WordPress.

Installs check for new releases twice a day. An unsigned release is never offered.

## License

GPLv2 or later.
