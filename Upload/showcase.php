<?php
/**
 * MyShowcase Plugin for MyBB - Main Plugin
 * Copyright 2012 CommunityPlugins.com, All Rights Reserved
 *
 * Website: https://github.com/Sama34/MyShowcase-System
 * Version 2.5.2
 * License: Creative Commons Attribution-NonCommerical ShareAlike 3.0
 * http://creativecommons.org/licenses/by-nc-sa/3.0/legalcode
 * File: \inc\plugins\myshowcase.php
 *
 */

declare(strict_types=1);

use MyShowcase\Container;
use MyShowcase\Enum\UserPermissions;
use MyShowcase\Showcase;
use MyShowcase\Twig\ShowcaseTwigExtension;
use Symfony\Component\DependencyInjection\ContainerBuilder;

use function MyBB\registerTwigExtension;
use function MyShowcase\Plugin\Functions\hooksRun;

use const MyShowcase\DEBUG;
use const MyShowcase\ROOT;

/*
 * Only user edits required
*/

$forumDirectoryPath = ''; //no trailing slash

/*
 * Stop editing
*/

const IN_MYBB = true;

const IN_SHOWCASE = true;

const SHOWCASE_FILE_VERSION_CODE = 3000;

define('THIS_SCRIPT', substr($_SERVER['SCRIPT_NAME'], -mb_strpos(strrev($_SERVER['SCRIPT_NAME']), '/')));

$currentWorkingDirectoryPath = getcwd();

$change_dir = './';

if (!empty($forumDirectoryPath) && !chdir($forumDirectoryPath)) {
    if (is_dir($forumDirectoryPath)) {
        $change_dir = $forumDirectoryPath;
    } else {
        exit("{$forumDirectoryPath} is invalid!");
    }
}

//change working directory to allow board includes to work
$forumDirectoryPathTrailing = ($forumDirectoryPath === '' ? '' : $forumDirectoryPath . '/');

$templatelist = '';

$request_uri = $_SERVER['REQUEST_URI'] ?? '';

// The query string form names its route in route_identifier and route (decision D268): the route is read as the path the
// router will match, so the minimal-load routes are found in either form.
$routed_path = $request_uri;

if (isset($_GET['route_identifier'], $_GET['route']) && is_string($_GET['route_identifier']) && is_string($_GET['route'])) {
    $routed_path = '/' . $_GET['route_identifier'] . '/' . ltrim($_GET['route'], '/') . '?';
}

if (str_contains($routed_path, '/attachment/') ||
    str_contains($routed_path, '/thumbnail/') ||
    str_contains($routed_path, '/attachment?') ||
    str_contains($routed_path, '/files?') ||
    str_contains($routed_path, '/upload?')) {
    define('NO_ONLINE', 1);

    global $mybb, $lang, $db, $cache, $templates;

    $minimalLoad = true;

    require_once $change_dir . '/inc/init.php';

    $shutdown_queries = $shutdown_functions = [];

    header('Expires: Sat, 1 Jan 2000 01:00:00 GMT');
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s') . ' GMT');
    header('Cache-Control: no-cache, must-revalidate');
    header('Pragma: no-cache');

    require_once MYBB_ROOT . 'inc/class_session.php';

    $session = new session();

    $session->init();

    $mybb->session = &$session;

    if (!isset($mybb->settings['bblanguage'])) {
        $mybb->settings['bblanguage'] = 'english';
    }
    if (isset($mybb->user['language']) && $lang->language_exists($mybb->user['language'])) {
        $mybb->settings['bblanguage'] = $mybb->user['language'];
    }

    $lang->set_language($mybb->settings['bblanguage']);

    if (function_exists('mb_internal_encoding') && !empty($lang->settings['charset'])) {
        mb_internal_encoding($lang->settings['charset']);
    }

    $templateList = '';

    if ($templateList) {
        $templates->cache($db->escape_string($templateList));
    }

    if ($lang->settings['charset']) {
        $charset = $lang->settings['charset'];
    } else {
        $charset = 'UTF-8';
    }

    $lang->load('global');

    $lang->load('messages');

    // Decision D221: a minimal load does not run global.php, which sets the view's main namespace ('frontend'). Without it a
    // template rendered for a refusal (the no-permission page) fails with "Missing namespace in Locator" (a 503 for the
    // attachment and thumbnail routes of a group whose main view is refused). The same namespace as a full load is set here.
    $view = \MyBB\app(\MyBB\View\Runtime\Runtime::class);

    $view->setContext([
        'script' => basename($_SERVER['PHP_SELF']),
        'action' => $mybb->get_input('action'),
    ]);

    $view->setMainNamespace('frontend');

    registerTwigExtension(ShowcaseTwigExtension::class);

    $closed_bypass = ['refresh_captcha', 'validate_captcha'];
} else {
    $minimalLoad = false;

    require_once $change_dir . '/inc/init.php';

    // registerTwigExtension() resolves Twig\Environment immediately; the loader needs the same main namespace as a full
    // load (decision D221) before global.php runs.
    $view = \MyBB\app(\MyBB\View\Runtime\Runtime::class);

    $view->setContext([
        'script' => basename($_SERVER['PHP_SELF']),
        'action' => $mybb->get_input('action'),
    ]);

    $view->setMainNamespace('frontend');

    registerTwigExtension(ShowcaseTwigExtension::class);

    require_once $change_dir . '/global.php';
}

if (!function_exists('MyShowcase\Plugin\Functions\hooksRun')) {
    error('The MyShowcase System has not been installed yet.');
}

hooksRun('script_file_start');

//change directory back to current where a script is
chdir($currentWorkingDirectoryPath);

hooksRun('script_file_intermediate');

/** @var Showcase $showcase */
// Decision D146: the error sentences come from the plugin's error sentence function, which has no dependency: the handler
// below may run before the plugin's context exists.
require_once MYBB_ROOT . 'inc/plugins/myshowcase/Plugin/ErrorSentence.php';

try {
    $showcase = (new Container())->container->get('showcase');
} catch (Throwable $e) {
    error_log('MyShowcase: ' . get_class($e) . ': ' . $e->getMessage() . ' (' . $e->getFile() . ':' . $e->getLine() . ')');
    error(DEBUG ? $e->getMessage() : \MyShowcase\Plugin\ErrorSentence\errorSentence(null, $lang ?? null, 'myshowcase_error_unexpected', 'The request could not be completed. The cause has been written to the error log.'), '', '', 500);
}

if (!$showcase->data_table_exists || !$showcase->context->showcase->collection_id) {
    error('This showcase has not been installed or activated yet.');
}

if (!$showcase->context->current_user->hasPermission(UserPermissions::MainCanView)) {
    error_no_permission();
}

hooksRun('script_file_end');

try {
    $parameters = $showcase->context->routing->getMatch();

    $controller = $parameters['_controller'];

    unset($parameters['_controller'], $parameters['_route']);

    $controller($parameters);
} catch (Throwable $e) {
    // A request that no route matches is a page that does not exist. Any other failure is written to the error log with
    // its cause; the page never answers an empty message, which MyBB shows as "an unknown error" (decision D144).
    $context_language = isset($showcase) ? $showcase->context?->language : null;

    if ($e instanceof \Symfony\Component\Routing\Exception\ResourceNotFoundException) {
        error(\MyShowcase\Plugin\ErrorSentence\errorSentence($context_language, $lang ?? null, 'myshowcase_error_page_not_found', 'The page you asked for does not exist in this showcase.'), '', '', 404);
    }

    error_log(
        'MyShowcase: ' . get_class($e) . ': ' . $e->getMessage() . ' (' . $e->getFile() . ':' . $e->getLine() . ')'
    );

    error(DEBUG ? $e->getMessage() . "<pre>{$e->getTraceAsString()}</pre>" : \MyShowcase\Plugin\ErrorSentence\errorSentence($context_language, $lang ?? null, 'myshowcase_error_unexpected', 'The request could not be completed. The cause has been written to the error log.'), '', '', 500);
}

exit;