<?php

declare(strict_types=1);

return [
    /*
     * The server where the live dumps are located.
     */
    'live_server' => env('DB_DOWNLOADER_SERVER', 'your-server.com'),

    /*
     * The SSH user for the live server.
     */
    'live_ssh_user' => env('DB_DOWNLOADER_SSH_USER', 'your-ssh-user'),

    /*
     * The path to the MySQL config file on the live server.
     */
    'live_mysql_config_path' => env('DB_DOWNLOADER_MYSQL_CONFIG_PATH', '~/mysql-login.cnf'),

    /*
     * The database.connections.key to use
     */
    'mysql_connection' => env('MYSQL_CONNECTION', 'mysql'),

    /*
     * The server where the live dumps are located.
     */
    'staging_server' => env('DB_DOWNLOADER_STAGING_SERVER', 'your-server.com'),

    /*
     * The SSH user for the live server.
     */
    'staging_ssh_user' => env('DB_DOWNLOADER_STAGING_SSH_USER', 'your-ssh-user'),

    /*
     * The path to the MySQL config file on the staging server.
     */
    'staging_mysql_config_path' => env('DB_DOWNLOADER_STAGING_MYSQL_CONFIG_PATH', '~/mysql-login.cnf'),

    /*
     * The SSH host for the backup server.
     */
    'backup_ssh_server' => env('DB_DOWNLOADER_BACKUP_SSH_SERVER', 'your-backup-server.com'),

    /*
     * The SSH user for the backup server.
     */
    'backup_ssh_user' => env('DB_DOWNLOADER_BACKUP_SSH_USER', 'your-backup-server-ssh-user'),

    /*
     * The path on the backup server where the backups are stored.
     * {backup_name} will be replaced by the backup name from config.
     */
    'backup_path_template' => env('DB_DOWNLOADER_BACKUP_PATH_TEMPLATE', '/path/to/your/live-backups/{backup_name}/'),

    /*
     * Read the backup from a filesystem disk of the app instead of via SSH, e.g. an
     * SFTP or S3 disk defined in config/filesystems.php. Empty = the SSH way above.
     */
    'backup_disk' => env('DB_DOWNLOADER_BACKUP_DISK'),

    /*
     * Folder on backup_disk holding the archives. {backup_name} is replaced by
     * config('backup.backup.name').
     */
    'backup_disk_path_template' => env('DB_DOWNLOADER_BACKUP_DISK_PATH_TEMPLATE', '{backup_name}/'),

    /*
     * Archives younger than this are skipped: a backup may still be uploading under
     * its final name. An incomplete or damaged archive is skipped for the next older
     * one (at most 3 are tried).
     */
    'backup_disk_min_age_minutes' => 15,

    /*
     * Password of encrypted (AES) backup archives (spatie BACKUP_ARCHIVE_PASSWORD).
     * archive_password_command prints it instead, so it never has to be in a .env,
     * e.g. "security find-generic-password -s my-backup-archive -a archive -w".
     * archive_password wins when both are set. Unencrypted archives need neither.
     */
    'archive_password' => env('DB_DOWNLOADER_ARCHIVE_PASSWORD'),

    'archive_password_command' => env('DB_DOWNLOADER_ARCHIVE_PASSWORD_COMMAND'),

    /*
     * The local path where the dumps will be stored temporarily.
     */
    'local_path' => database_path('import/dumps/'),

    /*
     * Dump files left in local_path by an earlier run that are older than this are
     * deleted and downloaded fresh without asking. --use-existing imports them anyway.
     */
    'existing_files_max_age_hours' => 24,

    /*
     * Overwrite contact data (email, phone, street address) with placeholders right
     * after the import, so no real personal data ends up on development machines.
     * On by default everywhere except in the "staging" environment.
     */
    'anonymize' => env('DB_DOWNLOADER_ANONYMIZE', env('APP_ENV') !== 'staging'),

    /*
     * The domain of the placeholder email addresses.
     */
    'anonymize_email_domain' => 'example.test',

    /*
     * Columns are detected by name (email, *_email, phone, *_phone, mobile, address,
     * street, ...). Add columns the detection cannot know, or exclude wrong matches:
     * 'table' => ['column' => 'email'|'phone'|'address'|'contact'|false]
     * "contact" holds either an email or a phone number; false excludes the column.
     */
    'anonymize_columns' => [],

    /*
     * Email addresses ending in one of these domains are kept (e.g. your own team).
     */
    'anonymize_keep_email_domains' => [],

    /*
     * Rows matching the SQL condition are kept entirely: 'table' => 'is_admin = 1'
     */
    'anonymize_keep_rows' => [],
];
