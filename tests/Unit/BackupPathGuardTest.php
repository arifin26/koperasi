<?php

namespace Tests\Unit;

use App\Http\Controllers\BackupController;
use Illuminate\Support\Facades\Storage;
use ReflectionMethod;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

/**
 * BackupController::resolve() adalah satu-satunya batas kepercayaan di modul backup:
 * nama file datang dari URL, lalu dipakai untuk membaca/menghapus file di disk.
 */
class BackupPathGuardTest extends TestCase
{
    private function resolve(string $file): string
    {
        $method = new ReflectionMethod(BackupController::class, 'resolve');
        $method->setAccessible(true);

        return $method->invoke(new BackupController(), $file);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::disk('local')->put('backups/backup-koperasi-20260101-000000.sql', '-- dump');
        Storage::disk('local')->put('rahasia.sql', '-- di luar folder backup');
    }

    /** @dataProvider namaFileBerbahaya */
    public function test_it_rejects_anything_outside_the_backup_folder(string $file)
    {
        $this->expectException(NotFoundHttpException::class);
        $this->resolve($file);
    }

    public function namaFileBerbahaya(): array
    {
        return [
            'naik dua level' => ['../../.env'],
            'naik satu level' => ['../.env'],
            'file di root storage' => ['../rahasia.sql'],
            'absolute path' => ['/etc/passwd'],
            'prefix folder palsu' => ['backups/../../.env'],
            'bukan .sql' => ['backup-koperasi-20260101-000000.txt'],
            'tidak ada' => ['tidak-ada.sql'],
            'kosong' => [''],
        ];
    }

    public function test_it_accepts_an_existing_backup_file()
    {
        $this->assertSame(
            'backups/backup-koperasi-20260101-000000.sql',
            $this->resolve('backup-koperasi-20260101-000000.sql')
        );
    }

    public function test_it_strips_directory_components_from_a_valid_name()
    {
        // basename() membuang prefix direktori apa pun sebelum dipakai.
        $this->assertSame(
            'backups/backup-koperasi-20260101-000000.sql',
            $this->resolve('../../backups/backup-koperasi-20260101-000000.sql')
        );
    }
}
