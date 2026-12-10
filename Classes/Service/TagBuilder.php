<?php

declare(strict_types=1);

/*
 * This file is part of the "Pulse Analytics" extension for TYPO3 CMS.
 *
 * It is free software; you can redistribute it and/or modify it under the terms
 * of the GNU General Public License, either version 2 of the License, or any
 * later version.
 */

namespace Ciphera\PulseAnalytics\Service;

/**
 * Decides what the Pulse tag says.
 *
 * Pure logic: no TYPO3 services, no request, no container. Everything comes in
 * as arguments and plain arrays come out, so the part that decides what the tag
 * says is testable without booting TYPO3, and reads side by side with the same
 * decisions in the Drupal, Joomla, Astro, Framer and Docusaurus integrations.
 *
 * The URLs and the domain grammar are copied from those rather than re-derived. Two Pulse install
 * surfaces disagreeing about what the tag looks like is a drift bug waiting to
 * happen.
 */
final class TagBuilder
{
    public const SCRIPT_URL = 'https://js.ciphera.net/script.js';

    /**
     * A registrable hostname.
     *
     * Labels of letters, digits and hyphens, at least one dot, a letter-only
     * TLD. Deliberately strict — the value lands inside an HTML attribute, and
     * this shape cannot carry a quote, a space or a bracket.
     * `GeneralUtility::implodeAttributes()` runs every value through
     * htmlspecialchars(), so this is the second of two guards rather than the
     * only one; it is kept because a domain that cannot be a hostname is a typo,
     * and a typo is an install that reports nothing and looks fine.
     */
    public const DOMAIN_PATTERN = '/^(?=.{1,253}$)(?!-)[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*\.[a-z]{2,63}$/';

    /**
     * The host of a self-hosted Pulse server: dot-separated labels of letters,
     * digits and hyphens.
     *
     * Looser than DOMAIN_PATTERN on purpose: a server may sit on an internal
     * name or an IPv4 address, and it does not have to be a site registered in
     * Pulse. It still cannot carry a quote, a space, a bracket or a slash.
     */
    public const SERVER_HOST_PATTERN = '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/';

    /**
     * The same rule as normalizeServer(), as an HTML `pattern` attribute for
     * the settings field (Configuration\ServerField), so the browser refuses a
     * wrong address before the form is sent. Written for the `v` flag browsers
     * compile `pattern` with: the hyphen inside a class is escaped. The
     * browser cannot check the port's range or the host's length, and
     * normalizeServer() still decides when the tag is built.
     */
    public const SERVER_INPUT_PATTERN = '[Hh][Tt][Tt][Pp][Ss]://[A-Za-z0-9]([A-Za-z0-9\-]{0,61}[A-Za-z0-9])?(\.[A-Za-z0-9]([A-Za-z0-9\-]{0,61}[A-Za-z0-9])?)*(:[0-9]{1,5})?/?';

    /**
     * Options for every asset this extension registers.
     *
     * `priority => true` is what puts the tag in <head> rather than before
     * </body>: PageRenderer calls renderJavaScript(true) for the head pass and
     * renderJavaScript(false) for the footer, and AssetCollector splits on this
     * flag.
     */
    public const ASSET_OPTIONS = ['priority' => true];

    /**
     * Lower-case a domain and strip a scheme, path, port and trailing dot.
     *
     * Keeps "www." — the Pulse site may be registered either way and the site
     * owner can edit it.
     */
    public static function normalizeDomain(string $input): string
    {
        $value = mb_strtolower(trim($input));
        $value = (string)preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $value);
        $value = (string)preg_replace('#[/?\#].*$#', '', $value);
        $value = (string)preg_replace('/:.*$/', '', $value);

        return rtrim($value, '.');
    }

    public static function isValidDomain(string $domain): bool
    {
        return (bool)preg_match(self::DOMAIN_PATTERN, $domain);
    }

    /**
     * Normalise the address of a self-hosted Pulse server (Community Edition).
     *
     * Accepts an https origin only: the scheme, a host and an optional port.
     * One trailing slash is dropped, and the scheme and host are lower-cased,
     * since both are case-insensitive. Anything else (http, a user name, a
     * path, a query, a fragment, a port outside 1 to 65535) is refused.
     *
     * @return string|null '' when the setting is empty (Pulse Cloud), the
     *                     origin when it is valid, null when it is not
     */
    public static function normalizeServer(string $input): ?string
    {
        $value = trim($input);

        if ($value === '') {
            return '';
        }

        if (str_ends_with($value, '/')) {
            $value = substr($value, 0, -1);
        }

        if (!preg_match('#^https://([^/?\#@:\s]+)(?::([0-9]{1,5}))?$#i', $value, $matches)) {
            return null;
        }

        $host = strtolower($matches[1]);

        if (strlen($host) > 253 || !preg_match(self::SERVER_HOST_PATTERN, $host)) {
            return null;
        }

        $origin = 'https://' . $host;

        if (isset($matches[2]) && $matches[2] !== '') {
            $port = (int)$matches[2];

            if ($port < 1 || $port > 65535) {
                return null;
            }

            $origin .= ':' . $port;
        }

        return $origin;
    }

    /**
     * The URL of the tracker script, for a server already through
     * normalizeServer() ('' for Pulse Cloud).
     */
    public static function scriptUrl(string $server = ''): string
    {
        return $server === '' ? self::SCRIPT_URL : $server . '/script.js';
    }

    /**
     * Attributes for the core tracker tag.
     *
     * 🔴 `defer` is the STRING 'defer', not a boolean, and TYPO3 is the only
     * surface in this family where that is true. `GeneralUtility::implodeAttributes()`
     * has no bare-attribute path at all — every attribute is emitted as
     * `name="value"` — so `true` would be cast to `"1"` and render `defer="1"`.
     * Valid HTML, since any value makes a boolean attribute true, but not the
     * tag the Pulse docs show.
     *
     * ⚠️ The same function DROPS any attribute whose value casts to an empty
     * string, because it is called with `$keepBlankAttributes = false`. That is
     * why an absent domain is handled by not adding the key rather than by
     * adding an empty one — the two happen to coincide here, but relying on the
     * coincidence would break the moment someone passes `true` instead.
     *
     * Compare: Drupal and Joomla both emit a bare `defer` from a boolean, and
     * Docusaurus's HTML minifier rewrites a bare `defer` into `defer="defer"`.
     * Four surfaces, one intent, three different serialisers.
     *
     * `$server` is a self-hosted server already through normalizeServer(), or
     * '' for Pulse Cloud. When set, it is `data-api` and the custom API origin
     * is not used, because that server receives the events.
     *
     * @return array<string, string>
     */
    public static function trackerAttributes(string $domain = '', string $api = '', string $server = ''): array
    {
        $attributes = ['defer' => 'defer'];

        $domain = self::normalizeDomain($domain);

        if ($domain !== '' && self::isValidDomain($domain)) {
            $attributes['data-domain'] = $domain;
        }

        $api = $server !== '' ? $server : rtrim(trim($api), '/');

        if ($api !== '') {
            $attributes['data-api'] = $api;
        }

        return $attributes;
    }
}
