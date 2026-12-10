<?php

declare(strict_types=1);

/*
 * Parse this extension's ext_conf_template.txt the way TYPO3's Settings module
 * does, for verify.sh, and print the "server" field as the module would show it.
 *
 * It boots TYPO3 the way vendor/bin/typo3 does, then runs the same steps as
 * SettingsController::extensionConfigurationGetContentAction(): tokenize the
 * template, build the AST, run AstConstantCommentVisitor over it. That visitor
 * is what calls Configuration\ServerField for a `type=user[...]` field, so the
 * HTML printed here is the HTML the module puts in the form.
 *
 *   php scripts/config-form.php <typo3-app-dir>
 *
 * Prints one JSON object: {"type", "label", "description", "html"} of the field.
 */

use TYPO3\CMS\Core\Core\Bootstrap;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\EventDispatcher\NoopEventDispatcher;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Package\PackageManager;
use TYPO3\CMS\Core\TypoScript\AST\CommentAwareAstBuilder;
use TYPO3\CMS\Core\TypoScript\AST\Node\RootNode;
use TYPO3\CMS\Core\TypoScript\AST\Traverser\AstTraverser;
use TYPO3\CMS\Core\TypoScript\AST\Visitor\AstConstantCommentVisitor;
use TYPO3\CMS\Core\TypoScript\Tokenizer\LosslessTokenizer;

if ($argc !== 2) {
    fwrite(STDERR, "usage: config-form.php <typo3-app-dir>\n");
    exit(2);
}

$classLoader = require rtrim($argv[1], '/') . '/vendor/autoload.php';
SystemEnvironmentBuilder::run(1, SystemEnvironmentBuilder::REQUESTTYPE_CLI);
$container = Bootstrap::init($classLoader, true);

// The Settings module sets this before it parses a template, for the labels.
$GLOBALS['LANG'] = $container->get(LanguageServiceFactory::class)->create('en');

$package = $container->get(PackageManager::class)->getPackage('pulse_analytics');
$template = (string)file_get_contents($package->getPackagePath() . 'ext_conf_template.txt');

$ast = (new CommentAwareAstBuilder(new NoopEventDispatcher()))
    ->build((new LosslessTokenizer())->tokenize($template), new RootNode());
$visitor = new AstConstantCommentVisitor();
(new AstTraverser())->traverse($ast, [$visitor]);
$field = $visitor->getConstants()['server'] ?? null;

if ($field === null) {
    fwrite(STDERR, "REFUSING: ext_conf_template.txt has no 'server' field\n");
    exit(1);
}

echo json_encode([
    'type' => $field['type'] ?? null,
    'label' => trim((string)($field['label'] ?? '')),
    'description' => trim((string)($field['description'] ?? '')),
    'html' => $field['html'] ?? null,
], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
