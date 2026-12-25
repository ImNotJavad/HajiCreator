<?php

namespace App\Console\Commands;

use App\Services\JalaliDate;
use App\Services\SettingService;
use App\Services\TelegramClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

class BackupDatabaseCommand extends Command
{
    protected $signature = 'hajibot:backup {--force : نادیده‌گرفتن شرط backup.enabled}';

    protected $description = 'پشتیبان‌گیری امن از دیتابیس (SQLite VACUUM INTO / MySQL mysqldump / PostgreSQL pg_dump) + پاک‌سازی خودکار قدیمی‌ها';

    public function handle(SettingService $settings, TelegramClient $tg): int
    {
        if (! $this->option('force') && ! config('hajibot.backup.enabled')) {
            $this->line('backup disabled');

            return self::SUCCESS;
        }

        $dir = (string) config('hajibot.backup.path', storage_path('app/backups'));
        if (! is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        $conn = DB::connection();
        $driver = $conn->getDriverName();
        $ownerId = (int) config('hajibot.bot.owner_id', 0);

        if ($driver === 'sqlite') {
            $src = (string) config('database.connections.sqlite.database');
            $dest = $dir.DIRECTORY_SEPARATOR.'db-'.date('Y-m-d-His').'.sqlite';
            if ($src === '' || $src === ':memory:' || ! is_file($src)) {
                $this->warn('SQLite source file missing or in-memory');

                return self::SUCCESS;
            }
            // Consistent WAL-safe snapshot via SQLite VACUUM INTO (fallback to copy if older SQLite)
            try {
                $escapedDest = str_replace("'", "''", $dest);
                $conn->statement("VACUUM INTO '{$escapedDest}'");
            } catch (\Throwable) {
                if (! copy($src, $dest)) {
                    $this->error('SQLite backup copy failed');

                    return self::FAILURE;
                }
            }
            $this->finalizeBackup($dest, $dir, $settings, $tg, $ownerId);

            return self::SUCCESS;
        }

        $cfg = (array) config("database.connections.{$driver}", []);
        $sqlTmp = $dir.DIRECTORY_SEPARATOR.'db-'.date('Y-m-d-His').'-'.bin2hex(random_bytes(3)).'.sql';
        $gzPath = $dir.DIRECTORY_SEPARATOR.'db-'.date('Y-m-d-His').'.sql.gz';

        if ($driver === 'pgsql') {
            try {
                $result = Process::timeout(300)
                    ->env(['PGPASSWORD' => (string) ($cfg['password'] ?? '')])
                    ->run([
                        'pg_dump',
                        '--host='.(string) ($cfg['host'] ?? '127.0.0.1'),
                        '--port='.(string) ($cfg['port'] ?? 5432),
                        '--username='.(string) ($cfg['username'] ?? 'postgres'),
                        '--no-password',
                        '--file='.$sqlTmp,
                        (string) ($cfg['database'] ?? ''),
                    ]);

                if (! $result->successful() || ! is_file($sqlTmp) || filesize($sqlTmp) === 0) {
                    $this->error('pg_dump failed: '.trim($result->errorOutput()));

                    return self::FAILURE;
                }

                $this->compressAndFinalize($sqlTmp, $gzPath, $dir, $settings, $tg, $ownerId);

                return self::SUCCESS;
            } finally {
                @unlink($sqlTmp);
            }
        }

        // MySQL / MariaDB via argument array (no shell injection) + temporary 0600 defaults-extra-file
        $cnfTmp = $dir.DIRECTORY_SEPARATOR.'.my-'.bin2hex(random_bytes(4)).'.cnf';
        $pass = str_replace(['\\', '"', "\r", "\n"], ['\\\\', '\\"', '', ''], (string) ($cfg['password'] ?? ''));

        file_put_contents($cnfTmp, "[client]\npassword=\"{$pass}\"\n");
        @chmod($cnfTmp, 0600);

        try {
            $result = Process::timeout(300)->run([
                'mysqldump',
                '--defaults-extra-file='.$cnfTmp,
                '--single-transaction',
                '--quick',
                '-h',
                (string) ($cfg['host'] ?? '127.0.0.1'),
                '-P',
                (string) ($cfg['port'] ?? 3306),
                '-u',
                (string) ($cfg['username'] ?? ''),
                '--result-file='.$sqlTmp,
                (string) ($cfg['database'] ?? ''),
            ]);

            if (! $result->successful() || ! is_file($sqlTmp) || filesize($sqlTmp) === 0) {
                $this->error('mysqldump failed (code '.$result->exitCode().'): '.trim($result->errorOutput()));

                return self::FAILURE;
            }

            $this->compressAndFinalize($sqlTmp, $gzPath, $dir, $settings, $tg, $ownerId);

            return self::SUCCESS;
        } finally {
            @unlink($cnfTmp);
            @unlink($sqlTmp);
        }
    }

    private function compressAndFinalize(string $sqlTmp, string $gzPath, string $dir, SettingService $settings, TelegramClient $tg, int $ownerId): void
    {
        $finalPath = $gzPath;
        if (function_exists('gzopen')) {
            $in = fopen($sqlTmp, 'rb');
            $gz = gzopen($gzPath, 'wb9');
            if ($in && $gz) {
                while (! feof($in)) {
                    gzwrite($gz, (string) fread($in, 65536));
                }
                fclose($in);
                gzclose($gz);
            }
        } else {
            // Never write uncompressed SQL bytes into a `.sql.gz` filename!
            $finalPath = preg_replace('/\.gz$/', '', $gzPath) ?: ($gzPath.'.sql');
            copy($sqlTmp, $finalPath);
        }

        $this->finalizeBackup($finalPath, $dir, $settings, $tg, $ownerId);
    }

    private function finalizeBackup(string $path, string $dir, SettingService $settings, TelegramClient $tg, int $ownerId): void
    {
        $settings->set('last_backup', (string) time());
        $this->pruneOldBackups($dir);
        $this->info("backup created: {$path}");

        if ($ownerId > 0 && is_file($path) && filesize($path) <= 45 * 1024 * 1024) {
            $tg->sendMultipart('sendDocument', [
                'chat_id' => $ownerId,
                'caption' => '💾 پشتیبان دیتابیس — '.app(JalaliDate::class)->formatDateTime(),
            ], 'document', $path);
        }
    }

    private function pruneOldBackups(string $dir): void
    {
        $retentionDays = max(1, (int) config('hajibot.backup.retention_days', 14));
        $cutoff = time() - ($retentionDays * 86400);

        $files = glob($dir.DIRECTORY_SEPARATOR.'db-*') ?: [];
        foreach ($files as $file) {
            if (is_file($file) && @filemtime($file) < $cutoff) {
                @unlink($file);
            }
        }
    }
}
