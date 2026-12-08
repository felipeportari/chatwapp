<?php

namespace App\Support;

/**
 * WhatsApp JID helpers. Phone JIDs end with @s.whatsapp.net, privacy ids with
 *
 * @lid; groups (@g.us), status@broadcast and newsletters are out of scope.
 */
final class Jid
{
    public const PHONE_SUFFIX = '@s.whatsapp.net';

    public static function normalize(?string $jid): ?string
    {
        if ($jid === null || trim($jid) === '') {
            return null;
        }

        $jid = strtolower(trim($jid));

        // Drop the device part: 5511...:12@s.whatsapp.net -> 5511...@s.whatsapp.net
        if (str_contains($jid, '@')) {
            [$user, $server] = explode('@', $jid, 2);
            $user = explode(':', $user)[0];

            return $user.'@'.($server === 'c.us' ? 's.whatsapp.net' : $server);
        }

        return $jid;
    }

    public static function isPhone(?string $jid): bool
    {
        return $jid !== null && str_ends_with($jid, self::PHONE_SUFFIX);
    }

    public static function isLid(?string $jid): bool
    {
        return $jid !== null && str_ends_with($jid, '@lid');
    }

    /**
     * Groups, status updates, broadcast lists and newsletters (channels).
     */
    public static function isIgnored(?string $jid): bool
    {
        if ($jid === null) {
            return true;
        }

        return str_ends_with($jid, '@g.us')
            || str_ends_with($jid, '@broadcast')
            || str_ends_with($jid, '@newsletter')
            || $jid === 'status@broadcast';
    }

    public static function phoneDigits(?string $jid): ?string
    {
        if (! self::isPhone($jid)) {
            return null;
        }

        $digits = preg_replace('/\D/', '', explode('@', (string) $jid)[0]);

        return $digits !== '' ? $digits : null;
    }

    public static function fromPhone(string $digits): string
    {
        return preg_replace('/\D/', '', $digits).self::PHONE_SUFFIX;
    }
}
