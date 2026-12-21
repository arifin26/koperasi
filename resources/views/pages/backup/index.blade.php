@extends('layouts.app')

@section('content')
<div class="row">
    <div class="col-md-4">
        <div class="info-box">
            <span class="info-box-icon bg-success elevation-1"><i class="fas fa-database"></i></span>
            <div class="info-box-content">
                <span class="info-box-text">Total Backup</span>
                <span class="info-box-number">{{ $backups->count() }} <small>file</small></span>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="info-box">
            <span class="info-box-icon bg-info elevation-1"><i class="fas fa-hdd"></i></span>
            <div class="info-box-content">
                <span class="info-box-text">Total Ukuran</span>
                <span class="info-box-number">{{ number_format($totalSize / 1024, 0, ',', '.') }} <small>KB</small></span>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="info-box">
            <span class="info-box-icon bg-warning elevation-1"><i class="fas fa-clock"></i></span>
            <div class="info-box-content">
                <span class="info-box-text">Backup Terakhir</span>
                <span class="info-box-number" style="font-size: 1rem;">
                    {{ $backups->isEmpty() ? 'Belum ada' : $backups->first()['created_at']->isoFormat('DD MMM Y HH:mm') }}
                </span>
            </div>
        </div>
    </div>
</div>

<div class="row">
    <div class="col-12">
        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h3 class="card-title">Riwayat Backup Database</h3>
                <form method="POST" action="{{ route('backup.store') }}" id="backup-form" class="ml-auto">
                    @csrf
                    <button type="submit" class="btn btn-success" id="backup-submit">
                        <i class="fas fa-plus-circle"></i> Buat Backup Sekarang
                    </button>
                </form>
            </div>
            <div class="card-body">
                <div class="alert alert-info">
                    <i class="fas fa-info-circle"></i>
                    File backup disimpan di <code>storage/app/backups</code> dan otomatis terunduh saat dibuat.
                    Proses <i>restore</i> dilakukan manual lewat <code>mysql</code> / phpMyAdmin.
                </div>

                <table class="table table-bordered table-striped" id="backup-table">
                    <thead>
                        <tr>
                            <th style="width: 50px;">No</th>
                            <th>Nama File</th>
                            <th style="width: 120px;">Ukuran</th>
                            <th style="width: 200px;">Tanggal Dibuat</th>
                            <th style="width: 180px;">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($backups as $i => $backup)
                        <tr>
                            <td>{{ $i + 1 }}</td>
                            <td><i class="fas fa-file-code text-muted"></i> {{ $backup['name'] }}</td>
                            <td>{{ number_format($backup['size'] / 1024, 0, ',', '.') }} KB</td>
                            <td data-order="{{ $backup['created_at']->timestamp }}">
                                {{ $backup['created_at']->isoFormat('DD MMMM Y HH:mm') }}
                            </td>
                            <td>
                                <a href="{{ route('backup.download', $backup['name']) }}" class="btn btn-info btn-xs px-2">
                                    <i class="fas fa-download"></i> Unduh
                                </a>
                                <form class="d-inline" method="POST" action="{{ route('backup.destroy', $backup['name']) }}">
                                    @method('DELETE')
                                    @csrf
                                    <button type="submit" class="btn btn-danger btn-xs px-2 delete-data">
                                        <i class="fas fa-trash"></i> Hapus
                                    </button>
                                </form>
                            </td>
                        </tr>
                        @empty
                        <tr>
                            <td colspan="5" class="text-center text-muted py-4">
                                Belum ada file backup. Klik <b>Buat Backup Sekarang</b> untuk membuat yang pertama.
                            </td>
                        </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
@endsection

@push('style')
    <!-- Datatable -->
    <link rel="stylesheet" href="https://cdn.datatables.net/1.10.23/css/dataTables.bootstrap4.min.css">
    <link rel="stylesheet" href="https://cdn.datatables.net/responsive/2.2.7/css/responsive.bootstrap4.min.css">
@endpush

@push('script')
    <!--Datatable-->
    <script src="https://cdn.datatables.net/1.10.23/js/jquery.dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/1.10.23/js/dataTables.bootstrap4.min.js"></script>
    <script src="https://cdn.datatables.net/responsive/2.2.7/js/dataTables.responsive.min.js"></script>
    <script src="https://cdn.datatables.net/responsive/2.2.7/js/responsive.bootstrap4.min.js"></script>

<script>
$(document).ready(function() {
    @if($backups->isNotEmpty())
    $('#backup-table').DataTable({
        order: [[3, 'desc']],
        pageLength: 10,
        columnDefs: [{targets: [0, 4], orderable: false}]
    });
    @endif

    // Dump bisa berjalan beberapa detik; cegah dobel-klik membuat dua file sekaligus.
    $('#backup-form').on('submit', function() {
        $('#backup-submit').prop('disabled', true)
            .html('<i class="fas fa-spinner fa-spin"></i> Memproses...');
    });

    @if(session('auto_download'))
    window.location = "{{ route('backup.download', session('auto_download')) }}";
    @endif
});
</script>
@endpush
