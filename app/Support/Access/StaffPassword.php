<?php

namespace App\Support\Access;

final class StaffPassword
{
    public static function minimumLength(): int
    {
        // Both Forge sites run in production mode. Identify staging from deployment configuration.
        $isStaging = parse_url(config('app.url'), PHP_URL_HOST) === 'bananabackoffice-xg8eqczb.on-forge.com';

        return app()->isProduction() && ! $isStaging ? 12 : 8;
    }

    public static function hint(): string
    {
        return app()->isProduction()
            ? __('Use at least :length characters, with uppercase and lowercase letters, a number, and a symbol.', ['length' => self::minimumLength()])
            : __('Use at least :length characters.', ['length' => self::minimumLength()]);
    }
}
