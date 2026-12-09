<?php

namespace App\Support;

use Illuminate\Support\Str;

final class CorrelationContext
{
    private static ?string $id = null;

    public static function current(): ?string
    {
        return self::$id;
    }

    public static function getOrCreate(): string
    {
        return self::$id ??= (string) Str::uuid();
    }

    public static function set(?string $id): void
    {
        self::$id = $id;
    }

    public static function clear(): void
    {
        self::$id = null;
    }
}
