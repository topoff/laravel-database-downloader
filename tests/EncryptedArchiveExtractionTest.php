<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Topoff\DatabaseDownloader\Exceptions\InvalidBackupArchive;
use Topoff\DatabaseDownloader\Support\BackupArchiveExtractor;
use Topoff\DatabaseDownloader\Tests\Fixtures\FakeDownloadDatabaseCommand;

/**
 * spatie encrypts every file of the archive with AES-256 once BACKUP_ARCHIVE_PASSWORD
 * is set; db:download reads such archives in-process, without the password on any
 * command line.
 */
beforeEach(function (): void {
    $this->workDir = sys_get_temp_dir().'/dbdl-encrypted-'.uniqid();
    File::ensureDirectoryExists($this->workDir.'/target');
});

afterEach(function (): void {
    File::deleteDirectory($this->workDir);
    File::deleteDirectory(FakeDownloadDatabaseCommand::localPath());
});

/**
 * @param  array<string, string>  $entries  entry name => content
 */
function buildArchive(string $file, array $entries, ?string $password = null): string
{
    $zip = new ZipArchive;
    $zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE);

    if ($password !== null) {
        $zip->setPassword($password);
    }

    foreach ($entries as $name => $content) {
        $zip->addFromString($name, $content);

        if ($password !== null) {
            $zip->setEncryptionName($name, ZipArchive::EM_AES_256);
        }
    }

    $zip->close();

    return $file;
}

describe('BackupArchiveExtractor', function (): void {
    it('copies the dumps of an encrypted archive', function (): void {
        $archive = buildArchive($this->workDir.'/a.zip', [
            'db-dumps/mysql-mysql-heavy-data.sql.gz' => gzencode('heavy'),
            'db-dumps/mysql-mysql-small-backup.sql.gz' => gzencode('small'),
            'storage/app/public/logo.png' => 'not a dump',
        ], password: 'geheim');

        $files = new BackupArchiveExtractor(fn (): string => 'geheim')->extractDumps($archive, $this->workDir.'/target');

        expect(array_map(basename(...), $files))->toBe(['mysql-mysql-heavy-data.sql.gz', 'mysql-mysql-small-backup.sql.gz'])
            ->and(gzdecode(File::get($this->workDir.'/target/mysql-mysql-small-backup.sql.gz')))->toBe('small')
            ->and(File::files($this->workDir.'/target'))->toHaveCount(2);
    });

    it('reads an unencrypted archive without asking for a password', function (): void {
        $archive = buildArchive($this->workDir.'/a.zip', ['db-dumps/mysql-x.sql.gz' => gzencode('x')]);

        $files = new BackupArchiveExtractor(fn (): never => throw new RuntimeException('asked for a password'))
            ->extractDumps($archive, $this->workDir.'/target');

        expect($files)->toHaveCount(1);
    });

    it('fails clearly when an encrypted archive has no password configured', function (): void {
        $archive = buildArchive($this->workDir.'/a.zip', ['db-dumps/mysql-x.sql.gz' => gzencode('x')], password: 'geheim');

        expect(fn (): array => new BackupArchiveExtractor(fn (): ?string => null)->extractDumps($archive, $this->workDir.'/target'))
            ->toThrow(RuntimeException::class, 'no password is configured');
    });

    it('fails on a wrong password and leaves no dumps behind', function (): void {
        $archive = buildArchive($this->workDir.'/a.zip', [
            'db-dumps/mysql-a.sql.gz' => gzencode('a'),
            'db-dumps/mysql-b.sql.gz' => gzencode('b'),
        ], password: 'geheim');

        $extract = fn (): array => new BackupArchiveExtractor(fn (): string => 'falsch')->extractDumps($archive, $this->workDir.'/target');

        expect($extract)->toThrow(RuntimeException::class, 'archive password is wrong')
            ->and(File::files($this->workDir.'/target'))->toBeEmpty();
    });

    it('treats a wrong password as configuration error, not as a damaged archive', function (): void {
        $archive = buildArchive($this->workDir.'/a.zip', ['db-dumps/mysql-a.sql.gz' => gzencode('a')], password: 'geheim');

        try {
            new BackupArchiveExtractor(fn (): string => 'falsch')->extractDumps($archive, $this->workDir.'/target');
            $this->fail('no exception');
        } catch (RuntimeException $exception) {
            expect($exception)->not->toBeInstanceOf(InvalidBackupArchive::class);
        }
    });

    it('ignores entries outside db-dumps and path tricks', function (): void {
        $archive = buildArchive($this->workDir.'/a.zip', [
            'db-dumps/../../evil.sql.gz' => gzencode('evil'),
            '../evil.sql.gz' => gzencode('evil'),
            'other/mysql-x.sql.gz' => gzencode('other'),
            'db-dumps/sub/mysql-x.sql.gz' => gzencode('nested'),
            'db-dumps/mysql-ok.sql.gz' => gzencode('ok'),
        ]);

        $files = new BackupArchiveExtractor(fn (): ?string => null)->extractDumps($archive, $this->workDir.'/target');

        expect(array_map(basename(...), $files))->toBe(['mysql-ok.sql.gz'])
            ->and(File::exists($this->workDir.'/evil.sql.gz'))->toBeFalse()
            ->and(File::exists(dirname($this->workDir).'/evil.sql.gz'))->toBeFalse();
    });

    it('detects a damaged entry by its checksum', function (): void {
        $archive = $this->workDir.'/a.zip';
        $zip = new ZipArchive;
        $zip->open($archive, ZipArchive::CREATE);
        $zip->addFromString('db-dumps/mysql-x.sql.gz', str_repeat('A', 5000));
        $zip->setCompressionName('db-dumps/mysql-x.sql.gz', ZipArchive::CM_STORE);
        $zip->close();
        $bytes = File::get($archive);
        $bytes[200] = 'B';
        File::put($archive, $bytes);

        expect(fn (): array => new BackupArchiveExtractor(fn (): ?string => null)->extractDumps($archive, $this->workDir.'/target'))
            ->toThrow(InvalidBackupArchive::class, 'damaged');
    });

    it('removes dumps already copied when a later entry fails', function (): void {
        $archive = $this->workDir.'/a.zip';
        $zip = new ZipArchive;
        $zip->open($archive, ZipArchive::CREATE);
        $zip->setPassword('geheim');
        $zip->addFromString('db-dumps/mysql-a.sql.gz', gzencode('plain'));
        $zip->addFromString('db-dumps/mysql-b.sql.gz', gzencode('secret'));
        $zip->setEncryptionName('db-dumps/mysql-b.sql.gz', ZipArchive::EM_AES_256);
        $zip->close();

        expect(fn (): array => new BackupArchiveExtractor(fn (): string => 'falsch')->extractDumps($archive, $this->workDir.'/target'))
            ->toThrow(RuntimeException::class, 'archive password is wrong')
            ->and(File::files($this->workDir.'/target'))->toBeEmpty();
    });

    it('detects a damaged AES entry', function (): void {
        $archive = buildArchive($this->workDir.'/a.zip', ['db-dumps/mysql-x.sql.gz' => random_bytes(4000)], password: 'geheim');
        $bytes = File::get($archive);
        $offset = strpos($bytes, 'db-dumps/mysql-x.sql.gz') + strlen('db-dumps/mysql-x.sql.gz') + 11 + 18 + 200;
        $bytes[$offset] = chr(ord($bytes[$offset]) ^ 0x55);
        File::put($archive, $bytes);

        expect(fn (): array => new BackupArchiveExtractor(fn (): string => 'geheim')->extractDumps($archive, $this->workDir.'/target'))
            ->toThrow(InvalidBackupArchive::class)
            ->and(File::files($this->workDir.'/target'))->toBeEmpty();
    });

    it('ignores an entry name with a trailing newline', function (): void {
        $archive = buildArchive($this->workDir.'/a.zip', [
            "db-dumps/mysql-x.sql.gz\n" => gzencode('tricked'),
            'db-dumps/mysql-x.sql.gz' => gzencode('real'),
        ]);

        $files = new BackupArchiveExtractor(fn (): ?string => null)->extractDumps($archive, $this->workDir.'/target');

        expect($files)->toHaveCount(1)
            ->and(gzdecode(File::get($files[0])))->toBe('real');
    });

    it('keeps the time of the archive entry', function (): void {
        $archive = buildArchive($this->workDir.'/a.zip', ['db-dumps/mysql-x.sql.gz' => gzencode('x')]);
        $zip = new ZipArchive;
        $zip->open($archive);
        $zip->setMtimeName('db-dumps/mysql-x.sql.gz', $time = mktime(4, 0, 0, 11, 20, 2026));
        $zip->close();

        $files = new BackupArchiveExtractor(fn (): ?string => null)->extractDumps($archive, $this->workDir.'/target');

        clearstatcache();
        expect(filemtime($files[0]))->toBe($time);
    });

    it('masks the password when the extractor is dumped', function (): void {
        $archive = buildArchive($this->workDir.'/a.zip', ['db-dumps/mysql-x.sql.gz' => gzencode('x')], password: 'geheim');
        $extractor = new BackupArchiveExtractor(fn (): string => 'geheim');
        $extractor->extractDumps($archive, $this->workDir.'/target');

        expect(print_r($extractor, true))->not->toContain('geheim')
            ->and(var_export($extractor->__debugInfo(), true))->toContain('***');
    });

    it('rejects a truncated archive as invalid', function (): void {
        $archive = buildArchive($this->workDir.'/a.zip', ['db-dumps/mysql-x.sql.gz' => random_bytes(4000)]);
        File::put($archive, substr(File::get($archive), 0, 1000));

        expect(fn (): array => new BackupArchiveExtractor(fn (): ?string => null)->extractDumps($archive, $this->workDir.'/target'))
            ->toThrow(InvalidBackupArchive::class);
    });
});

describe('db:download with an encrypted archive', function (): void {
    beforeEach(function (): void {
        FakeDownloadDatabaseCommand::reset();
        FakeDownloadDatabaseCommand::$realFileLookup = true;
        $this->app->make(Kernel::class)->registerCommand(new FakeDownloadDatabaseCommand);
        Event::fake();
        config()->set('database-downloader.archive_password');
        config()->set('database-downloader.archive_password_command');
        $this->archive = buildArchive($this->workDir.'/backup.zip', [
            'db-dumps/mysql-mysql-heavy-data.sql.gz' => gzencode("INSERT INTO `messages` VALUES (1);\n"),
            'db-dumps/mysql-mysql-small-backup.sql.gz' => gzencode("INSERT INTO `users` VALUES (1);\n"),
        ], password: 'geheim-1234');
    });

    /**
     * Fake mysql (anonymization) and the password command.
     */
    function fakeProcesses(string $passwordCommandOutput = "geheim-1234\n", int $passwordCommandExit = 0): void
    {
        Process::fake(function (PendingProcess $process) use ($passwordCommandOutput, $passwordCommandExit) {
            if (str_contains((string) $process->command, 'password-helper')) {
                return Process::result(output: $passwordCommandOutput, errorOutput: 'helper-stderr-text', exitCode: $passwordCommandExit);
            }

            return str_contains((string) $process->input, 'information_schema')
                ? Process::result("users\temail\tvarchar\t100\t0\n")
                : Process::result();
        });
    }

    it('imports all dumps with the password from the config, in the usual order', function (): void {
        config()->set('database-downloader.archive_password', 'geheim-1234');
        fakeProcesses();

        $this->artisan('db:download-fake --no-interaction --import-from-local-file-path='.$this->archive)->assertExitCode(0);

        expect(FakeDownloadDatabaseCommand::$importedContents)->toBe([
            "INSERT INTO `messages` VALUES (1);\n",
            "INSERT INTO `users` VALUES (1);\n",
        ]);
    });

    it('takes the password from the password command', function (): void {
        config()->set('database-downloader.archive_password_command', 'password-helper --print');
        fakeProcesses();

        $this->artisan('db:download-fake --no-interaction --import-from-local-file-path='.$this->archive)->assertExitCode(0);

        expect(FakeDownloadDatabaseCommand::$importedContents)->toHaveCount(2);
        Process::assertRan(fn (PendingProcess $process): bool => $process->command === 'password-helper --print');
    });

    it('prefers the configured password over the password command', function (): void {
        config()->set('database-downloader.archive_password', 'geheim-1234');
        config()->set('database-downloader.archive_password_command', 'password-helper --print');
        fakeProcesses();

        $this->artisan('db:download-fake --no-interaction --import-from-local-file-path='.$this->archive)->assertExitCode(0);

        Process::assertDidntRun(fn (PendingProcess $process): bool => str_contains((string) $process->command, 'password-helper'));
    });

    it('never prints the password, also not verbose', function (): void {
        config()->set('database-downloader.archive_password', 'geheim-1234');
        fakeProcesses();

        $this->artisan('db:download-fake --no-interaction -v --import-from-local-file-path='.$this->archive)
            ->doesntExpectOutputToContain('geheim-1234')
            ->assertExitCode(0);
    });

    it('fails on a failing password command without echoing its stderr', function (): void {
        config()->set('database-downloader.archive_password_command', 'password-helper --print');
        fakeProcesses(passwordCommandOutput: '', passwordCommandExit: 3);

        $this->artisan('db:download-fake --no-interaction --import-from-local-file-path='.$this->archive)
            ->expectsOutputToContain('password command failed with exit code 3')
            ->doesntExpectOutputToContain('helper-stderr-text')
            ->assertExitCode(1);

        expect(FakeDownloadDatabaseCommand::$importCalled)->toBeFalse();
    });

    it('fails when the password command prints nothing', function (): void {
        config()->set('database-downloader.archive_password_command', 'password-helper --print');
        fakeProcesses(passwordCommandOutput: "\n");

        $this->artisan('db:download-fake --no-interaction --import-from-local-file-path='.$this->archive)
            ->expectsOutputToContain('password command returned nothing')
            ->assertExitCode(1);
    });

    it('does not chain the original exception of the password command', function (): void {
        config()->set('database-downloader.archive_password_command', 'password-helper --print');
        Process::fake(fn (): never => throw new RuntimeException('timed out, partial output: geheim-1234'));

        $resolvePassword = new ReflectionMethod(FakeDownloadDatabaseCommand::class, 'resolveArchivePassword');

        // A logger or an error tracker also reports the previous exception, with the password in it.
        expect(fn (): mixed => $resolvePassword->invoke(resolve(FakeDownloadDatabaseCommand::class)))
            ->toThrow(function (RuntimeException $exception): void {
                expect($exception->getMessage())->toContain('did not finish within 60 seconds')
                    ->and($exception->getPrevious())->toBeNull();
            });
    });

    it('replaces an exception of the password command without passing on its details', function (): void {
        config()->set('database-downloader.archive_password_command', 'password-helper --print');
        Process::fake(function (PendingProcess $process) {
            if (str_contains((string) $process->command, 'password-helper')) {
                throw new RuntimeException('timed out, partial output: geheim-1234');
            }

            return Process::result();
        });

        $this->artisan('db:download-fake --no-interaction --import-from-local-file-path='.$this->archive)
            ->expectsOutputToContain('did not finish within 60 seconds')
            ->doesntExpectOutputToContain('geheim-1234')
            ->assertExitCode(1);
    });

    it('writes the password to no log, neither after a failed import nor on a wrong password', function (bool $wrongPassword): void {
        // A real log file instead of a spy: every level, message and context ends up in it.
        $logFile = $this->workDir.'/laravel.log';
        config()->set('logging.channels.dbdl-test', ['driver' => 'single', 'path' => $logFile, 'level' => 'debug']);
        config()->set('logging.default', 'dbdl-test');
        config()->set('database-downloader.archive_password', $wrongPassword ? 'falsch-5678' : 'geheim-1234');
        fakeProcesses();
        FakeDownloadDatabaseCommand::$failImport = ! $wrongPassword;

        $this->artisan('db:download-fake --no-interaction -v --import-from-local-file-path='.$this->archive)->assertExitCode(1);

        $logged = File::exists($logFile) ? File::get($logFile) : '';

        expect($logged)->not->toBeEmpty()
            ->and($logged)->not->toContain('geheim-1234')
            ->and($logged)->not->toContain('falsch-5678');
    })->with(['failed import' => false, 'wrong password' => true]);

    it('fails clearly without any password', function (): void {
        fakeProcesses();

        $this->artisan('db:download-fake --no-interaction --import-from-local-file-path='.$this->archive)
            ->expectsOutputToContain('no password is configured')
            ->assertExitCode(1);
    });
});
