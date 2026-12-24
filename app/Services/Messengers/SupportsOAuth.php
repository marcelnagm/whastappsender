<?php

namespace App\Services\Messengers;

/** Channels whose refresh token can be obtained with a "sign in" button instead of pasting it. */
interface SupportsOAuth
{
    /** Page of the provider where the account owner authorises the app. */
    public function authorizeUrl(array $credentials, string $redirectUri, string $state, string $verifier): string;

    /** Exchanges the returned code for the refresh token. @throws MessengerException */
    public function exchangeCode(array $credentials, string $code, string $redirectUri, string $verifier): string;
}
