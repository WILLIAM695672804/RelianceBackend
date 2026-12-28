<?php

namespace App\Http\Middleware;

use App\Modules\Auth\Services\TrustedDeviceService;
use Illuminate\Cookie\Middleware\EncryptCookies as Middleware;

class EncryptCookies extends Middleware
{
    /**
     * The names of the cookies that should not be encrypted.
     *
     * @var array<int, string>
     */
    protected $except = [
        //
    ];

    /**
     * Jeton d'appareil reconnu : aléatoire et haché en base, il n'a rien à cacher. Sur les routes du site,
     * ce middleware s'exécute deux fois ; le second déchiffrement effacerait le cookie.
     */
    public function isDisabled($name)
    {
        return str_starts_with($name, TrustedDeviceService::COOKIE_PREFIX) || parent::isDisabled($name);
    }
}
