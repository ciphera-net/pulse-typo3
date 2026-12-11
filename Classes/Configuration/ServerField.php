<?php

declare(strict_types=1);

/*
 * This file is part of the "Pulse Analytics" extension for TYPO3 CMS.
 *
 * It is free software; you can redistribute it and/or modify it under the terms
 * of the GNU General Public License, either version 2 of the License, or any
 * later version.
 */

namespace Ciphera\PulseAnalytics\Configuration;

use Ciphera\PulseAnalytics\Service\TagBuilder;
use TYPO3\CMS\Core\Configuration\Exception\ExtensionConfigurationExtensionNotConfiguredException;
use TYPO3\CMS\Core\Configuration\Exception\ExtensionConfigurationPathDoesNotExistException;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Renders the "Self-hosted server" field in Settings, Extension Configuration.
 *
 * A `user` field in ext_conf_template.txt, because TYPO3 runs no server-side
 * check when that form is saved: the install tool's SettingsController writes
 * what it receives. So the field carries an HTML `pattern` and a `title`, and
 * the browser refuses an address that is not an https origin with this
 * extension's message before the form is sent. The form has no `novalidate`,
 * and its script saves on the `submit` event, which a browser fires only once
 * every field is valid. TagBuilder::normalizeServer() still decides when the
 * tag is built, so a value written past this field adds no tag.
 *
 * 🔴 TYPO3 hands a user function the template's DEFAULT as `fieldValue`, not
 * the stored value: AstConstantCommentVisitor calls it while parsing
 * ext_conf_template.txt, before the stored values are read. Rendering
 * `fieldValue` would show an empty field, and the next save would wipe the
 * setting. So the stored value is read here.
 */
final class ServerField
{
    public const MESSAGE = 'Enter an https address such as https://analytics.example.com. Only a port may follow the host name.';

    /**
     * @param array{fieldName?: string, fieldValue?: string} $params
     */
    public function render(array $params): string
    {
        $name = (string)($params['fieldName'] ?? 'server');

        return sprintf(
            '<input class="form-control" id="em-pulse_analytics-%1$s" type="text" name="%1$s" value="%2$s"'
            . ' pattern="%3$s" title="%4$s" inputmode="url" autocomplete="off" spellcheck="false">',
            htmlspecialchars($name, ENT_QUOTES),
            htmlspecialchars($this->storedValue($name), ENT_QUOTES),
            htmlspecialchars(TagBuilder::SERVER_INPUT_PATTERN, ENT_QUOTES),
            htmlspecialchars(self::MESSAGE, ENT_QUOTES),
        );
    }

    private function storedValue(string $name): string
    {
        try {
            return trim((string)GeneralUtility::makeInstance(ExtensionConfiguration::class)->get('pulse_analytics', $name));
        } catch (ExtensionConfigurationExtensionNotConfiguredException | ExtensionConfigurationPathDoesNotExistException) {
            // Installed but never saved: the field starts empty, which is Pulse Cloud.
            return '';
        }
    }
}
