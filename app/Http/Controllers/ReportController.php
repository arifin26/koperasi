<?php

namespace App\Http\Controllers;

use App\Models\Deposit;
use App\Models\Customer;
use App\Models\FixedDeposit;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Yajra\DataTables\Facades\DataTables;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Exports\ReportExcelExporter;

class ReportController extends Controller
{
    /**
     * Laporan Transaksi Per Hari Ini (Masuk/Keluar)
     */
    public function dailyTransaction(Request $request)
    {
        $date = $request->date ?? date('Y-m-d');

        if ($request->ajax()) {
            $data = Deposit::with('customer')
                ->whereDate('created_at', $date)
                ->orderBy('created_at', 'asc');

            return DataTables::of($data)
                ->addIndexColumn()
                ->editColumn('created_at', function($row) {
                    $createdAt = Carbon::parse($row->created_at);
                    if ($createdAt->format('H:i:s') === '00:00:00' && $row->updated_at) {
                        return Carbon::parse($row->updated_at)->format('H:i');
                    }
                    return $createdAt->format('H:i');
                })
                ->editColumn('customer', function($row) {
                    return $row->customer ? $row->customer->name : '-';
                })
                ->editColumn('type', function($row) {
                    return ucfirst($row->type);
                })
                ->addColumn('masuk', function($row) {
                    if ($row->type !== 'penarikan') {
                        return 'Rp' . number_format($row->amount, 0, ',', '.');
                    }
                    return '-';
                })
                ->addColumn('keluar', function($row) {
                    if ($row->type === 'penarikan') {
                        return 'Rp' . number_format($row->amount, 0, ',', '.');
                    }
                    return '-';
                })
                ->addColumn('aksi', function($row) {
                    if (!$row->customer) {
                        return '-';
                    }
                    $code = $this->buildTransactionCode($row->id);
                    if ($row->type === 'penarikan') {
                        $url = route('transaction.withdrawal.passbook', $row);
                        $title = 'Penarikan ' . $code . ' - ' . ($row->customer->name ?? '');
                    } else {
                        $url = route('transaction.deposit.passbook', $row);
                        $title = 'Simpanan ' . $code . ' - ' . ($row->customer->name ?? '');
                    }
                    return '<button type="button" class="btn btn-info btn-xs px-2 print-passbook-btn" data-url="' . $url . '" data-title="' . $title . '"><i class="fas fa-book"></i> Cetak Buku</button>';
                })
                ->rawColumns(['aksi'])
                ->make(true);
        }

        // Summary
        $totalMasuk = Deposit::whereDate('created_at', $date)
            ->where('type', '!=', 'penarikan')
            ->sum('amount');
        $totalKeluar = Deposit::whereDate('created_at', $date)
            ->where('type', 'penarikan')
            ->sum('amount');

        return view('pages.report.daily-transaction', [
            'title' => 'Laporan Transaksi Harian',
            'date' => $date,
            'totalMasuk' => $totalMasuk,
            'totalKeluar' => $totalKeluar,
        ]);
    }

    public function dailyTransactionPrint(Request $request)
    {
        $date = $request->date ?? date('Y-m-d');

        $data = Deposit::with('customer')
            ->whereDate('created_at', $date)
            ->orderBy('created_at', 'asc')
            ->get();

        $totalMasuk = $data->where('type', '!=', 'penarikan')->sum('amount');
        $totalKeluar = $data->where('type', 'penarikan')->sum('amount');
        $manager = User::where('role', 'manager')->first();

        $pdf = PDF::loadView('pages.report.daily-transaction-print', [
            'title' => 'Laporan Transaksi Harian',
            'user' => auth()->user(),
            'date' => Carbon::parse($date)->isoFormat('dddd, D MMMM Y'),
            'dateRaw' => $date,
            'manager' => $manager,
            'data' => $data,
            'totalMasuk' => $totalMasuk,
            'totalKeluar' => $totalKeluar,
        ]);
        $pdf->setPaper('A4', 'portrait');

        $filename = $date . '_laporan_transaksi_harian_' . time() . '.pdf';
        return $pdf->download($filename);
    }

    /**
     * Rekap Saldo Simpanan per Nasabah
     */
    public function savingsRecap(Request $request)
    {
        if ($request->ajax()) {
            $statusFilter = $request->status ?? '';

            // Rentang tanggal: saldo per akhir rentang, transaksi di dalam rentang.
            [$startDate, $cutoffDate] = $this->resolveSavingsRecapRange(
                $request->tanggal_dari,
                $request->tanggal_sampai
            );

            // Handle detail mode - transaction breakdown
            if ($request->mode === 'detail') {
                if (!$startDate && !$cutoffDate) {
                    return DataTables::of(collect([]))->make(true);
                }

                $query = Deposit::with('customer')
                    ->when($startDate, fn($q) => $q->where('created_at', '>=', $startDate))
                    ->when($cutoffDate, fn($q) => $q->where('created_at', '<=', $cutoffDate))
                    ->when($statusFilter, function($q) use ($statusFilter) {
                        $q->whereHas('customer', function($sq) use ($statusFilter) {
                            $sq->where('status', $statusFilter);
                        });
                    })
                    ->orderBy('created_at', 'asc')
                    ->orderBy('id', 'asc');

                return DataTables::of($query)
                    ->addIndexColumn()
                    ->editColumn('created_at', function($row) {
                        return Carbon::parse($row->created_at)->isoFormat('DD MMM Y');
                    })
                    ->addColumn('nama_nasabah', function($row) {
                        return $row->customer ? $row->customer->name : '-';
                    })
                    ->addColumn('jenis_transaksi', function($row) {
                        return $row->type === 'penarikan' ? 'Penarikan' : 'Setoran';
                    })
                    ->addColumn('jumlah', function($row) {
                        return 'Rp ' . number_format($row->amount, 0, ',', '.');
                    })
                    ->addColumn('saldo_berjalan', function($row) {
                        return 'Rp ' . number_format($row->current_balance, 0, ',', '.');
                    })
                    ->addColumn('type_raw', function($row) {
                        return $row->type;
                    })
                    ->make(true);
            }

            // Query subquery untuk mendapatkan transaksi terakhir per nasabah secara kronologis (1 query)
            $latestDepositQuery = Deposit::select(
                'id',
                'customer_id',
                'current_balance',
                DB::raw('ROW_NUMBER() OVER (PARTITION BY customer_id ORDER BY created_at DESC, id DESC) as rn')
            )->when($cutoffDate, fn($q) => $q->where('created_at', '<=', $cutoffDate));

            $latestDepositSub = DB::table($latestDepositQuery, 'ranked_deposits')
                ->select('id', 'customer_id', 'current_balance')
                ->where('rn', 1);

            // Hitung total dana simpanan nasabah hasil filter aktif via JOIN tunggal
            $filteredTotalSaldo = Customer::when($statusFilter, fn($q) => $q->where('customers.status', $statusFilter))
                ->leftJoinSub($latestDepositSub, 'latest_deposit', fn($join) => $join->on('customers.id', '=', 'latest_deposit.customer_id'))
                ->sum('latest_deposit.current_balance') ?? 0;

            $query = Customer::select('customers.*', 'latest_deposit.current_balance as saldo_terakhir')
                ->when($statusFilter, fn($q) => $q->where('customers.status', $statusFilter))
                ->with('interestRate')
                ->leftJoinSub($latestDepositSub, 'latest_deposit', fn($join) => $join->on('customers.id', '=', 'latest_deposit.customer_id'))
                ->withCount(['deposits as total_transaksi' => function ($q) use ($startDate, $cutoffDate) {
                    if ($startDate) {
                        $q->where('created_at', '>=', $startDate);
                    }
                    if ($cutoffDate) {
                        $q->where('created_at', '<=', $cutoffDate);
                    }
                }]);

            $query->orderBy('customers.number', 'asc');

            return DataTables::of($query)
                ->addIndexColumn()
                ->addColumn('no_nasabah', fn($row) => $row->number ?? '-')
                ->addColumn('nik', fn($row) => $row->nik ?? '-')
                ->addColumn('nama_nasabah', fn($row) => $row->name)
                ->addColumn('alamat', fn($row) => $row->address ?? '-')
                ->addColumn('rate_bunga', fn($row) => ($row->interestRate->rate_percent ?? 0) . '%')
                ->addColumn('total_transaksi', fn($row) => ($row->total_transaksi ?? 0) . ' kali')
                ->addColumn('saldo_simpanan', function ($row) {
                    $saldo = $row->saldo_terakhir ?? 0;
                    return 'Rp ' . number_format($saldo, 0, ',', '.');
                })
                ->addColumn('bunga_bulanan', function ($row) {
                    $saldo = $row->saldo_terakhir ?? 0;
                    $rate = $row->interestRate->rate_percent ?? 0;
                    $bunga = floor($saldo * ($rate / 100) / 12);
                    return 'Rp ' . number_format($bunga, 0, ',', '.');
                })
                ->addColumn('saldo_raw', fn($row) => (int) ($row->saldo_terakhir ?? 0))
                ->addColumn('status_nasabah', function ($row) {
                    if ($row->status == 'blacklist') {
                        return '<span class="badge badge-danger">Blacklist</span>';
                    }
                    return '<span class="badge badge-success">Aktif</span>';
                })
                ->addColumn('aksi', function ($row) {
                    $detailBtn = '<a href="' . route('customer.show', $row) . '" class="btn btn-info btn-xs mr-1"><i class="fas fa-eye"></i> Detail</a>';
                    $passbookBtn = '<button type="button" class="btn btn-secondary btn-xs px-2 print-passbook-btn" data-type="bulk" data-url="' . route('customer.passbook', $row) . '" data-title="Buku Tabungan - ' . $row->name . ' (' . ($row->number ?? '') . ')"><i class="fas fa-book"></i> Cetak Buku</button>';
                    return $detailBtn . $passbookBtn;
                })
                ->with('filtered_total_saldo', $filteredTotalSaldo)
                ->with('filtered_total_saldo_formatted', number_format($filteredTotalSaldo, 0, ',', '.'))
                ->rawColumns(['status_nasabah', 'aksi'])
                ->make(true);
        }

        // Summary total saldo semua nasabah
        $latestDepositQuery = Deposit::select(
            'customer_id',
            'current_balance',
            DB::raw('ROW_NUMBER() OVER (PARTITION BY customer_id ORDER BY created_at DESC, id DESC) as rn')
        );

        $totalSaldo = DB::table($latestDepositQuery, 'ranked_deposits')
            ->where('rn', 1)
            ->sum('current_balance') ?? 0;

        $totalNasabah = Customer::count();
        $nasabahAktif = Customer::where('status', 'active')->count();

        return view('pages.report.savings-recap', [
            'title' => 'Rekap Simpanan Nasabah',
            'totalSaldo' => $totalSaldo,
            'totalNasabah' => $totalNasabah,
            'nasabahAktif' => $nasabahAktif,
        ]);
    }

    public function savingsRecapPrint(\App\Http\Requests\SavingsRecapPrintRequest $request)
    {
        $validated = $request->validated();
        $statusFilter = $validated['status'] ?? '';

        // Build report data
        $reportData = $this->buildSavingsRecapPrintData(
            $statusFilter,
            $validated['tanggal_dari'] ?? '',
            $validated['tanggal_sampai'] ?? ''
        );

        // Render the partial as HTML
        $html = view('pages.report.partials.savings-recap-print-content', $reportData)->render();

        return response()->json([
            'success' => true,
            'data' => [
                'html' => $html
            ]
        ]);
    }

    /**
     * Build print report data with filters
     */
    private function buildSavingsRecapPrintData(?string $statusFilter, ?string $tanggalDari, ?string $tanggalSampai): array
    {
        $statusFilter = $statusFilter ?? '';
        [$startDate, $cutoffDate] = $this->resolveSavingsRecapRange($tanggalDari, $tanggalSampai);
        $periodeLabel = $this->resolveSavingsRecapPeriodLabel($startDate, $cutoffDate);

        $latestDepositQuery = Deposit::select(
            'id',
            'customer_id',
            'current_balance',
            DB::raw('ROW_NUMBER() OVER (PARTITION BY customer_id ORDER BY created_at DESC, id DESC) as rn')
        )->when($cutoffDate, fn($q) => $q->where('created_at', '<=', $cutoffDate));

        $latestDepositSub = DB::table($latestDepositQuery, 'ranked_deposits')
            ->select('id', 'customer_id', 'current_balance')
            ->where('rn', 1);

        // Saldo dihitung per AKHIR rentang (saldo selalu posisi satu titik waktu),
        // sedangkan Jml Transaksi dibatasi DI DALAM rentang.
        $query = Customer::select('customers.*', 'latest_deposit.current_balance as saldo_terakhir')
            ->when($statusFilter, fn($q) => $q->where('customers.status', $statusFilter))
            ->with('interestRate')
            ->leftJoinSub($latestDepositSub, 'latest_deposit', fn($join) => $join->on('customers.id', '=', 'latest_deposit.customer_id'))
            ->withCount(['deposits as deposits_count' => function ($q) use ($startDate, $cutoffDate) {
                if ($startDate) {
                    $q->where('created_at', '>=', $startDate);
                }
                if ($cutoffDate) {
                    $q->where('created_at', '<=', $cutoffDate);
                }
            }]);

        $data = $query->orderBy('customers.number', 'asc')->get();

        $totalSaldo = 0;
        foreach ($data as $customer) {
            $saldo = $customer->saldo_terakhir ?? 0;
            $customer->last_deposit = (object) ['current_balance' => $saldo];
            $totalSaldo += $saldo;
        }

        $manager = User::where('role', 'manager')->first();

        return [
            'title' => 'Laporan Rekap Simpanan Nasabah',
            'user' => auth()->user(),
            'date' => Carbon::now()->isoFormat('dddd, D MMMM Y'),
            'manager' => $manager,
            'data' => $data,
            'totalSaldo' => $totalSaldo,
            'statusFilter' => $statusFilter,
            'periodeLabel' => $periodeLabel,
        ];
    }

    /**
     * Resolve cutoff date from string
     */
    private function resolveSavingsRecapCutoffDate(?string $tanggal): ?Carbon
    {
        if (!$tanggal || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal)) {
            return null;
        }
        return Carbon::parse($tanggal)->endOfDay();
    }

    /**
     * Rentang tanggal rekap simpanan -> [awal, akhir].
     *
     * Keduanya opsional: hanya tanggal akhir berarti "s.d. tanggal itu", hanya
     * tanggal awal berarti "sejak tanggal itu", kosong dua-duanya berarti semua
     * periode. Kalau terbalik, ditukar supaya laporan tidak kosong tanpa sebab.
     */
    private function resolveSavingsRecapRange(?string $dari, ?string $sampai): array
    {
        $start = $this->resolveSavingsRecapCutoffDate($dari)?->startOfDay();
        $end = $this->resolveSavingsRecapCutoffDate($sampai);

        if ($start && $end && $start->gt($end)) {
            [$start, $end] = [$end->copy()->startOfDay(), $start->copy()->endOfDay()];
        }

        return [$start, $end];
    }

    /**
     * Resolve period label for display
     */
    private function resolveSavingsRecapPeriodLabel(?Carbon $start, ?Carbon $end): string
    {
        if ($start && $end) {
            return $start->isoFormat('D MMMM Y') . ' s.d. ' . $end->isoFormat('D MMMM Y');
        }

        if ($end) {
            return 's.d. ' . $end->isoFormat('D MMMM Y');
        }

        if ($start) {
            return 'Sejak ' . $start->isoFormat('D MMMM Y');
        }

        return 'Semua Periode';
    }

    /**
     * Rekap Deposito per Nasabah
     */
    public function depositRecap(Request $request)
    {
        if ($request->ajax()) {
            $statusFilter = $request->status ?? '';
            $bulan = $request->bulan ?? '';
            $tahun = $request->tahun ?? '';

            $data = FixedDeposit::with('customer')
                ->select('fixed_deposits.*')
                ->when($statusFilter, fn($q) => $q->where('status', $statusFilter))
                ->when($bulan, fn($q) => $q->whereMonth('start_date', $bulan))
                ->when($tahun, fn($q) => $q->whereYear('start_date', $tahun))
                ->orderBy('account_number', 'asc');

            // Compute filter-aware totals
            // Tanpa filter status, jangan hitung yang sudah dicairkan / sudah diganti perpanjangan.
            $filteredRows = (clone $data)
                ->when(!$statusFilter, fn($q) => $q->holding())
                ->get(['amount', 'rate_percent']);
            $filteredTotalNominal = $filteredRows->sum('amount');
            $filteredTotalBunga = $filteredRows->sum(fn($row) => $row->monthly_interest);

            return DataTables::of($data)
                ->addIndexColumn()
                ->addColumn('no_deposito', fn($row) => $row->number ?? '-')
                ->addColumn('rekening_deposito', fn($row) => $row->account_number ?? '-')
                ->addColumn('nama_nasabah', fn($row) => $row->customer ? $row->customer->name : '-')
                ->editColumn('amount', fn($row) => 'Rp ' . number_format($row->amount, 0, ',', '.'))
                ->editColumn('rate_percent', fn($row) => $row->rate_percent . '%')
                ->addColumn('bunga_bulanan', fn($row) => 'Rp ' . number_format($row->monthly_interest, 0, ',', '.'))
                ->editColumn('start_date', fn($row) => Carbon::parse($row->start_date)->isoFormat('DD MMM Y'))
                ->editColumn('maturity_date', fn($row) => Carbon::parse($row->maturity_date)->isoFormat('DD MMM Y'))
                ->addColumn('status_label', fn($row) => $row->status_label)
                ->addColumn('days_until_maturity', function ($row) {
                    // Positif = hari tersisa, negatif = sudah lewat jatuh tempo
                    return (int) Carbon::today()->diffInDays(Carbon::parse($row->maturity_date), false);
                })
                ->addColumn('total_transaksi', function ($row) {
                    if (!$row->customer_id) {
                        return '0 baris';
                    }
                    $count = Deposit::where('customer_id', $row->customer_id)->count();
                    return $count . ' baris';
                })
                ->addColumn('aksi', function ($row) {
                    $btn = '<a href="' . route('fixed-deposit.show', $row) . '" class="btn btn-info btn-xs mr-1"><i class="fas fa-eye"></i> Detail</a>';
                    if ($row->customer) {
                        $btn .= '<button type="button" class="btn btn-secondary btn-xs px-2 mr-1 print-passbook-btn" data-type="bulk" data-url="' . route('customer.passbook', $row->customer) . '" data-title="Buku Tabungan - ' . $row->customer->name . ' (' . ($row->customer->number ?? '') . ')"><i class="fas fa-book"></i> Cetak Buku</button>';
                    }
                    $btn .= '<a href="' . route('fixed-deposit.edit', $row) . '" class="btn btn-primary btn-xs mr-1"><i class="fas fa-edit"></i> Edit</a>';
                    if (auth()->user()->role == 'manager') {
                        $btn .= '<form class="d-inline" method="POST" action="' . route('fixed-deposit.destroy', $row) . '">
                                    <input type="hidden" name="_method" value="DELETE">
                                    <input type="hidden" name="_token" value="' . csrf_token() . '" />
                                    <button type="submit" class="btn btn-danger btn-xs delete-data"><i class="fas fa-trash"></i> Hapus</button>
                                </form>';
                    }
                    return $btn;
                })
                ->with('filtered_total_nominal', $filteredTotalNominal)
                ->with('filtered_total_nominal_formatted', number_format($filteredTotalNominal, 0, ',', '.'))
                ->with('filtered_total_bunga', $filteredTotalBunga)
                ->with('filtered_total_bunga_formatted', number_format($filteredTotalBunga, 0, ',', '.'))
                ->rawColumns(['status_label', 'aksi'])
                ->make(true);
        }

        // Summary
        $totalDeposito = FixedDeposit::holding()->sum('amount');
        $totalAktif = FixedDeposit::where('status', 'active')->count();
        $totalJatuhTempo = FixedDeposit::where('status', 'matured')->count();
        $totalDicairkan = FixedDeposit::where('status', 'liquidated')->count();
        $nominalAktif = FixedDeposit::where('status', 'active')->sum('amount');

        return view('pages.report.deposit-recap', [
            'title' => 'Rekap Deposito',
            'totalDeposito' => $totalDeposito,
            'totalAktif' => $totalAktif,
            'totalJatuhTempo' => $totalJatuhTempo,
            'totalDicairkan' => $totalDicairkan,
            'nominalAktif' => $nominalAktif,
        ]);
    }

    public function depositRecapPrint(Request $request)
    {
        $statusFilter = $request->status ?? '';
        $bulan = $request->bulan ?? '';
        $tahun = $request->tahun ?? '';

        $data = FixedDeposit::with('customer')
            ->when($statusFilter, fn($q) => $q->where('status', $statusFilter))
            ->when($bulan, fn($q) => $q->whereMonth('start_date', $bulan))
            ->when($tahun, fn($q) => $q->whereYear('start_date', $tahun))
            ->orderBy('account_number', 'asc')
            ->get();

        $holdingIds = FixedDeposit::holding()->pluck('id')->flip();
        $totalRows = $statusFilter ? $data : $data->filter(fn($r) => $holdingIds->has($r->id));
        $totalNominal = $totalRows->sum('amount');
        $totalBunga = 0;
        foreach ($totalRows as $row) {
            $monthlyInterest = floor($row->amount * ($row->rate_percent / 100) / 12);
            $totalBunga += ($monthlyInterest * $row->tenor_months);
        }

        $periodeLabel = '';
        if ($bulan && $tahun) {
            $periodeLabel = Carbon::createFromDate($tahun, $bulan, 1)->isoFormat('MMMM Y');
        } elseif ($tahun) {
            $periodeLabel = 'Tahun ' . $tahun;
        } else {
            $periodeLabel = 'Semua Periode';
        }

        $manager = User::where('role', 'manager')->first();

        $pdf = PDF::loadView('pages.report.deposit-recap-print', [
            'title' => 'Laporan Rekap Deposito',
            'user' => auth()->user(),
            'date' => Carbon::now()->isoFormat('dddd, D MMMM Y'),
            'manager' => $manager,
            'data' => $data,
            'totalNominal' => $totalNominal,
            'totalBunga' => $totalBunga,
            'statusFilter' => $statusFilter,
            'periodeLabel' => $periodeLabel,
        ]);
        $pdf->setPaper('A4', 'portrait');

        $filename = date('Y-m-d') . '_laporan_rekap_deposito_' . time() . '.pdf';
        return $pdf->download($filename);
    }

    /**
     * Export Laporan Rekap Simpanan ke Excel (.xlsx)
     */
    public function savingsRecapExport(Request $request)
    {
        $statusFilter = $request->input('status', '');

        $reportData = $this->buildSavingsRecapPrintData(
            $statusFilter,
            $request->input('tanggal_dari', ''),
            $request->input('tanggal_sampai', '')
        );

        $meta = [
            'statusFilter' => $statusFilter,
            'periodeLabel' => $reportData['periodeLabel'] ?? 'Semua Tanggal',
            'timestamp' => Carbon::now()->isoFormat('D MMMM Y, HH:mm') . ' WIB',
            'userName' => auth()->user()->name ?? 'Petugas',
        ];

        return ReportExcelExporter::exportSavingsRecap($reportData['data'], $meta);
    }

    /**
     * Export Laporan Rekap Deposito ke Excel (.xlsx)
     */
    public function depositRecapExport(Request $request)
    {
        $statusFilter = $request->input('status', '');
        $bulan = $request->input('bulan', '');
        $tahun = $request->input('tahun', '');

        $data = FixedDeposit::with('customer')
            ->when($statusFilter, fn($q) => $q->where('status', $statusFilter))
            ->when($bulan, fn($q) => $q->whereMonth('start_date', $bulan))
            ->when($tahun, fn($q) => $q->whereYear('start_date', $tahun))
            ->orderBy('account_number', 'asc')
            ->get();

        $periodeLabel = '';
        if ($bulan && $tahun) {
            $periodeLabel = Carbon::createFromDate($tahun, $bulan, 1)->isoFormat('MMMM Y');
        } elseif ($tahun) {
            $periodeLabel = 'Tahun ' . $tahun;
        } else {
            $periodeLabel = 'Semua Periode';
        }

        $meta = [
            'statusFilter' => $statusFilter,
            'periodeLabel' => $periodeLabel,
            'timestamp' => Carbon::now()->isoFormat('D MMMM Y, HH:mm') . ' WIB',
            'userName' => auth()->user()->name ?? 'Petugas',
        ];

        return ReportExcelExporter::exportDepositRecap($data, $meta);
    }
}
