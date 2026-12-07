<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AttendanceRecord;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\EmployeeLoan;
use App\Models\EmployeeShiftAssignment;
use App\Models\LeaveType;
use App\Models\Payroll;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\Accounting\AccountingSetupService;
use App\Services\Accounting\AccountMap;
use App\Services\HR\AttendanceService;
use App\Services\HR\EmployeeFinanceService;
use App\Services\HR\LeaveService;
use App\Services\HR\PayrollCalculator;
use App\Services\HR\PayrollService;
use App\Services\Settings\CompanyPolicy;
use App\Services\TenantManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * HR: payroll per branch and paid in parts, salary paid in advance, a settlement approval undone, shifts by date,
 * Ramadan hours, self attendance, the manager's word on leave, document tracking and the extra reports.
 */
class HrRemainingGapsTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected User $admin;

    protected int $sequence = 100;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Carbon::setTestNow('2026-06-15 10:00:00');
        $this->company = Company::factory()->create();
        app(AccountingSetupService::class)->provision($this->company);
        app(TenantManager::class)->setTenant($this->company);
        $this->actingAs($this->admin = $this->userWithRole($this->company));
        app(LeaveService::class)->ensureTypes($this->company);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        app(TenantManager::class)->forget();
        parent::tearDown();
    }

    protected function employee(array $attributes = []): Employee
    {
        return Employee::create(array_merge([
            'name' => 'أحمد', 'job_title' => 'محاسب', 'department' => 'المالية', 'hire_date' => '2020-01-01', 'nationality' => 'SA',
            'basic_salary' => 6000, 'housing_allowance' => 1500, 'transport_allowance' => 0, 'other_allowances' => 0, 'total_salary' => 7500,
            'status' => 'active', 'gosi_registered' => false, 'employee_number' => 'E'.(++$this->sequence),
        ], $attributes));
    }

    protected function policy(string $group, mixed $value): void
    {
        app(CompanyPolicy::class)->set($this->company->fresh(), $group, $value);
        app(TenantManager::class)->setTenant($this->company->fresh());
    }

    protected function balance(string $role): float
    {
        return round((float) Account::find(app(AccountMap::class)->id($role))->balance, 2);
    }

    protected function refused(callable $fn, ?string $key = null): void
    {
        try {
            $fn();
            $this->fail('expected a validation error');
        } catch (ValidationException $e) {
            $key ? $this->assertArrayHasKey($key, $e->errors()) : $this->assertNotEmpty($e->errors());
        }
    }

    public function test_a_month_is_paid_branch_by_branch_and_each_run_locks_its_own_employees(): void
    {
        $riyadh = Branch::create(['name_ar' => 'الرياض', 'code' => 'RUH', 'is_main' => true, 'is_active' => true]);
        $jeddah = Branch::create(['name_ar' => 'جدة', 'code' => 'JED', 'is_active' => true]);
        $a = $this->employee(['branch_id' => $riyadh->id]);
        $b = $this->employee(['name' => 'باسم', 'branch_id' => $jeddah->id]);
        $service = app(PayrollService::class);

        $this->post(route('hr.payroll.store'), ['year' => 2026, 'month' => 5, 'branch_id' => $riyadh->id])->assertSessionHasNoErrors();
        $run = Payroll::where('scope_branch_id', $riyadh->id)->firstOrFail();
        $this->assertSame([$a->id], $run->items()->pluck('employee_id')->all());

        // The month already has a branch run: no run for the whole company beside it, and no second run of the branch.
        $this->refused(fn () => $service->generate(2026, 5));
        $this->refused(fn () => $service->generate(2026, 5, null, $riyadh->id));
        $other = $service->generate(2026, 5, null, $jeddah->id);
        $this->assertSame([$b->id], $other->items()->pluck('employee_id')->all());

        // Approving one branch closes the month for its people only.
        $service->approve($run);
        $this->assertSame([true, false], [Payroll::closedFor(2026, 5, $a->id), Payroll::closedFor(2026, 5, $b->id)]);
        app(AttendanceService::class)->record($b, '2026-05-10', '08:00', '17:00');
        $this->refused(fn () => app(AttendanceService::class)->record($a, '2026-05-10', '08:00', '17:00'));
        $this->get(route('hr.payroll.index'))->assertOk();
    }

    public function test_a_run_is_paid_in_parts_and_the_payments_are_undone_together(): void
    {
        $this->employee();
        $this->employee(['name' => 'ثانٍ']);
        $service = app(PayrollService::class);
        $payroll = $service->generate(2026, 5);
        $service->approve($payroll);

        $this->post(route('hr.payroll.pay', $payroll), ['date' => '2026-05-28', 'amount' => 4000])->assertSessionHasNoErrors();
        $this->assertSame(['approved', 4000.0, 11000.0], [$payroll->fresh()->status, (float) $payroll->fresh()->paid_amount, abs($this->balance('salaries_payable'))]);
        $this->refused(fn () => $service->unapprove($payroll->fresh()), 'payroll'); // money went out: the payments first
        $this->refused(fn () => $service->pay($payroll->fresh(), null, '2026-05-30', 12000), 'amount');

        $service->pay($payroll->fresh(), null, '2026-05-31'); // the rest
        $this->assertSame(['paid', 15000.0, 0.0], [$payroll->fresh()->status, (float) $payroll->fresh()->paid_amount, $this->balance('salaries_payable')]);

        $service->unpay($payroll->fresh());
        $this->assertSame(['approved', 0.0, 15000.0], [$payroll->fresh()->status, (float) $payroll->fresh()->paid_amount, abs($this->balance('salaries_payable'))]);
        $this->get(route('hr.payroll.show', $payroll))->assertOk();
    }

    public function test_salary_paid_in_advance_comes_back_whole_from_the_month_s_pay(): void
    {
        $employee = $this->employee();
        $this->post(route('hr.loans.store'), ['employee_id' => $employee->id, 'kind' => 'salary_advance', 'date' => '2026-05-20', 'amount' => 5000, 'first_deduction_month' => '2026-06-01'])->assertSessionHasNoErrors();
        $advance = EmployeeLoan::firstOrFail();
        $this->assertSame(['salary_advance', 5000.0], [$advance->kind, (float) $advance->monthly_installment]);
        $advance->update(['status' => 'active']);
        EmployeeLoan::create(['employee_id' => $employee->id, 'date' => '2026-01-01', 'amount' => 6000, 'monthly_installment' => 500, 'first_deduction_month' => '2026-02-01', 'status' => 'active']);

        // 7,500 of pay: the 5,000 paid early comes back in full, beside the ordinary instalment.
        $result = app(PayrollCalculator::class)->calculate($employee->fresh(), 2026, 6);
        $this->assertSame(5000.0, (float) $result['breakdown']['salary_advance']);
        $this->assertSame(2000.0, (float) $result['net_salary']);
    }

    public function test_an_approved_settlement_is_undone_and_the_employee_returns_to_work(): void
    {
        $leaver = $this->employee(['name' => 'مغادر']);
        $loan = EmployeeLoan::create(['employee_id' => $leaver->id, 'date' => '2026-01-01', 'amount' => 3000, 'monthly_installment' => 500, 'repaid' => 1000, 'first_deduction_month' => '2026-02-01', 'status' => 'active']);
        $finance = app(EmployeeFinanceService::class);
        $settlement = $finance->draftSettlement($leaver, ['termination_date' => '2026-06-10', 'reason' => 'termination']);
        $finance->approveSettlement($settlement);
        $this->assertSame('terminated', $leaver->fresh()->status);
        $this->assertNotSame('active', $loan->fresh()->status);

        $this->post(route('hr.settlements.unapprove', $settlement))->assertSessionHasNoErrors();
        $this->assertSame(['draft', 'active', 'active', 1000.0, 0.0], [$settlement->fresh()->status, $leaver->fresh()->status, $loan->fresh()->status, (float) $loan->fresh()->repaid, $this->balance('salaries_payable')]);

        // Paid: its payment is cancelled first.
        $finance->approveSettlement($settlement->fresh());
        $finance->paySettlement($settlement->fresh(), null, '2026-06-12');
        $this->refused(fn () => $finance->unapproveSettlement($settlement->fresh()), 'settlement');
    }

    public function test_shifts_follow_the_date_and_ramadan_shortens_the_day(): void
    {
        $day = WorkShift::create(['name' => 'صباحية', 'start_time' => '08:00', 'end_time' => '17:00', 'break_minutes' => 60, 'grace_minutes' => 0, 'work_days' => [7, 1, 2, 3, 4, 5, 6], 'is_default' => true]);
        $evening = WorkShift::create(['name' => 'مسائية', 'start_time' => '14:00', 'end_time' => '23:00', 'break_minutes' => 60, 'grace_minutes' => 0, 'work_days' => [7, 1, 2, 3, 4, 5, 6]]);
        $department = Department::create(['name' => 'التشغيل']);
        $employee = $this->employee(['department_id' => $department->id, 'shift_id' => $day->id]);
        $attendance = app(AttendanceService::class);

        // A rotation for the whole department: a week of mornings, a week of evenings, and so on.
        $this->post(route('hr.shift-assignments.store'), ['department_id' => $department->id, 'shift_ids' => [$day->id, $evening->id], 'every_days' => 7, 'start_date' => '2026-07-01', 'end_date' => '2026-07-28'])->assertSessionHasNoErrors();
        $this->assertSame(4, EmployeeShiftAssignment::count());
        $shiftOn = fn (string $date) => $attendance->shiftFor($employee->fresh(), Carbon::parse($date))->id;
        $this->assertSame([$day->id, $evening->id, $day->id, $day->id], [$shiftOn('2026-07-03'), $shiftOn('2026-07-10'), $shiftOn('2026-07-16'), $shiftOn('2026-08-05')]);
        // In an evening week arriving at 14:00 is on time.
        $this->assertSame(0, (int) $attendance->record($employee, '2026-07-10', '14:00', '23:00')->late_minutes);
        $this->delete(route('hr.shift-assignments.destroy', EmployeeShiftAssignment::where('shift_id', $evening->id)->firstOrFail()))->assertSessionHasNoErrors();
        $this->assertSame($day->id, $shiftOn('2026-07-10'));
        $this->get(route('hr.organization'))->assertOk();

        // Ramadan: six hours a day; the same eight hours worked now carry two of overtime.
        $before = (int) $attendance->record($employee, '2026-06-01', '08:00', '17:00')->overtime_minutes;
        $this->put(route('hr.settings.update', 'hr.attendance'), ['value' => ['self_punch' => false, 'ramadan_start' => '2026-06-02', 'ramadan_end' => '2026-06-30', 'ramadan_hours' => 6]])->assertSessionHasNoErrors();
        app(TenantManager::class)->setTenant($this->company->fresh());
        $during = (int) $attendance->record($employee, '2026-06-03', '08:00', '17:00')->overtime_minutes;
        $this->assertSame([0, 120], [$before, $during]);
    }

    public function test_an_employee_clocks_in_and_out_himself_when_the_company_allows_it(): void
    {
        WorkShift::create(['name' => 'صباحية', 'start_time' => '08:00', 'end_time' => '17:00', 'break_minutes' => 60, 'grace_minutes' => 15, 'work_days' => [7, 1, 2, 3, 4, 5, 6], 'is_default' => true]);
        $employee = $this->employee(['user_id' => $this->admin->id]);

        $this->post(route('hr.me.punch'))->assertSessionHasErrors('punch');
        $this->policy('hr.attendance', ['self_punch' => true, 'ramadan_start' => null, 'ramadan_end' => null, 'ramadan_hours' => 6]);

        Carbon::setTestNow('2026-06-15 08:40:00');
        $this->post(route('hr.me.punch'))->assertSessionHasNoErrors();
        $record = AttendanceRecord::where('employee_id', $employee->id)->firstOrFail();
        $this->assertSame(['08:40', null, 'self'], [substr($record->check_in, 0, 5), $record->check_out, $record->source]);

        Carbon::setTestNow('2026-06-15 17:05:00');
        $this->post(route('hr.me.punch'))->assertSessionHasNoErrors();
        $record->refresh();
        $this->assertSame(['08:40', '17:05', 40, 1], [substr($record->check_in, 0, 5), substr($record->check_out, 0, 5), (int) $record->late_minutes, AttendanceRecord::count()]);
        $this->get(route('hr.me'))->assertOk();
    }

    public function test_leave_waits_for_the_manager_before_hr_when_the_company_asks_for_it(): void
    {
        $boss = $this->userWithRole($this->company);
        $manager = $this->employee(['name' => 'مدير', 'user_id' => $boss->id]);
        $employee = $this->employee(['manager_id' => $manager->id]);
        $orphan = $this->employee(['name' => 'بلا مدير']);
        $leaves = app(LeaveService::class);
        $type = LeaveType::where('pay_rule', 'full')->firstOrFail();
        $ask = fn (Employee $e, string $from, string $to) => $leaves->request($e, ['leave_type_id' => $type->id, 'start_date' => $from, 'end_date' => $to]);

        $this->policy('hr.leave_approval', ['manager_first' => true]);
        $request = $ask($employee, '2026-07-05', '2026-07-07');
        $this->assertSame($boss->id, $leaves->managerUserId($employee));
        $this->refused(fn () => $leaves->decide($request, true), 'leave'); // HR, before the manager
        $this->assertCount(1, $leaves->teamRequests($boss->id));
        $this->get(route('hr.leaves.index'))->assertOk();

        // Somebody else cannot answer for the manager; the manager can, from his own page.
        $this->post(route('hr.me.team-leaves.decide', $request), ['approve' => true])->assertForbidden();
        $this->actingAs($boss)->post(route('hr.me.team-leaves.decide', $request), ['approve' => true])->assertSessionHasNoErrors();
        $this->assertNotNull($request->fresh()->manager_approved_at);
        $this->assertCount(0, $leaves->teamRequests($boss->id));
        $this->actingAs($this->admin);
        $leaves->decide($request->fresh(), true);
        $this->assertSame('approved', $request->fresh()->status);

        // The manager's refusal ends the request; someone with no manager goes straight to HR.
        $second = $ask($employee, '2026-08-02', '2026-08-03');
        $leaves->managerDecide($second, $boss->id, false, 'ضغط عمل');
        $this->assertSame(['rejected', 'ضغط عمل'], [$second->fresh()->status, $second->fresh()->decision_note]);
        $leaves->decide($ask($orphan, '2026-07-05', '2026-07-06'), true);
        $this->assertSame(1, $orphan->leaveRequests()->where('status', 'approved')->count());
    }

    public function test_expiring_documents_and_the_other_reports_open_and_export(): void
    {
        $employee = $this->employee(['id_expiry' => '2026-07-01', 'passport_expiry' => '2028-01-01']);
        $this->post(route('hr.employees.documents.store', $employee), ['type' => 'exit_reentry_visa', 'number' => 'V-1', 'expiry_date' => '2026-06-25'])->assertSessionHasNoErrors();
        EmployeeDocument::create(['employee_id' => $employee->id, 'type' => 'medical_insurance', 'number' => 'M-1', 'expiry_date' => '2027-06-01']);
        EmployeeLoan::create(['employee_id' => $employee->id, 'date' => '2026-01-01', 'amount' => 3000, 'monthly_installment' => 500, 'repaid' => 1000, 'first_deduction_month' => '2026-02-01', 'status' => 'active']);
        app(AttendanceService::class)->record($employee, '2026-06-01', '08:00', '17:00');
        $service = app(PayrollService::class);
        $service->approve($service->generate(2026, 5));

        // Within 60 days: the visa and the residence permit, not the insurance of next year nor the passport.
        $this->get(route('hr.reports.documents'))->assertOk()->assertInertia(fn ($page) => $page->component('HR/Reports/Table')
            ->where('rows', fn ($rows) => collect($rows)->pluck('type')->all() === ['exit_reentry_visa', 'id_expiry'] && $rows[0]['days_left'] === 10));
        $this->get(route('hr.reports.documents', ['type' => 'medical_insurance', 'days' => 400]))->assertInertia(fn ($page) => $page->where('rows', fn ($rows) => count($rows) === 1));
        $this->get(route('hr.reports.payroll-summary', ['year' => 2026]))->assertInertia(fn ($page) => $page->where('rows', fn ($rows) => count($rows) === 1 && (float) $rows[0]['net'] === 7000.0));
        $this->get(route('hr.reports.leave-balances'))->assertInertia(fn ($page) => $page->where('rows', fn ($rows) => count($rows) === 1 && $rows[0]['balance'] > 0));
        $this->get(route('hr.reports.loans'))->assertInertia(fn ($page) => $page->where('rows', fn ($rows) => (float) $rows[0]['remaining'] === 1500.0));
        $this->get(route('hr.reports.attendance', ['month' => '2026-06']))->assertInertia(fn ($page) => $page->where('rows', fn ($rows) => $rows[0]['present'] === 1));
        $csv = $this->get(route('hr.reports.documents', ['export' => 'csv']));
        $csv->assertOk();
        $this->assertStringContainsString('exit_reentry_visa', $csv->streamedContent());
    }
}
