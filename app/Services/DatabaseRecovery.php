<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PDO;
use RuntimeException;
use ZipArchive;

final class DatabaseRecovery
{
    private function folder(): string
    {
        $path = config('recovery.directory');
        File::ensureDirectoryExists($path, 0700);
        $root = realpath($path);
        if (! $root || str_starts_with(strtolower($root.DIRECTORY_SEPARATOR), strtolower(realpath(base_path()).DIRECTORY_SEPARATOR))) {
            throw new RuntimeException('Выберите папку вне проекта.');
        }

        return $root;
    }

    private function password(): string
    {
        $key = config('app.key');
        if (! $key) {
            throw new RuntimeException('Отсутствует ключ приложения.');
        }

        return hash_hmac('sha256', 'comolator/backup/v1', $key);
    }

    private function checked(string $file): PDO
    {
        if (! is_file($file) || filesize($file) === 0) {
            throw new RuntimeException('Пустой снимок.');
        }
        $db = new PDO('sqlite:'.$file);
        $db->exec('PRAGMA foreign_keys=ON');
        if ($db->query('PRAGMA integrity_check')->fetchColumn() !== 'ok' || $db->query('PRAGMA foreign_key_check')->fetch() !== false) {
            throw new RuntimeException('Нарушена целостность SQLite.');
        }
        $db->query('SELECT id FROM classrooms LIMIT 1');

        return $db;
    }

    public function backup(): string
    {
        $root = $this->folder();
        $date = now()->toDateString();
        $daily = "$root/daily-$date.zip";
        $temporary = $root.'/'.bin2hex(random_bytes(16));
        $snapshot = $temporary.'.sqlite';
        $archive = $temporary.'.zip';
        try {
            $source = DB::connection()->getPdo();
            $source->exec('VACUUM INTO '.$source->quote($snapshot));
            $db = $this->checked($snapshot);
            // Never retain a personal queue history in snapshots.
            $db->exec('PRAGMA secure_delete=ON; DELETE FROM active_queue_entries; UPDATE participants SET queue_notice=NULL, queue_revision=0; UPDATE classrooms SET queue_open=0; VACUUM');
            $db = null;
            $this->checked($snapshot);
            $zip = new ZipArchive;
            if ($zip->open($archive, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
                throw new RuntimeException('Ошибка создания архива.');
            }
            $files = ['database.sqlite' => $snapshot, '.env' => app()->environmentFilePath()];
            foreach (File::allFiles(storage_path('app/private')) as $file) {
                if (! $file->isLink() && $file->getFilename() !== '.gitignore') {
                    $files['private/'.str_replace('\\', '/', $file->getRelativePathname())] = $file->getPathname();
                }
            }
            $hashes = [];
            foreach ($files as $name => $file) {
                $hashes[$name] = hash_file('sha256', $file);
                if (! is_file($file) || ! $zip->addFile($file, $name) || ! $zip->setEncryptionName($name, ZipArchive::EM_AES_256, $this->password())) {
                    throw new RuntimeException('Не удалось зашифровать копию.');
                }
            }
            if (! $zip->close()) {
                throw new RuntimeException('Ошибка записи архива.');
            }
            if ($zip->open($archive, ZipArchive::RDONLY) !== true || ! $zip->setPassword($this->password())) {
                throw new RuntimeException('Архив не читается.');
            }
            foreach ($hashes as $name => $expected) {
                $stream = $zip->getStream($name);
                if (! $stream) {
                    throw new RuntimeException('Файл недоступен в копии.');
                }
                $hash = hash_init('sha256');
                hash_update_stream($hash, $stream);
                fclose($stream);
                if ($zip->statName($name)['encryption_method'] !== ZipArchive::EM_AES_256 || hash_final($hash) !== $expected) {
                    throw new RuntimeException('Ошибка проверки копии.');
                }
            }
            $zip->close();
            unset($zip);
            if (! rename($archive, $daily)) {
                throw new RuntimeException('Ошибка замены снимка.');
            }
            $weekly = $root.'/weekly-'.now()->format('o-W').'.zip';
            if (! file_exists($weekly)) {
                if (! copy($daily, $archive) || ! rename($archive, $weekly)) {
                    throw new RuntimeException('Ошибка недельной копии.');
                }
            }
            $oldest = now()->subDays(35)->getTimestamp();
            foreach (['daily' => 7, 'weekly' => 4] as $kind => $keep) {
                $files = glob("$root/$kind-*.zip") ?: [];
                $files = array_values(array_filter($files, fn ($f) => preg_match('/^(daily-\d{4}-\d{2}-\d{2}|weekly-\d{4}-\d{2})\.zip$/D', basename($f))));
                rsort($files);
                foreach (array_slice($files, 0, $keep) as $kept) {
                    $stamp = substr(basename($kept), strlen($kind) + 1, -4);
                    $date = $kind === 'weekly' ? substr($stamp, 0, 4).'-W'.substr($stamp, 5) : $stamp;
                    $oldest = min($oldest, (int) strtotime($date));
                }
                foreach (array_slice($files, $keep) as $old) {
                    unlink($old);
                }
            }

            foreach (glob(ArchiveRetention::ledger().'/*.deleted') ?: [] as $marker) {
                if (preg_match('/^[a-f0-9]{64}\.deleted$/D', basename($marker)) && ! is_link($marker) && filemtime($marker) < $oldest) {
                    unlink($marker);
                }
            }

            return $daily;
        } finally {
            unset($zip,$db);
            foreach ([$snapshot, $archive] as $tmp) {
                if (is_file($tmp)) {
                    unlink($tmp);
                }
            }
        }
    }

    public function restore(string $archive, string $destination): void
    {
        if (! is_file($archive)) {
            throw new RuntimeException('Копия не найдена.');
        }
        $zip = new ZipArchive;
        if ($zip->open($archive, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('Архив не читается.');
        }
        $zip->setPassword($this->password());
        $in = $zip->getStream('database.sqlite');
        if (! $in) {
            throw new RuntimeException('Не удалось открыть снимок. Проверьте ключ.');
        }
        if (file_exists($destination) || is_link($destination) || ! str_ends_with($destination, '.sqlite')) {
            throw new RuntimeException('Укажите новый файл .sqlite.');
        }
        $out = fopen($destination, 'xb');
        if (! $out) {
            throw new RuntimeException('Не удалось создать файл.');
        }
        try {
            $size = stream_copy_to_stream($in, $out);
            fclose($out);
            fclose($in);
            if ($size !== $zip->statName('database.sqlite')['size']) {
                throw new RuntimeException('Неполная копия.');
            }
            $db = $this->checked($destination);
            $db->beginTransaction();
            ArchiveRetention::replay($db);
            $db->commit();
            $db = null;
            $this->checked($destination);
        } catch (\Throwable $error) {
            unset($db);
            if (is_resource($out)) {
                fclose($out);
            }
            unlink($destination);
            throw $error;
        } finally {
            $zip->close();
        }
    }
}
