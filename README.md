# Pulse Analytics for TYPO3

This extension adds privacy-first analytics to a TYPO3 site. Pulse Analytics
sets no cookies and never stores IP addresses, and the script it adds to your
pages is about 3 KB.

[Pulse Analytics](https://pulse.ciphera.net) is built by
[Ciphera](https://ciphera.net), a company in Belgium, and hosted in Switzerland.

## Requirements

The extension requires TYPO3 13.4 LTS or 14 LTS and PHP 8.2 or later. It adds
no database tables and depends on nothing beyond TYPO3 core. You need a Pulse
Analytics account with a site registered for the same domain; the free plan is
enough to start.

## Install

```bash
composer require ciphera/pulse-analytics
vendor/bin/typo3 extension:setup
```

That is the whole setup. The tracker uses each visitor's own hostname by
default, so single-site and multi-site installations both work without any
configuration.

To pin a domain explicitly, go to **Admin Tools → Settings → Configure
Extensions → pulse_analytics**.

## Settings

| Setting | Default | What it does |
|---|---|---|
| Domain | empty | The domain this site is registered under in Pulse. **Leave empty on a multi-site installation** (see below). |
| Custom API origin | empty | Route events through your own proxy origin. Enter the origin only, without a path. |
| Self-hosted server | empty | Leave this empty to use Pulse Cloud. If you run Pulse Community Edition, enter your server's address, such as `https://analytics.example.com`. |

**Leave Domain empty if this TYPO3 serves more than one site.** Extension
configuration is installation-wide, so a pinned domain would label every site's
traffic as that one domain. Empty means the tracker reads the browser's own
hostname, which is the correct answer for every site independently.

## Pulse Community Edition

Pulse Community Edition is the version of Pulse you run on your own server. To
send this site's visits there, enter the server's address in **Self-hosted
server**, for example `https://analytics.example.com`. The tag then loads the
script from your server and sends the events back to it:

```html
<script defer="defer" data-domain="example.com" data-api="https://analytics.example.com" src="https://analytics.example.com/script.js"></script>
```

Leave the setting empty to use Pulse Cloud. The tag is then exactly what it was
before this setting existed.

The address must start with `https://` and may end in a port. TYPO3 runs no
check of its own when extension configuration is saved, so the field itself
refuses a path, a query or anything else after the host name: your browser
shows the reason and does not save the form. With a server set, the extension
ignores the custom API origin, because your server receives the events. If the
stored setting holds an address the field would refuse (written straight into
`settings.php`, for example), the extension adds no tag at all, so the visits
never go to Pulse Cloud instead. A Content-Security-Policy needs your server's
address in `script-src` and `connect-src`. Flush the cache after changing it,
as for the domain below.

## Four things worth knowing

**It runs on the front end only, never in the TYPO3 backend.** The backend uses
the same `PageRenderer` and the same `AssetRenderer` as the front end, so
keeping the extension out of the backend takes an explicit `ApplicationType`
guard. A test fails if that guard is removed.

**What lands in your pages is the literal tag:**

```html
<script defer="defer" data-domain="example.com" src="https://js.ciphera.net/script.js"></script>
```

The tag has no inline JavaScript, so a strict Content-Security-Policy does not
need a nonce or `unsafe-inline` for this extension. It needs only
`script-src https://js.ciphera.net` and
`connect-src https://pulse-api.ciphera.net`.

**The script URL carries no cache-busting query.** TYPO3 leaves a
fully-qualified external URL alone, and an assertion keeps it that way:
appending a per-installation query to a third-party CDN URL would make every
TYPO3 site request a distinct URL from ours.

**The site's settings in Pulse decide what the script records.** Scroll depth, outbound links, file downloads, and clicks, copies and form submits are each switched on or off in your site's settings in Pulse (Settings → General). The tag stays the same, so there is nothing to change here.

## Changing settings needs a cache flush

The tag is part of the rendered page, so pages already in the page cache keep
the old one. Flush the frontend cache after changing the domain:

```bash
vendor/bin/typo3 cache:flush
```

TYPO3 has no per-setting cache tag for extension configuration, so this is
manual. A stale tag still reports data, just under the previous domain, and that
is easy to overlook, so it is worth flushing the cache deliberately.

## A mistyped domain is dropped, never injected

If the Domain setting holds something that cannot be a hostname, the extension
omits `data-domain` and lets the tracker auto-detect, rather than injecting
rubbish into your pages. A working install one attribute short beats a broken
one.

## What Pulse Analytics measures

Pulse Analytics measures pageviews, referrers, countries, devices, time on page
and scroll depth, plus goals, funnels and campaigns.
It sets no cookies and never stores IP addresses. Visitors whose browser sends
Do Not Track or Global Privacy Control are not counted, so if you test in Brave
or Firefox and see nothing, the tracker is behaving correctly. Safari is the
easiest browser to verify an install in.

## Licence

The extension is licensed **GPL-2.0-or-later**, which TYPO3's licensing requires.

Every other public Pulse integration (Astro, Docusaurus, Framer, Google Tag
Manager) is Apache-2.0. This extension is not, because TYPO3's licensing
position is that TYPO3 and installed extensions "form a single combined
program", so "your extensions fall under the GNU General Public License, version
2 or later"; the `composer.json` reference adds that the `license` key "has to be
GPL-2.0-only or GPL-2.0-or-later". Apache-2.0 is compatible with GPLv3 but not
GPLv2, so it cannot satisfy that. The Drupal and Joomla integrations are GPL for
the same kind of reason. The divergence is deliberate and unavoidable.

TYPO3 is a registered trademark of the TYPO3 Association. This is an independent
extension and is not affiliated with or endorsed by the TYPO3 project or the
TYPO3 Association.
