<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Deposit;
use App\Models\FixedDeposit;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FixedDepositTest extends TestCase
{
    use RefreshDatabase;
    protected function setUp(): void
    {
        parent::setUp();
        \App\Models\InterestRate::create([
            'name' => 'Default',
            'type' => 'simpanan',
            'rate_percent' => 5,
            'effective_date' => '2026-01-01',
            'is_active' => true,
            'is_default' => true,
        ]);
    }

    public function test_editing_matured_fixed_deposit_with_future_maturity_reactivates_it()
    {
        [$user, $fixedDeposit] = $this->maturedDepositForUpdateTest();
        $startDate = Carbon::today();

        $this->actingAs($user)->put(route('fixed-deposit.update', $fixedDeposit), [
            'account_number' => 'DEP-UPDATE',
            'amount' => 10000000,
            'tenor_months' => 1,
            'rate_percent' => 6,
            'start_date' => $startDate->toDateString(),
        ])->assertRedirect(route('fixed-deposit.index'));

        $this->assertDatabaseHas('fixed_deposits', [
            'id' => $fixedDeposit->id,
            'status' => 'active',
            'matured_at' => null,
            'maturity_date' => $startDate->copy()->addMonth()->toDateTimeString(),
        ]);
    }

    public function test_editing_matured_fixed_deposit_with_maturity_today_keeps_it_matured()
    {
        [$user, $fixedDeposit] = $this->maturedDepositForUpdateTest();
        $startDate = Carbon::today()->subMonth();

        $this->actingAs($user)->put(route('fixed-deposit.update', $fixedDeposit), [
            'account_number' => 'DEP-UPDATE',
            'amount' => 10000000,
            'tenor_months' => 1,
            'rate_percent' => 6,
            'start_date' => $startDate->toDateString(),
        ])->assertRedirect(route('fixed-deposit.index'));

        $this->assertDatabaseHas('fixed_deposits', [
            'id' => $fixedDeposit->id,
            'status' => 'matured',
            'matured_at' => Carbon::yesterday()->toDateTimeString(),
            'maturity_date' => Carbon::today()->toDateTimeString(),
        ]);
    }

    private function maturedDepositForUpdateTest(): array
    {
        $user = User::create([
            'name' => 'Manager Test',
            'username' => 'managertest',
            'password' => bcrypt('password'),
            'role' => 'manager',
            'phone' => '08123456789',
        ]);
        $customer = Customer::create([
            'number' => 'NAS-UPDATE',
            'name' => 'Nasabah Test',
            'nik' => '3234567890123456',
            'address' => 'Jl. Test No. 3',
            'status' => 'active',
            'joined_at' => Carbon::now(),
        ]);
        $fixedDeposit = FixedDeposit::create([
            'number' => 'DEP-UPDATE-001',
            'account_number' => 'DEP-UPDATE',
            'customer_id' => $customer->id,
            'amount' => 10000000,
            'tenor_months' => 1,
            'rate_percent' => 6,
            'start_date' => Carbon::today()->subMonths(2),
            'maturity_date' => Carbon::yesterday(),
            'status' => 'matured',
            'matured_at' => Carbon::yesterday(),
            'created_by' => $user->id,
        ]);

        return [$user, $fixedDeposit];
    }


    public function test_fixed_deposit_detail_page_loads_successfully()
    {
        $user = User::create([
            'name' => 'Teller Test',
            'username' => 'tellertest',
            'password' => bcrypt('password'),
            'role' => 'teller',
            'phone' => '08123456789',
        ]);

        $customer = Customer::create([
            'number' => 'NAS-001',
            'name' => 'Nasabah Test',
            'nik' => '1234567890123456',
            'address' => 'Jl. Test No. 1',
            'status' => 'active',
            'joined_at' => Carbon::now(),
        ]);

        $fixedDeposit = FixedDeposit::create([
            'number' => 'DEP-202609-001',
            'account_number' => 'DEP-001',
            'customer_id' => $customer->id,
            'amount' => 10000000,
            'tenor_months' => 6,
            'rate_percent' => 6.0,
            'start_date' => Carbon::today(),
            'maturity_date' => Carbon::today()->addMonths(6),
            'status' => 'active',
            'notes' => 'Deposito test',
            'created_by' => $user->id,
        ]);

        $response = $this->actingAs($user)->get(route('fixed-deposit.show', $fixedDeposit));

        $response->assertStatus(200);
        $response->assertViewIs('pages.fixed-deposit.show');
        $response->assertSee('DEP-202609-001');
        $response->assertSee('Nasabah Test');
        $response->assertSee(route('fixed-deposit.receipt', $fixedDeposit));
        $response->assertSee(route('fixed-deposit.extend.form', $fixedDeposit));
        $response->assertSee(route('fixed-deposit.liquidate.form', $fixedDeposit));
    }

    public function test_matured_fixed_deposit_can_be_extended()
    {
        $user = User::create([
            'name' => 'Teller Test',
            'username' => 'tellertest',
            'password' => bcrypt('password'),
            'role' => 'teller',
            'phone' => '08123456789',
        ]);
        $customer = Customer::create([
            'number' => 'NAS-002',
            'name' => 'Nasabah Jatuh Tempo',
            'nik' => '2234567890123456',
            'address' => 'Jl. Test No. 2',
            'status' => 'active',
            'joined_at' => Carbon::now(),
        ]);
        $depositRate = \App\Models\InterestRate::create([
            'name' => 'Rate Deposito Test',
            'type' => 'deposito',
            'rate_percent' => 7,
            'effective_date' => Carbon::today()->toDateString(),
            'is_active' => true,
            'is_default' => false,
        ]);
        $oldMaturityDate = Carbon::create(2026, 11, 30);
        $fixedDeposit = FixedDeposit::create([
            'number' => 'DEP-202609-002',
            'account_number' => 'DEP-002',
            'customer_id' => $customer->id,
            'amount' => 10000000,
            'tenor_months' => 6,
            'rate_percent' => 6.0,
            'start_date' => Carbon::today()->subMonths(6),
            'maturity_date' => $oldMaturityDate,
            'status' => 'matured',
            'created_by' => $user->id,
        ]);

        $this->actingAs($user)
            ->get(route('fixed-deposit.show', $fixedDeposit))
            ->assertSee(route('fixed-deposit.extend.form', $fixedDeposit));
        $this->get(route('fixed-deposit.extend.form', $fixedDeposit))->assertOk();
        $this->post(route('fixed-deposit.extend', $fixedDeposit), [
            'tenor_months' => 3,
            'rate_percent' => 99,
        ])->assertSessionHasErrors('interest_rate_id');
        $this->post(route('fixed-deposit.extend', $fixedDeposit), [
            'tenor_months' => 3,
            'interest_rate_id' => $depositRate->id,
            'rate_percent' => 7,
        ])->assertRedirect(route('fixed-deposit.index'));

        $this->assertDatabaseHas('fixed_deposits', [
            'id' => $fixedDeposit->id,
            'status' => 'extended',
        ]);
        $this->assertDatabaseHas('fixed_deposits', [
            'customer_id' => $customer->id,
            'amount' => 10000000,
            'tenor_months' => 3,
            'interest_rate_id' => $depositRate->id,
            'rate_percent' => 7,
            'status' => 'active',
            'extended_from_id' => $fixedDeposit->id,
        ]);
        $renewedDeposit = FixedDeposit::where('extended_from_id', $fixedDeposit->id)->firstOrFail();
        $this->assertSame($oldMaturityDate->toDateString(), $renewedDeposit->start_date->toDateString());
        $this->assertSame($oldMaturityDate->copy()->addMonthsNoOverflow(3)->toDateString(), $renewedDeposit->maturity_date->toDateString());
        $this->put(route('fixed-deposit.update', $renewedDeposit), [
            'account_number' => 'DEP-002',
            'amount' => 10000000,
            'tenor_months' => 12,
            'rate_percent' => 7,
            'start_date' => Carbon::today()->toDateString(),
            'notes' => 'Perpanjangan test',
        ])->assertRedirect(route('fixed-deposit.index'));
    }

    public function test_matured_fixed_deposit_can_be_liquidated_without_penalty()
    {
        $user = User::create([
            'name' => 'Teller Matured',
            'username' => 'tellermatured',
            'password' => bcrypt('password'),
            'role' => 'teller',
            'phone' => '08123456781',
        ]);
        $customer = Customer::create([
            'number' => 'NAS-004',
            'name' => 'Nasabah Cair Tempo',
            'nik' => '4234567890123456',
            'address' => 'Jl. Test No. 4',
            'status' => 'active',
            'joined_at' => Carbon::now(),
        ]);
        $fixedDeposit = FixedDeposit::create([
            'number' => 'DEP-202609-004',
            'account_number' => 'DEP-004',
            'customer_id' => $customer->id,
            'amount' => 10000000,
            'tenor_months' => 6,
            'rate_percent' => 6,
            'start_date' => Carbon::today()->subMonths(6),
            'maturity_date' => Carbon::yesterday(),
            'status' => 'matured',
            'created_by' => $user->id,
        ]);

        $this->actingAs($user)
            ->get(route('fixed-deposit.liquidate.form', $fixedDeposit))
            ->assertOk()
            ->assertSee('Tidak ada penalti pencairan');
        $this->post(route('fixed-deposit.liquidate', $fixedDeposit))
            ->assertRedirect(route('fixed-deposit.index'));

        $this->assertDatabaseHas('fixed_deposits', ['id' => $fixedDeposit->id, 'status' => 'liquidated']);
        $this->assertDatabaseHas('deposits', [
            'customer_id' => $customer->id,
            'type' => 'simpanan',
            'amount' => 10000000,
        ]);
    }

    public function test_early_liquidation_has_no_penalty()
    {
        $user = User::create(['name' => 'T', 'username' => 'tearly', 'password' => bcrypt('password'), 'role' => 'teller', 'phone' => '08123456782']);
        $customer = Customer::create(['number' => 'NAS-005', 'name' => 'Cair Dini', 'nik' => '5234567890123456', 'address' => 'x', 'status' => 'active', 'joined_at' => Carbon::now()]);
        $fd = FixedDeposit::create([
            'number' => 'DEP-202609-005', 'account_number' => 'DEP-005', 'customer_id' => $customer->id,
            'amount' => 10000000, 'tenor_months' => 6, 'rate_percent' => 6,
            'start_date' => Carbon::today()->subMonth(), 'maturity_date' => Carbon::today()->addMonths(5),
            'status' => 'active', 'created_by' => $user->id,
        ]);

        $this->actingAs($user)->post(route('fixed-deposit.liquidate', $fd))->assertRedirect(route('fixed-deposit.index'));

        $this->assertDatabaseHas('deposits', ['customer_id' => $customer->id, 'type' => 'simpanan', 'amount' => 10000000]);
    }

    public function test_auto_renew_extends_matured_deposit_once_from_old_maturity_date()
    {
        $customer = Customer::create(['number' => 'NAS-006', 'name' => 'ARO', 'nik' => '6234567890123456', 'address' => 'x', 'status' => 'active', 'joined_at' => Carbon::now()]);
        $maturity = Carbon::today()->subDays(2);
        $fd = FixedDeposit::create([
            'number' => 'DEP-202609-006', 'account_number' => 'DEP-006', 'customer_id' => $customer->id,
            'amount' => 10000000, 'tenor_months' => 6, 'rate_percent' => 6,
            'start_date' => $maturity->copy()->subMonths(6), 'maturity_date' => $maturity,
            'status' => 'active', 'auto_renew' => true,
        ]);
        $service = new \App\Services\DepositInterestService();

        $this->assertSame(1, $service->processDepositInterest(null, null, true)['renewed_count']);
        $this->assertSame('active', $fd->fresh()->status);

        $service->processDepositInterest();
        $service->processDepositInterest();

        $this->assertSame('extended', $fd->fresh()->status);
        $new = FixedDeposit::where('extended_from_id', $fd->id)->sole();
        $this->assertSame($maturity->toDateString(), $new->start_date->toDateString());
        $this->assertSame($maturity->copy()->addMonths(6)->toDateString(), $new->maturity_date->toDateString());
        $this->assertTrue($new->auto_renew);
        $this->assertSame('DEP-006', $new->account_number);
    }

    public function test_auto_renew_skips_inactive_customer_and_non_aro_deposits()
    {
        $inactive = Customer::create(['number' => 'NAS-007', 'name' => 'Off', 'nik' => '7234567890123456', 'address' => 'x', 'status' => 'blacklist', 'joined_at' => Carbon::now()]);
        $active = Customer::create(['number' => 'NAS-008', 'name' => 'On', 'nik' => '8234567890123456', 'address' => 'x', 'status' => 'active', 'joined_at' => Carbon::now()]);
        foreach ([[$inactive, true, 'DEP-007'], [$active, false, 'DEP-008']] as [$c, $aro, $acc]) {
            FixedDeposit::create([
                'number' => 'DEP-202609-' . $acc, 'account_number' => $acc, 'customer_id' => $c->id,
                'amount' => 10000000, 'tenor_months' => 6, 'rate_percent' => 6,
                'start_date' => Carbon::today()->subMonths(6), 'maturity_date' => Carbon::yesterday(),
                'status' => 'active', 'auto_renew' => $aro,
            ]);
        }

        $this->assertSame(0, (new \App\Services\DepositInterestService())->processDepositInterest()['renewed_count']);
        $this->assertSame(0, FixedDeposit::whereNotNull('extended_from_id')->count());
    }

    public function test_fixed_deposit_numbers_are_allocated_sequentially()
    {
        \Illuminate\Support\Facades\DB::transaction(function () {
            $firstNumber = FixedDeposit::generateNumber();
            $secondNumber = FixedDeposit::generateNumber();

            $this->assertNotSame($firstNumber, $secondNumber);
            $this->assertSame((int) substr($secondNumber, -5), (int) substr($firstNumber, -5) + 1);
        });
    }

    public function test_trashed_deposit_cannot_be_restored_when_account_number_is_reused()
    {
        $user = User::create([
            'name' => 'Manager Test',
            'username' => 'managertest',
            'password' => bcrypt('password'),
            'role' => 'manager',
            'phone' => '08123456780',
        ]);
        $customer = Customer::create([
            'number' => 'NAS-RESTORE',
            'name' => 'Nasabah Restore',
            'nik' => '3234567890123456',
            'address' => 'Jl. Test No. 3',
            'status' => 'active',
            'joined_at' => Carbon::now(),
        ]);
        $trashedDeposit = FixedDeposit::create([
            'number' => 'DEP-202612-REST1',
            'account_number' => 'DEP-RESTORE',
            'customer_id' => $customer->id,
            'amount' => 10000000,
            'tenor_months' => 6,
            'rate_percent' => 6,
            'start_date' => Carbon::today()->subMonths(6),
            'maturity_date' => Carbon::yesterday(),
            'status' => 'matured',
        ]);
        $trashedDeposit->delete();
        FixedDeposit::create([
            'number' => 'DEP-202612-REST2',
            'account_number' => 'DEP-RESTORE',
            'customer_id' => $customer->id,
            'amount' => 10000000,
            'tenor_months' => 12,
            'rate_percent' => 7,
            'start_date' => Carbon::today(),
            'maturity_date' => Carbon::today()->addMonths(12),
            'status' => 'active',
        ]);

        $this->actingAs($user)
            ->post(route('trash.restore', ['module' => 'fixed_deposits', 'id' => $trashedDeposit->id]))
            ->assertSessionHas('error');

        $this->assertSoftDeleted('fixed_deposits', ['id' => $trashedDeposit->id]);
    }

    public function test_fixed_deposit_receipt_pdf_loads_successfully()
    {
        $user = User::create([
            'name' => 'Teller Test',
            'username' => 'tellertest2',
            'password' => bcrypt('password'),
            'role' => 'teller',
            'phone' => '08123456780',
        ]);

        $customer = Customer::create([
            'number' => 'NAS-003',
            'name' => 'Nasabah Tiga',
            'nik' => '1234567890123458',
            'address' => 'Jl. Test No. 3',
            'status' => 'active',
            'joined_at' => Carbon::now(),
        ]);

        $fixedDeposit = FixedDeposit::create([
            'number' => 'DEP-202609-003',
            'account_number' => 'DEP-003',
            'customer_id' => $customer->id,
            'amount' => 15000000,
            'tenor_months' => 3,
            'rate_percent' => 5.5,
            'start_date' => Carbon::today()->subMonths(3),
            'maturity_date' => Carbon::today(),
            'status' => 'active',
            'notes' => 'Deposito test 3',
            'created_by' => $user->id,
        ]);
        $receiptHtml = view('pages.fixed-deposit.receipt', [
            'fixed_deposit' => $fixedDeposit,
            'terbilang' => \App\Helpers\TerbilangHelper::make($fixedDeposit->amount),
        ])->render();
        $this->assertStringContainsString('Kediri, ' . now()->isoFormat('D MMMM Y'), $receiptHtml);

        $response = $this->actingAs($user)->get(route('fixed-deposit.receipt', $fixedDeposit));

        $response->assertStatus(200);
        $response->assertHeader('content-type', 'application/pdf');
    }

    public function test_rekap_deposito_detail_url_points_to_correct_route()
    {
        $user = User::create([
            'name' => 'Manager Test',
            'username' => 'managertest',
            'password' => bcrypt('password'),
            'role' => 'manager',
            'phone' => '08123456789',
        ]);

        $customer = Customer::create([
            'number' => 'NAS-002',
            'name' => 'Nasabah Dua',
            'nik' => '1234567890123457',
            'address' => 'Jl. Test No. 2',
            'status' => 'active',
            'joined_at' => Carbon::now(),
        ]);

        $fixedDeposit = FixedDeposit::create([
            'number' => 'DEP-202609-002',
            'account_number' => 'DEP-002',
            'customer_id' => $customer->id,
            'amount' => 20000000,
            'tenor_months' => 12,
            'rate_percent' => 7.0,
            'start_date' => Carbon::today(),
            'maturity_date' => Carbon::today()->addMonths(12),
            'status' => 'active',
            'notes' => 'Deposito test 2',
            'created_by' => $user->id,
        ]);

        $response = $this->actingAs($user)
            ->getJson(route('report.deposit-recap'), ['X-Requested-With' => 'XMLHttpRequest']);

        $response->assertStatus(200);
        $expectedUrl = route('fixed-deposit.show', $fixedDeposit);
        $this->assertStringContainsString($expectedUrl, stripslashes($response->getContent()));
    }

    public function test_customer_can_create_multiple_active_fixed_deposits()
    {
        $user = User::create([
            'name' => 'Teller Test Multiple',
            'username' => 'tellermultiple',
            'password' => bcrypt('password'),
            'role' => 'teller',
            'phone' => '08123456781',
        ]);

        $customer = Customer::create([
            'number' => 'NAS-004',
            'name' => 'Nasabah Multiple Deposito',
            'nik' => '1234567890123459',
            'address' => 'Jl. Test No. 4',
            'status' => 'active',
            'joined_at' => Carbon::now(),
        ]);

        Deposit::create([
            'customer_id' => $customer->id,
            'type' => 'pokok',
            'amount' => 500000,
            'created_by' => $user->id,
        ]);

        FixedDeposit::create([
            'number' => 'DEP-202610-001',
            'account_number' => 'DEP-001',
            'customer_id' => $customer->id,
            'amount' => 10000000,
            'tenor_months' => 6,
            'rate_percent' => 6.0,
            'start_date' => Carbon::today(),
            'maturity_date' => Carbon::today()->addMonths(6),
            'status' => 'active',
            'notes' => 'Deposito pertama',
            'created_by' => $user->id,
        ]);

        $response = $this->actingAs($user)->post(route('fixed-deposit.store'), [
            'customer_id' => $customer->id,
            'account_number' => 'DEP-002',
            'amount' => 5000000,
            'tenor_months' => 12,
            'rate_percent' => 6.5,
            'start_date' => Carbon::today()->format('Y-m-d'),
            'notes' => 'Deposito kedua',
        ]);

        $response->assertRedirect(route('fixed-deposit.index'));
        $response->assertSessionHasNoErrors();

        $this->assertEquals(
            2,
            FixedDeposit::where('customer_id', $customer->id)->where('status', 'active')->count()
        );
    }

    public function test_duplicate_deposit_account_number_is_rejected()
    {
        $user = User::create([
            'name' => 'Teller Test Duplicate',
            'username' => 'tellerduplicate',
            'password' => bcrypt('password'),
            'role' => 'teller',
            'phone' => '08123456782',
        ]);

        $customer = Customer::create([
            'number' => 'NAS-005',
            'name' => 'Nasabah Test Duplicate',
            'nik' => '1234567890123460',
            'address' => 'Jl. Test No. 5',
            'status' => 'active',
            'joined_at' => Carbon::now(),
        ]);

        Deposit::create([
            'customer_id' => $customer->id,
            'type' => 'pokok',
            'amount' => 500000,
            'created_by' => $user->id,
        ]);

        FixedDeposit::create([
            'number' => 'DEP-202610-002',
            'account_number' => 'DEP-EXISTING',
            'customer_id' => $customer->id,
            'amount' => 10000000,
            'tenor_months' => 6,
            'rate_percent' => 6.0,
            'start_date' => Carbon::today(),
            'maturity_date' => Carbon::today()->addMonths(6),
            'status' => 'active',
            'created_by' => $user->id,
        ]);

        $response = $this->actingAs($user)->post(route('fixed-deposit.store'), [
            'customer_id' => $customer->id,
            'account_number' => 'DEP-EXISTING',
            'amount' => 5000000,
            'tenor_months' => 12,
            'rate_percent' => 6.5,
            'start_date' => Carbon::today()->format('Y-m-d'),
        ]);

        $response->assertSessionHasErrors('account_number');
    }
}
