<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class FixedDeposit extends Model
{
    use HasFactory, SoftDeletes;

    protected $guarded = ['id'];

    protected $fillable = [
        'number',
        'account_number',
        'customer_id',
        'interest_rate_id',
        'amount',
        'tenor_months',
        'rate_percent',
        'start_date',
        'maturity_date',
        'status',
        'extended_from_id',
        'liquidated_at',
        'matured_at',
        'notes',
        'created_by',
        'updated_by',
        'validated_at',
        'validated_by',
        'auto_renew',
    ];

    protected $casts = [
        'auto_renew' => 'boolean',
        'start_date' => 'date',
        'maturity_date' => 'date',
        'liquidated_at' => 'datetime',
        'matured_at' => 'datetime',
        'validated_at' => 'datetime',
    ];

    // Deposito yang dananya masih ada: bukan yang sudah dicairkan, dan bukan induk
    // perpanjangan yang sudah punya deposito pengganti (kalau tidak, terhitung dua kali).
    public function scopeHolding($q)
    {
        return $q->where('status', '!=', 'liquidated')
            ->whereNotExists(function ($sub) {
                $sub->select(DB::raw(1))->from('fixed_deposits as child')
                    ->whereColumn('child.extended_from_id', 'fixed_deposits.id')
                    ->whereNull('child.deleted_at');
            });
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function interestRate()
    {
        return $this->belongsTo(InterestRate::class, 'interest_rate_id');
    }

    public function interestPayments()
    {
        return $this->hasMany(DepositInterestPayment::class);
    }

    public function extendedFrom()
    {
        return $this->belongsTo(FixedDeposit::class, 'extended_from_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function validator()
    {
        return $this->belongsTo(User::class, 'validated_by')->withTrashed();
    }

    public function getIsValidatedAttribute()
    {
        return !is_null($this->validated_at);
    }

    /**
     * Generate nomor deposito unik: DEP-YYYYMM-NNNNN
     */
    public static function generateNumber()
    {
        $period = date('Ym');
        $prefix = 'DEP-' . $period . '-';

        DB::table('fixed_deposit_number_sequences')->insertOrIgnore([
            'period' => $period,
            'last_sequence' => 0,
        ]);
        $sequence = DB::table('fixed_deposit_number_sequences')
            ->where('period', $period)
            ->lockForUpdate()
            ->first();

        $lastSequence = (int) $sequence->last_sequence;
        if ($lastSequence === 0) {
            $lastNumber = self::withTrashed()
                ->where('number', 'like', $prefix . '%')
                ->max('number');
            $lastSequence = $lastNumber ? (int) substr($lastNumber, -5) : 0;
        }

        $nextSequence = $lastSequence + 1;
        DB::table('fixed_deposit_number_sequences')
            ->where('period', $period)
            ->update(['last_sequence' => $nextSequence]);

        return $prefix . str_pad($nextSequence, 5, '0', STR_PAD_LEFT);
    }

    /**
     * Tandai deposito ini 'extended' dan buat deposito pengganti (pokok sama).
     * Pemanggil wajib sudah di dalam transaksi dan mengunci baris ini.
     * auto_renew diwariskan supaya rantai ARO berlanjut.
     */
    public function renew(int $tenorMonths, ?int $interestRateId, $ratePercent, Carbon $startDate, ?int $userId): self
    {
        $this->update(['status' => 'extended', 'updated_by' => $userId]);

        return self::create([
            'number' => self::generateNumber(),
            'account_number' => $this->account_number,
            'customer_id' => $this->customer_id,
            'amount' => $this->amount,
            'tenor_months' => $tenorMonths,
            'interest_rate_id' => $interestRateId,
            'rate_percent' => $ratePercent,
            'start_date' => $startDate,
            'maturity_date' => $startDate->copy()->addMonthsNoOverflow($tenorMonths),
            'status' => 'active',
            'auto_renew' => $this->auto_renew,
            'extended_from_id' => $this->id,
            'notes' => 'Perpanjangan dari ' . $this->print_number,
            'created_by' => $userId,
        ]);
    }

    /**
     * Hitung bunga bulanan: FLOOR(nominal * rate / 12)
     */
    public function getMonthlyInterestAttribute()
    {
        return (int) floor($this->amount * ($this->rate_percent / 100) / 12);
    }

    /**
     * Nomor yang dicetak di kwitansi/laporan: NO REKENING deposito
     * (mis. 211000261), bukan nomor internal DEP-YYYYMM-NNNNN.
     *
     * account_number nullable, jadi jatuh balik ke nomor internal supaya
     * cetakan tidak pernah kosong untuk data lama yang rekeningnya belum diisi.
     */
    public function getPrintNumberAttribute(): string
    {
        return $this->account_number ?: $this->number;
    }

    /**
     * Cek apakah sudah jatuh tempo
     */
    public function getIsMaturedAttribute()
    {
        return Carbon::today()->gte($this->maturity_date);
    }

    /**
     * Label status yang ramah user
     */
    public function getStatusLabelAttribute()
    {
        return match($this->status) {
            'active' => '<span class="badge badge-success">Aktif</span>',
            'matured' => '<span class="badge badge-warning">Jatuh Tempo</span>',
            'extended' => '<span class="badge badge-info">Diperpanjang</span>',
            'liquidated' => '<span class="badge badge-secondary">Dicairkan</span>',
            default => '<span class="badge badge-dark">-</span>',
        };
    }
}
