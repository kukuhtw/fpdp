<?php

declare(strict_types=1);

namespace App\Services\Backup;

use RuntimeException;

/**
 * Appends plaintext to a file as AES-256-GCM chunks (format: see
 * BackupCipher). Call finish() exactly once: it writes the closing chunk
 * that marks the file complete. A file without it fails to decrypt.
 */
final class EncryptedFileWriter
{
    /** @var resource|null */
    private $handle;
    private string $header;
    private string $key;
    private string $buffer = '';
    private int $counter = 0;
    private int $written = 0;
    private bool $finished = false;

    public function __construct(string $path, string $secret)
    {
        $salt = random_bytes(BackupCipher::SALT_LENGTH);
        $this->header = BackupCipher::MAGIC . $salt;
        $this->key = BackupCipher::deriveKey($secret, $salt);

        $handle = @fopen($path, 'xb');
        if ($handle === false) {
            throw new RuntimeException('The backup file could not be created.');
        }
        @chmod($path, 0600);
        $this->handle = $handle;
        $this->put($this->header);
    }

    public function write(string $plaintext): void
    {
        if ($this->finished) {
            throw new RuntimeException('The backup file is already finished.');
        }
        $this->buffer .= $plaintext;
        while (strlen($this->buffer) > BackupCipher::CHUNK_SIZE) {
            $this->seal(substr($this->buffer, 0, BackupCipher::CHUNK_SIZE), 0);
            $this->buffer = substr($this->buffer, BackupCipher::CHUNK_SIZE);
        }
    }

    /**
     * Writes the final chunk and closes the file; returns the file size.
     */
    public function finish(): int
    {
        if (!$this->finished) {
            $this->seal($this->buffer, 1);
            $this->buffer = '';
            $this->finished = true;
            $this->close();
        }

        return $this->written;
    }

    /**
     * Closes without completing; the caller deletes the partial file.
     */
    public function abort(): void
    {
        $this->finished = true;
        $this->close();
    }

    private function seal(string $plain, int $final): void
    {
        $tag = '';
        $ciphertext = openssl_encrypt(
            $plain,
            'aes-256-gcm',
            $this->key,
            OPENSSL_RAW_DATA,
            BackupCipher::nonce($this->counter),
            $tag,
            BackupCipher::aad($this->header, $this->counter, $final),
            BackupCipher::TAG_LENGTH,
        );
        if ($ciphertext === false) {
            throw new RuntimeException('Encrypting the backup failed.');
        }
        $this->counter++;
        $this->put(chr($final) . pack('N', strlen($ciphertext)) . $ciphertext . $tag);
    }

    private function put(string $bytes): void
    {
        if ($this->handle === null || fwrite($this->handle, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('Writing the backup file failed (disk full?).');
        }
        $this->written += strlen($bytes);
    }

    private function close(): void
    {
        if ($this->handle !== null) {
            fflush($this->handle);
            fclose($this->handle);
            $this->handle = null;
        }
    }
}
