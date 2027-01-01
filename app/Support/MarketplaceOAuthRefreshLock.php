<?php

namespace App\Support;

/**
 * One token refresh at a time per marketplace shop, across the processes on this server.
 *
 * Webhook jobs, crons and page requests all refresh lazily when the access token is about to expire.
 * Without a lock two of them could send the same refresh token at the same moment. The marketplace
 * accepts a refresh token once, so the second caller got an auth error: its API call failed and it
 * wrote "last_error" into the settings row at the very moment the first caller stored the new tokens.
 *
 * With the lock the second caller waits, finds the new token stored and uses it.
 * When no lock can be taken the refresh runs without one, as it did before.
 */
final class MarketplaceOAuthRefreshLock
{
    /** How long a second caller waits for the first one's token call (a normal call takes under a second). */
    private const WAIT_SECONDS = 10.0;

    /**
     * @param  callable(): ?string  $storedTokenIfFresh  Reads the row again: the stored access token when it needs no refresh, else null
     * @param  callable(): ?string  $refresh  Sends the refresh token and returns the new access token
     */
    public static function run(
        string $key,
        callable $storedTokenIfFresh,
        callable $refresh,
        float $waitSeconds = self::WAIT_SECONDS,
    ): ?string {
        $lock = ProcessFileLock::acquire('oauth-refresh-'.$key, $waitSeconds);

        try {
            $token = $storedTokenIfFresh();

            return filled($token) ? (string) $token : $refresh();
        } finally {
            $lock->release();
        }
    }
}
