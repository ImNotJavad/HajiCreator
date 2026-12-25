<?php

namespace App\Console\Commands;

use App\Services\LegacyImporterService;
use Illuminate\Console\Command;
use PDO;

class ImportLegacyCommand extends Command
{
    protected $signature = 'hajibot:import-legacy
        {--driver=sqlite : sqlite | mysql}
        {--sqlite= : مسیر فایل sqlite قدیمی (برای driver=sqlite)}
        {--host=127.0.0.1 : هاست MySQL منبع}
        {--port=3306 : پورت MySQL منبع}
        {--database= : نام دیتابیس MySQL منبع}
        {--username=root : نام کاربری MySQL منبع}
        {--password= : رمز عبور MySQL منبع}
        {--source=v2 : v2 | haji | dlfile}
        {--table= : نام جدول منبع برای haji یا dlfile}';

    protected $description = 'انتقال امن داده‌های hajibot v2 و جداول قدیمی v1 (haji / dlfile) به دیتابیس لاراول';

    public function handle(LegacyImporterService $importer): int
    {
        $driver = (string) $this->option('driver');
        if ($driver === 'sqlite') {
            $file = (string) $this->option('sqlite');
            if ($file === '' || ! is_file($file)) {
                $this->error('❌ فایل SQLite یافت نشد.');

                return self::FAILURE;
            }
            $pdo = new PDO('sqlite:'.$file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        } else {
            $dsn = sprintf(
                'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
                (string) $this->option('host'),
                (string) $this->option('port'),
                (string) $this->option('database')
            );
            $pdo = new PDO($dsn, (string) $this->option('username'), (string) $this->option('password'), [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
        }

        $source = (string) $this->option('source');
        if ($source === 'v2') {
            $counts = $importer->importFromV2Pdo($pdo);
            foreach ($counts as $k => $v) {
                $this->line("  • {$k}: {$v}");
            }
            $this->info('✅ انتقال کامل از hajibot v2 انجام شد.');

            return self::SUCCESS;
        }

        if (in_array($source, ['haji', 'dlfile'], true)) {
            $table = (string) ($this->option('table') ?: ($source === 'haji' ? 'upload' : 'dlfile'));
            $res = $importer->importLegacyMediaTable($pdo, $source, $table);
            $this->info("✅ انتقال {$source} از جدول {$table}: واردشده={$res['imported']} | ردشده={$res['skipped']}");

            return self::SUCCESS;
        }

        $this->error('❌ مقدار --source باید یکی از v2، haji یا dlfile باشد.');

        return self::FAILURE;
    }
}
