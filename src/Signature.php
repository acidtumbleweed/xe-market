<?php

namespace XeMarket;

/**
 * phpxe-desktop's signatures (`phpxe-desktop sign`): a <file>.sig beside the file
 *
 *   phpxe-desktop signature v1
 *   key <Ed25519 public key, hex>
 *   sha256 <the file's sha256, hex>
 *   sig <signature of "phpxe-desktop signature v1\n<sha256>\n", hex>
 *   endorsed-by <another key> <its signature of "phpxe-desktop key endorsement v1\n<key>\n">   (optional, any number)
 *
 * An endorsement = a publisher's backup key vouching for a new main key (`phpxe-desktop key endorse`), so installs
 * that pinned the backup accept the new key. Checked with sodium (sodium_compat stands in when PHP has none).
 */
final class Signature
{
    public const HEADER = 'phpxe-desktop signature v1';
    public const ENDORSE_HEADER = 'phpxe-desktop key endorsement v1';
    public const MAX_BYTES = 8192;
    public const MAX_ENDORSEMENTS = 8;

    /** ['key', 'sha256', 'sig', 'endorsements' => [[by, sig], …]] (lower-case hex). Throws when it isn't a signature. */
    public static function Parse(string $text): array
    {
        $lines = preg_split('~\r?\n~', trim($text));
        if (strlen($text) > self::MAX_BYTES || ($lines[0] ?? '') !== self::HEADER)
            throw new \RuntimeException('That isn\'t a phpxe-desktop signature.');
        $out = ['endorsements' => []];
        foreach (array_slice($lines, 1) as $line)
            if (preg_match('~^(key|sha256|sig) ([0-9a-fA-F]+)$~', trim($line), $m))
                $out[$m[1]] ??= strtolower($m[2]);
            elseif (preg_match('~^endorsed-by ([0-9a-fA-F]{64}) ([0-9a-fA-F]{128})$~', trim($line), $m) && count($out['endorsements']) < self::MAX_ENDORSEMENTS)
                $out['endorsements'][] = [strtolower($m[1]), strtolower($m[2])];
        if (strlen($out['key'] ?? '') !== 64 || strlen($out['sha256'] ?? '') !== 64 || strlen($out['sig'] ?? '') !== 128)
            throw new \RuntimeException('The signature is incomplete.');
        return $out;
    }

    public static function Message(string $sha256): string
    {
        return self::HEADER . "\n" . $sha256 . "\n";
    }

    public static function EndorseMessage(string $publicKey): string
    {
        return self::ENDORSE_HEADER . "\n" . $publicKey . "\n";
    }

    public static function ValidKey(string $hex): bool
    {
        return (bool)preg_match('~^[0-9a-f]{64}$~', $hex);
    }

    /**
     * Is $sigText a good signature of a file whose sha256 is $sha256 (by the key it names)? Throws with the reason
     * when not. Returns the parsed signature plus 'vouched' = the signing key and every key whose endorsement of it
     * verifies: who the file can be trusted as coming from.
     */
    public static function Check(string $sigText, string $sha256): array
    {
        $s = self::Parse($sigText);
        if (!hash_equals($s['sha256'], strtolower($sha256)))
            throw new \RuntimeException('The download doesn\'t match its signature (it changed since it was signed).');
        if (!self::Verify($s['sig'], self::Message($s['sha256']), $s['key']))
            throw new \RuntimeException('The signature isn\'t valid.');
        return $s + ['vouched' => self::Vouched($s)];
    }

    /** The signing key and the keys that endorse it (only endorsements that verify). */
    public static function Vouched(array $s): array
    {
        $out = [$s['key']];
        foreach ($s['endorsements'] as [$by, $sig])
            if ($by !== $s['key'] && self::Verify($sig, self::EndorseMessage($s['key']), $by))
                $out[] = $by;
        return array_values(array_unique($out));
    }

    private static function Verify(string $sigHex, string $message, string $keyHex): bool
    {
        try
        {
            return sodium_crypto_sign_verify_detached(hex2bin($sigHex), $message, hex2bin($keyHex));
        }
        catch (\Throwable)
        {
            return false; // not a key at all
        }
    }
}
