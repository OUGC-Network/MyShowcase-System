<?php

/**
 * MyShowcase Plugin for MyBB - Main Plugin
 * Copyright 2012 CommunityPlugins.com, All Rights Reserved
 *
 * Website: https://github.com/Sama34/MyShowcase-System
 * Version 2.5.2
 * License: Creative Commons Attribution-NonCommerical ShareAlike 3.0
 * http://creativecommons.org/licenses/by-nc-sa/3.0/legalcode
 * File: \inc\plugins\myshowcase\src\Util\BuildShowcase.php
 *
 */

declare(strict_types=1);

namespace MyShowcase\Util;

use MyShowcase\Showcase;

readonly class BuildShowcase
{
    public function getShowcase(?int $showcaseId = null, ?string $routeIdentifier = null): Showcase
    {
        global $db, $mybb, $cache, $lang;

        return new Showcase($db, $mybb, $cache, $lang, $showcaseId, $routeIdentifier);
    }
}