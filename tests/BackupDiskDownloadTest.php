<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Topoff\DatabaseDownloader\Exceptions\InvalidBackupArchive;
use Topoff\DatabaseDownloader\Tests\Fixtures\FakeDownloadDatabaseCommand;

/**
 * db:download with backup_disk: the newest archive is read from a filesystem disk
 * of the host app (SFTP/S3 in production, a local disk here).
 */
beforeEach(function (): void {
    FakeDownloadDatabaseCommand::reset();
    FakeDownloadDatabaseCommand::$realFileLookup = true;
    FakeDownloadDatabaseCommand::$realDownload = true;
    $this->app->make(Kernel::class)->registerCommand(new FakeDownloadDatabaseCommand);
    Event::fake();

    $this->diskRoot = sys_get_temp_dir().'/dbdl-backup-disk-'.uniqid();
    $this->backupDir = $this->diskRoot.'/app-backend-download';
    File::ensureDirectoryExists($this->backupDir);

    config()->set('filesystems.disks.backup-test', ['driver' => 'local', 'root' => $this->diskRoot]);
    config()->set('backup.backup.name', 'app-backend');
    config()->set('database-downloader.backup_disk', 'backup-test');
    config()->set('database-downloader.backup_disk_path_template', '{backup_name}-download/');
    config()->set('database-downloader.archive_password');
    config()->set('database-downloader.archive_password_command');

    // Only the anonymization talks to mysql through Process.
    Process::fake(fn (PendingProcess $process) => str_contains((string) $process->input, 'information_schema')
        ? Process::result("users\temail\tvarchar\t100\t0\n")
        : Process::result());
});

afterEach(function (): void {
    File::deleteDirectory($this->diskRoot);
    File::deleteDirectory(FakeDownloadDatabaseCommand::localPath());
});

/**
 * A spatie-like archive in the backup folder, modified $ageMinutes ago.
 */
function putBackupArchive(string $directory, string $name, string $sql, int $ageMinutes, ?string $password = null): string
{
    $file = "{$directory}/{$name}";
    $zip = new ZipArchive;
    $zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE);

    if ($password !== null) {
        $zip->setPassword($password);
    }

    $zip->addFromString('db-dumps/mysql-mysql-small-backup.sql.gz', gzencode($sql));

    if ($password !== null) {
        $zip->setEncryptionName('db-dumps/mysql-mysql-small-backup.sql.gz', ZipArchive::EM_AES_256);
    }

    $zip->close();
    touch($file, time() - $ageMinutes * 60);

    return $file;
}

it('imports the newest archive and ignores segment folders, other files and archives still uploading', function (): void {
    putBackupArchive($this->backupDir, '2026-11-25-03-35-00.zip', "INSERT INTO `users` VALUES (1);\n", ageMinutes: 2 * 1440);
    putBackupArchive($this->backupDir, '2026-11-26-03-35-00.zip', "INSERT INTO `users` VALUES (2);\n", ageMinutes: 1440);
    putBackupArchive($this->backupDir, '2026-11-27-03-35-00.zip', "INSERT INTO `users` VALUES (3);\n", ageMinutes: 5);
    File::ensureDirectoryExists($this->backupDir.'/2026-11-28-03-35-00.zip.part');
    File::put($this->backupDir.'/2026-11-28-03-35-00.zip.part/000000', 'segment');
    File::put($this->backupDir.'/notes.txt', 'not an archive');

    $this->artisan('db:download-fake --source=backup --no-interaction')->assertExitCode(0);

    expect(FakeDownloadDatabaseCommand::$importedContents)->toBe(["INSERT INTO `users` VALUES (2);\n"]);
});

it('skips an incomplete newest archive and imports the next older one', function (): void {
    putBackupArchive($this->backupDir, '2026-11-25-03-35-00.zip', "INSERT INTO `users` VALUES (1);\n", ageMinutes: 2 * 1440);
    $broken = putBackupArchive($this->backupDir, '2026-11-26-03-35-00.zip', str_repeat("INSERT INTO `users` VALUES (2);\n", 500), ageMinutes: 1440);
    File::put($broken, substr(File::get($broken), 0, 200));
    touch($broken, time() - 1440 * 60);

    $this->artisan('db:download-fake --source=backup --no-interaction')
        ->expectsOutputToContain('Skipping 2026-11-26-03-35-00.zip')
        ->assertExitCode(0);

    expect(FakeDownloadDatabaseCommand::$importedContents)->toBe(["INSERT INTO `users` VALUES (1);\n"]);
});

it('fails when none of the newest archives is usable', function (): void {
    foreach (['2026-11-24', '2026-11-25', '2026-11-26'] as $day) {
        File::put("{$this->backupDir}/{$day}-03-35-00.zip", 'PK not a zip');
        touch("{$this->backupDir}/{$day}-03-35-00.zip", time() - 3600);
    }

    $this->artisan('db:download-fake --source=backup --no-interaction')
        ->expectsOutputToContain('None of the 3 newest backup archives')
        ->assertExitCode(1);

    expect(FakeDownloadDatabaseCommand::$importCalled)->toBeFalse();
});

it('stops at a wrong password instead of trying older archives', function (): void {
    config()->set('database-downloader.archive_password', 'falsch');
    putBackupArchive($this->backupDir, '2026-11-25-03-35-00.zip', "INSERT INTO `users` VALUES (1);\n", ageMinutes: 2 * 1440);
    putBackupArchive($this->backupDir, '2026-11-26-03-35-00.zip', "INSERT INTO `users` VALUES (2);\n", ageMinutes: 1440, password: 'richtig');

    $this->artisan('db:download-fake --source=backup --no-interaction')
        ->expectsOutputToContain('archive password is wrong')
        ->assertExitCode(1);

    expect(FakeDownloadDatabaseCommand::$importCalled)->toBeFalse()
        ->and(File::exists(FakeDownloadDatabaseCommand::localPath()))->toBeFalse();
});

it('fails without a file when the backup folder is empty', function (): void {
    $this->artisan('db:download-fake --source=backup --no-interaction')
        ->expectsOutputToContain('No backup file found on disk backup-test')
        ->assertExitCode(1);
});

it('reports no eligible backup when the only archive is still uploading', function (): void {
    putBackupArchive($this->backupDir, '2026-11-26-03-35-00.zip', 'SELECT 1;', ageMinutes: 5);

    $this->artisan('db:download-fake --source=backup --no-interaction')
        ->expectsOutputToContain('No backup file older than')
        ->assertExitCode(1);

    expect(FakeDownloadDatabaseCommand::$importCalled)->toBeFalse();
});

it('fails on an unknown disk without falling back to ssh', function (): void {
    config()->set('database-downloader.backup_disk', 'does-not-exist');
    // A working-looking SSH config: a fallback would report SSH errors, not the disk.
    config()->set('database-downloader.backup_ssh_server', 'backup.example.test');
    config()->set('database-downloader.backup_ssh_user', 'backup');

    $this->artisan('db:download-fake --source=backup --no-interaction')
        ->expectsOutputToContain('does-not-exist')
        ->assertExitCode(1);

    expect(FakeDownloadDatabaseCommand::$importCalled)->toBeFalse();
});

it('tries at most three archives, even when an older usable one exists', function (): void {
    putBackupArchive($this->backupDir, '2026-11-20-03-35-00.zip', "INSERT INTO `users` VALUES (1);\n", ageMinutes: 7 * 1440);
    foreach (['2026-11-24', '2026-11-25', '2026-11-26'] as $day) {
        File::put("{$this->backupDir}/{$day}-03-35-00.zip", 'PK not a zip');
        touch("{$this->backupDir}/{$day}-03-35-00.zip", time() - 3600);
    }

    $this->artisan('db:download-fake --source=backup --no-interaction')->assertExitCode(1);

    expect(FakeDownloadDatabaseCommand::$importCalled)->toBeFalse();
});

it('skips a file with an unexpected name instead of aborting', function (): void {
    putBackupArchive($this->backupDir, '2026-11-25-03-35-00.zip', "INSERT INTO `users` VALUES (1);\n", ageMinutes: 1440);
    // Timestamped (so it sorts first) but with a space in the name.
    putBackupArchive($this->backupDir, 'Kopie 2026-11-26-03-35-00.zip', "INSERT INTO `users` VALUES (9);\n", ageMinutes: 60);

    $this->artisan('db:download-fake --source=backup --no-interaction')
        ->expectsOutputToContain('unexpected name')
        ->assertExitCode(0);

    expect(FakeDownloadDatabaseCommand::$importedContents)->toBe(["INSERT INTO `users` VALUES (1);\n"]);
});

it('falls back to an older archive when a dump inside the newest one is not valid gzip', function (): void {
    putBackupArchive($this->backupDir, '2026-11-25-03-35-00.zip', "INSERT INTO `users` VALUES (1);\n", ageMinutes: 2 * 1440);
    $zip = new ZipArchive;
    $zip->open("{$this->backupDir}/2026-11-26-03-35-00.zip", ZipArchive::CREATE);
    $zip->addFromString('db-dumps/mysql-mysql-small-backup.sql.gz', 'this is not gzip');
    $zip->close();
    touch("{$this->backupDir}/2026-11-26-03-35-00.zip", time() - 1440 * 60);

    $this->artisan('db:download-fake --source=backup --no-interaction')
        ->expectsOutputToContain('Skipping 2026-11-26-03-35-00.zip')
        ->assertExitCode(0);

    expect(FakeDownloadDatabaseCommand::$importedContents)->toBe(["INSERT INTO `users` VALUES (1);\n"]);
});

it('downloads and decrypts an encrypted archive with the password command, asking it once', function (): void {
    config()->set('database-downloader.archive_password_command', 'password-helper --print');
    Process::fake(fn (PendingProcess $process) => match (true) {
        str_contains((string) $process->command, 'password-helper') => Process::result(output: "richtig\n"),
        str_contains((string) $process->input, 'information_schema') => Process::result("users\temail\tvarchar\t100\t0\n"),
        default => Process::result(),
    });

    $file = "{$this->backupDir}/2026-11-26-03-35-00.zip";
    $zip = new ZipArchive;
    $zip->open($file, ZipArchive::CREATE);
    $zip->setPassword('richtig');
    foreach (['mysql-mysql-heavy-data' => 'messages', 'mysql-mysql-small-backup' => 'users'] as $dump => $table) {
        $zip->addFromString("db-dumps/{$dump}.sql.gz", gzencode("INSERT INTO `{$table}` VALUES (1);\n"));
        $zip->setEncryptionName("db-dumps/{$dump}.sql.gz", ZipArchive::EM_AES_256);
    }
    $zip->close();
    touch($file, time() - 1440 * 60);

    $this->artisan('db:download-fake --source=backup --no-interaction')->assertExitCode(0);

    expect(FakeDownloadDatabaseCommand::$importedContents)->toHaveCount(2);
    Process::assertRanTimes(fn (PendingProcess $process): bool => str_contains((string) $process->command, 'password-helper'), 1);
});

it('treats an incomplete transfer as an unusable archive, removes the part and keeps the backup time', function (): void {
    $command = new FakeDownloadDatabaseCommand;
    $method = new ReflectionMethod($command, 'copyFromBackupDisk');
    $localFile = $this->diskRoot.'/copy.zip';

    $short = Mockery::mock(Filesystem::class);
    $short->shouldReceive('readStream')->andReturnUsing(function () {
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, '12345');
        rewind($stream);

        return $stream;
    });
    $short->shouldReceive('size')->andReturn(10);

    expect(fn (): mixed => $method->invoke($command, $short, 'x.zip', $localFile, time() - 3600))
        ->toThrow(InvalidBackupArchive::class, 'Downloaded 5 bytes of 10 bytes')
        ->and(File::exists($localFile))->toBeFalse();

    $broken = Mockery::mock(Filesystem::class);
    $broken->shouldReceive('readStream')->andThrow(new RuntimeException('connection reset'));

    expect(fn (): mixed => $method->invoke($command, $broken, 'x.zip', $localFile, time() - 3600))
        ->toThrow(InvalidBackupArchive::class, 'connection reset')
        ->and(File::exists($localFile))->toBeFalse();

    // A previous exception with a string code (like PDOException 'HY000') must not turn into a TypeError.
    $stringCode = new class('adapter broke') extends RuntimeException
    {
        protected $code = 'HY000';
    };
    $odd = Mockery::mock(Filesystem::class);
    $odd->shouldReceive('readStream')->andThrow($stringCode);

    expect(fn (): mixed => $method->invoke($command, $odd, 'x.zip', $localFile, time() - 3600))
        ->toThrow(InvalidBackupArchive::class, 'adapter broke');

    $source = putBackupArchive($this->backupDir, '2026-11-26-03-35-00.zip', 'x', ageMinutes: 1440);
    $method->invoke($command, Storage::disk('backup-test'), 'app-backend-download/2026-11-26-03-35-00.zip', $localFile, $modified = time() - 2 * 86400);

    clearstatcache();
    expect(filemtime($localFile))->toBe($modified)
        ->and(filesize($localFile))->toBe(filesize($source));
});

it('prefers the newest timestamped archive over a manually named one', function (): void {
    putBackupArchive($this->backupDir, 'manual-backup.zip', "INSERT INTO `users` VALUES (8);\n", ageMinutes: 30 * 1440);
    putBackupArchive($this->backupDir, '2026-11-26-03-35-00.zip', "INSERT INTO `users` VALUES (2);\n", ageMinutes: 1440);

    $this->artisan('db:download-fake --source=backup --no-interaction')->assertExitCode(0);

    expect(FakeDownloadDatabaseCommand::$importedContents)->toBe(["INSERT INTO `users` VALUES (2);\n"]);
});

it('counts an unreadable file age as a try, so a disk that cannot stat is not walked file by file', function (): void {
    $disk = Mockery::mock(Filesystem::class);
    $disk->shouldReceive('files')->andReturn(array_map(fn (int $day): string => sprintf('app-backend-download/2026-11-%02d-03-35-00.zip', $day), range(1, 20)));
    $disk->shouldReceive('lastModified')->times(3)->andThrow(new RuntimeException('HeadObject denied'));
    Storage::shouldReceive('disk')->with('backup-test')->andReturn($disk);

    $this->artisan('db:download-fake --source=backup --no-interaction')
        ->expectsOutputToContain('HeadObject denied')
        ->assertExitCode(1);
});
