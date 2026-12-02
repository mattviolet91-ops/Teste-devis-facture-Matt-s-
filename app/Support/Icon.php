<?php

namespace App\Support;

/** Icônes de l'application (Phosphor, licence MIT) : contenu SVG par nom. */
final class Icon
{
    /** @var array<string, string>|null */
    private static ?array $icons = null;

    /** Intérieur du SVG (viewBox 0 0 256 256), vide si l'icône n'existe pas. */
    public static function inner(string $name): string
    {
        return self::all()[$name] ?? '';
    }

    public static function exists(string $name): bool
    {
        return isset(self::all()[$name]);
    }

    /** @return array<string, string> */
    public static function all(): array
    {
        return self::$icons ??= require resource_path('icons/phosphor.php');
    }
}
