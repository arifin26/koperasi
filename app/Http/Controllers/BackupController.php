<?php

namespace App\Http\Controllers;

use Carbon\Carbon;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

class BackupController extends Controller
{
    private const DIR = 'backups';

    public function __construct()
    {
        $this->middleware('role:manager');
        $this->title = 'Backup Database';
    }

    public function index()
    {
        $disk = Storage::disk('local');

        $backups = collect($disk->files(self::DIR))
            ->filter(fn ($path) => str_ends_with($path, '.sql'))
            ->map(fn ($path) => [
                'name' => basename($path),
                'size' => $disk->size($path),
                'created_at' => Carbon::createFromTimestamp($disk->lastModified($path))
                    ->timezone('Asia/Jakarta'),
            ])
            ->sortByDesc('created_at')
            ->values();

        return view('pages.backup.index', [
            'title' => $this->title,
            'backups' => $backups,
            'totalSize' => $backups->sum('size'),
        ]);
    }

    public function store()
    {
        $db = config('database.connections.mysql');
        $file = 'backup-' . $db['database'] . '-' . now()->timezone('Asia/Jakarta')->format('Ymd-His') . '.sql';
        $path = storage_path('app/' . self::DIR . '/' . $file);

        Storage::disk('local')->makeDirectory(self::DIR);

        $base = [
            config('database.mysqldump_path'),
            '--host=' . $db['host'],
            '--port=' . $db['port'],
            '--user=' . $db['username'],
            '--single-transaction',
            '--default-character-set=utf8mb4',
            '--result-file=' . $path,
        ];

        // --set-gtid-purged=OFF: tanpa ini mysqldump menulis SET @@GLOBAL.GTID_PURGED dan
        // file gagal di-restore ke server yang GTID-nya aktif (ERROR 3546).
        // --no-tablespaces: user DB tanpa privilege PROCESS (mis. user 'koperasi' di docker).
        $mysqlOnly = ['--set-gtid-purged=OFF', '--no-tablespaces'];

        // Password lewat MYSQL_PWD, bukan argumen CLI: argumen terlihat di `ps` oleh semua user.
        $run = function (array $flags) use ($base, $db) {
            $process = new Process(
                array_merge($base, $flags, [$db['database']]),
                base_path(),
                ['MYSQL_PWD' => (string) $db['password']]
            );
            $process->setTimeout(600);
            $process->run();

            return $process;
        };

        $process = $run($mysqlOnly);

        // Klien MariaDB (paket default-mysql-client di Debian) tidak mengenal flag di atas.
        // shortcut: fallback membuang kedua flag sekaligus, bukan satu per satu --
        // perbaiki kalau ada server yang butuh --no-tablespaces tapi menolak --set-gtid-purged.
        if (! $process->isSuccessful()
            && preg_match('/unknown (option|variable)/i', $process->getErrorOutput())) {
            $process = $run([]);
        }

        if (! $process->isSuccessful() || ! is_file($path) || filesize($path) === 0) {
            @unlink($path);

            $reason = trim($process->getErrorOutput());
            if ($reason === '' || preg_match('/not found|No such file|cannot execute/i', $reason)) {
                $reason = 'mysqldump tidak ditemukan. Set MYSQLDUMP_PATH di file .env ke lokasi mysqldump.';
            }

            return back()->with('error', 'Backup gagal: ' . $reason);
        }

        return redirect()->route('backup.index')
            ->with('success', 'Backup berhasil dibuat: ' . $file)
            ->with('auto_download', $file);
    }

    public function download($file)
    {
        return Storage::disk('local')->download($this->resolve($file));
    }

    public function destroy($file)
    {
        $path = $this->resolve($file);
        Storage::disk('local')->delete($path);

        return redirect()->route('backup.index')
            ->with('success', 'File backup ' . basename($path) . ' berhasil dihapus.');
    }

    private function resolve(string $file): string
    {
        // basename() membuang komponen direktori sehingga ../ tidak bisa keluar dari folder backup.
        $path = self::DIR . '/' . basename($file);

        abort_unless(
            str_ends_with($path, '.sql') && Storage::disk('local')->exists($path),
            404
        );

        return $path;
    }
}
