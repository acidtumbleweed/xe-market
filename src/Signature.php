<?php

namespace XeMarket;

/**
 * phpxe-desktop's signatures (`phpxe-desktop sign`): a <file>.sig beside the file
 *
 *   phpxe-desktop signature v1
 *   key <Ed25519 public key, hex>
 *   sha256 <the file's sha256, hex>
 *   sig <signature of "phpxe-desktop signature v1\n<sha256>\n", hex>
 *
 * Checked with sodium (paragonie/sodium_compat stands in when PHP has no sodium extension).
 */
final class Signature
{
    public const HEADER = 'phpxe-desktop signature v1';
    public const MAX_BYTES = 4096;

    /** ['key', 'sha256', 'sig'] (lower-case hex). Throws when it isn't a signature. */
    public static function Parse(string $text): array
    {
        $lines = preg_split('~\r?\n~', trim($text));
        if (strlen($text) > self::MAX_BYTES || ($lines[0] ?? '') !== self::HEADER)
            throw new \RuntimeException('That isn\'t a phpxe-desktop signature.');
        $out = [];
        foreach (array_slice($lines, 1) as $line)
            if (preg_match('~^(key|sha256|sig) ([0-9a-fA-F]+)$~', trim($line), $m))
                $out[$m[1]] ??= strtolower($m[2]);
        if (strlen($out['key'] ?? '') !== 64 || strlen($out['sha256'] ?? '') !== 64 || strlen($out['sig'] ?? '') !== 128)
            throw new \RuntimeException('The signature is incomplete.');
        return $out;
    }

    public static function Message(string $sha256): string
    {
        return self::HEADER . "\n" . $sha256 . "\n";
    }

    public static function ValidKey(string $hex): bool
    {
        return (bool)preg_match('~^[0-9a-f]{64}$~', $hex);
    }

    /**
     * Is $sigText a good signature by $publicKey of a file whose sha256 is $sha256? Throws with the reason when not.
     * Returns the parsed signature.
     */
    public static function Check(string $sigText, string $publicKey, string $sha256): array
    {
        $s = self::Parse($sigText);
        $publicKey = strtolower($publicKey);
        if (!self::ValidKey($publicKey))
            throw new \RuntimeException('The publisher\'s key isn\'t an Ed25519 public key.');
        if (!hash_equals($publicKey, $s['key']))
            throw new \RuntimeException('It\'s signed with a different key than the publisher\'s.');
        if (!hash_equals($s['sha256'], strtolower($sha256)))
            throw new \RuntimeException('The download doesn\'t match its signature (it changed since it was signed).');
        if (!sodium_crypto_sign_verify_detached(hex2bin($s['sig']), self::Message($s['sha256']), hex2bin($publicKey)))
            throw new \RuntimeException('The signature isn\'t valid.');
        return $s;
    }
}
