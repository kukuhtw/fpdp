<?php

declare(strict_types=1);

namespace App\Services\Backup;

use RuntimeException;

/**
 * Streaming authenticated encryption for backup files (AES-256-GCM), so a
 * database dump of any size is encrypted without being held in memory and
 * a stolen or mis-shared backup file is unreadable without the key.
 *
 * File format:
 *   header : "FPDPBK01" (8 bytes) + random salt (16 bytes)
 *   chunk* : final flag (1 byte: 0 or 1) | ciphertext length (4 bytes, big endian)
 *            | ciphertext | GCM tag (16 bytes)
 *
 * A fresh key is derived per file with HKDF-SHA256(secret, salt), and the
 * chunk nonce is its counter, so a nonce is never reused under one key. The
 * header, chunk counter and final flag are authenticated, so reordering,
 * dropping or truncating chunks is detected: a file is only valid if it
 * ends with the chunk flagged final.
 */
final class BackupCipher
{
    public const MAGIC = 'FPDPBK01';
    public const SALT_LENGTH = 16;
    public const TAG_LENGTH = 16;
    public const CHUNK_SIZE = 1048576;
    private const CIPHER = 'aes-256-gcm';
    private const HKDF_INFO = 'fpdp-database-backup-v1';

    public static function writer(string $path, string $secret): EncryptedFileWriter
    {
        return new EncryptedFileWriter($path, $secret);
    }

    public static function deriveKey(string $secret, string $salt): string
    {
        if (strlen($secret) < 32) {
            throw new RuntimeException('The backup encryption secret must be at least 32 characters.');
        }

        return hash_hkdf('sha256', $secret, 32, self::HKDF_INFO, $salt);
    }

    public static function nonce(int $counter): string
    {
        return "\0\0\0\0" . pack('J', $counter);
    }

    public static function aad(string $header, int $counter, int $final): string
    {
        return $header . pack('J', $counter) . chr($final);
    }

    /**
     * Decrypts $inputPath, passing each plaintext piece to $sink in order.
     * Throws if the key is wrong, any chunk was altered, or the file was cut
     * short.
     *
     * @param callable(string): void $sink
     */
    public static function decryptFile(string $inputPath, string $secret, callable $sink): void
    {
        $handle = @fopen($inputPath, 'rb');
        if ($handle === false) {
            throw new RuntimeException('The backup file could not be opened.');
        }

        try {
            $header = self::readExactly($handle, strlen(self::MAGIC) + self::SALT_LENGTH);
            if (!str_starts_with($header, self::MAGIC)) {
                throw new RuntimeException('This is not an FPDP backup file.');
            }
            $key = self::deriveKey($secret, substr($header, strlen(self::MAGIC)));

            $counter = 0;
            while (true) {
                $meta = self::readExactly($handle, 5);
                $final = ord($meta[0]);
                $length = (int) unpack('N', substr($meta, 1, 4))[1];
                if ($final > 1 || $length > self::CHUNK_SIZE) {
                    throw new RuntimeException('The backup file is corrupted.');
                }
                $ciphertext = $length === 0 ? '' : self::readExactly($handle, $length);
                $tag = self::readExactly($handle, self::TAG_LENGTH);

                $plain = openssl_decrypt($ciphertext, self::CIPHER, $key, OPENSSL_RAW_DATA, self::nonce($counter), $tag, self::aad($header, $counter, $final));
                if ($plain === false) {
                    throw new RuntimeException('Decryption failed: wrong key, or the backup file was altered.');
                }
                if ($plain !== '') {
                    $sink($plain);
                }
                $counter++;

                if ($final === 1) {
                    $extra = fread($handle, 1);
                    if ($extra !== false && $extra !== '') {
                        throw new RuntimeException('The backup file has unexpected data after its end.');
                    }

                    return;
                }
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param resource $handle
     */
    private static function readExactly($handle, int $length): string
    {
        $data = '';
        while (strlen($data) < $length) {
            $piece = fread($handle, $length - strlen($data));
            if ($piece === false || $piece === '') {
                throw new RuntimeException('The backup file is truncated.');
            }
            $data .= $piece;
        }

        return $data;
    }
}
