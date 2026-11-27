<?php

namespace Topoff\DatabaseDownloader\Support;

use Closure;
use RuntimeException;
use Throwable;
use Topoff\DatabaseDownloader\Exceptions\InvalidBackupArchive;
use ZipArchive;

/**
 * Copies the database dumps out of a spatie backup archive, encrypted (AES) or not.
 *
 * Runs in-process with ZipArchive: Info-ZIP `unzip` cannot read AES archives, and
 * a password on a command line would show up in the process list. Only entries
 * `db-dumps/<name>.sql.gz` are copied, each to `<target>/<name>.sql.gz` — never
 * via extractTo(), so no entry name can write outside the target directory.
 */
class BackupArchiveExtractor
{
    /** `\z`, not `$`: `$` would also match before a trailing newline in an entry name. */
    public const string DUMP_ENTRY_PATTERN = '#^db-dumps/([A-Za-z0-9][A-Za-z0-9._-]*\.sql\.gz)\z#';

    private ?string $password = null;

    private bool $passwordResolved = false;

    /**
     * @param  Closure(): ?string  $passwordResolver  asked once, and only for an encrypted archive
     */
    public function __construct(private readonly Closure $passwordResolver) {}

    /**
     * @return array<int, string> the copied dump files
     *
     * @throws InvalidBackupArchive the archive is incomplete or damaged
     * @throws RuntimeException a password is missing or wrong
     */
    public function extractDumps(string $zipFile, string $targetDirectory): array
    {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('The PHP zip extension is required to read backup archives');
        }

        $zip = new ZipArchive;
        $result = $zip->open($zipFile, ZipArchive::RDONLY);

        if ($result !== true) {
            throw new InvalidBackupArchive('The backup archive '.basename($zipFile)." cannot be read (zip error {$result}), it may be incomplete");
        }

        $copied = [];

        try {
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $stat = $zip->statIndex($index);

                if ($stat === false || ! preg_match(self::DUMP_ENTRY_PATTERN, $stat['name'], $matches)) {
                    continue;
                }

                if ($stat['encryption_method'] !== ZipArchive::EM_NONE) {
                    $zip->setPassword($this->password());
                }

                $target = rtrim($targetDirectory, '/').'/'.$matches[1];
                $copied[] = $target;
                $this->copyEntry($zip, $index, $stat, $target);
            }
        } catch (Throwable $exception) {
            foreach ($copied as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }

            throw $exception;
        } finally {
            $zip->close();
        }

        return $copied;
    }

    /**
     * @param  array{name: string, size: int, crc: int, encryption_method: int, mtime?: int}  $stat
     */
    private function copyEntry(ZipArchive $zip, int $index, array $stat, string $target): void
    {
        $source = @$zip->getStreamIndex($index);

        if ($source === false) {
            throw match ($zip->status) {
                ZipArchive::ER_NOPASSWD => new RuntimeException('The backup archive is encrypted, but no password is configured (DB_DOWNLOADER_ARCHIVE_PASSWORD or DB_DOWNLOADER_ARCHIVE_PASSWORD_COMMAND)'),
                ZipArchive::ER_WRONGPASSWD => new RuntimeException('The configured archive password is wrong'),
                default => new InvalidBackupArchive("Cannot read {$stat['name']} from the backup archive (zip error {$zip->status})"),
            };
        }

        $destination = fopen($target, 'wb');

        if ($destination === false) {
            fclose($source);

            throw new RuntimeException("Cannot write {$target}");
        }

        // Streams do not report a CRC mismatch (AES data is checked by its HMAC on read):
        // the checksum is computed here while copying.
        $hash = hash_init('crc32b');
        $bytes = 0;
        $readFailed = false;

        try {
            while (! feof($source)) {
                $chunk = @fread($source, 1024 * 1024);

                if ($chunk === false) {
                    $readFailed = true;

                    break;
                }

                hash_update($hash, $chunk);
                $bytes += strlen($chunk);

                if (fwrite($destination, $chunk) !== strlen($chunk)) {
                    throw new RuntimeException("Cannot write {$target}");
                }
            }
        } finally {
            fclose($source);
            fclose($destination);
        }

        // AES entries of type AE-2 carry no CRC (their HMAC was checked while reading).
        $crcMatches = ($stat['crc'] === 0 && $stat['encryption_method'] !== ZipArchive::EM_NONE)
            || hash_final($hash) === sprintf('%08x', $stat['crc']);

        if ($readFailed || $bytes !== $stat['size'] || ! $crcMatches) {
            throw new InvalidBackupArchive("{$stat['name']} in the backup archive is damaged (read error, size or checksum mismatch)");
        }

        // Keep the entry's time (as unzip did): left-over dumps are judged by their age.
        if (($stat['mtime'] ?? 0) > 0) {
            touch($target, $stat['mtime']);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['password' => $this->password === null ? null : '***'];
    }

    private function password(): string
    {
        if (! $this->passwordResolved) {
            $this->password = ($this->passwordResolver)();
            $this->passwordResolved = true;
        }

        if ($this->password === null || $this->password === '') {
            throw new RuntimeException('The backup archive is encrypted, but no password is configured (DB_DOWNLOADER_ARCHIVE_PASSWORD or DB_DOWNLOADER_ARCHIVE_PASSWORD_COMMAND)');
        }

        return $this->password;
    }
}
