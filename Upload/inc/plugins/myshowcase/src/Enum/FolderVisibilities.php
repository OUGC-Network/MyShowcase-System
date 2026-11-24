<?php

declare(strict_types=1);

namespace MyShowcase\Enum;

enum FolderVisibilities
{
    public const Public = 0;

    public const Members = 1;

    public const Private = 2;

    public static function isValid(int $visibility): bool
    {
        return $visibility >= self::Public && $visibility <= self::Private;
    }
}