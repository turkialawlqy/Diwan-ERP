<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AttendanceRecord;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeAdjustment;
use App\Models\EmployeeLoan;
use App\Models\JobPosition;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Payroll;
use App\Models\PayrollItem;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * HR: overtime pricing and approval, payroll at scale, and the reversals and edits the module lacked.
 */
class HrGapsTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected int $sequence = 100;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Carbon::setTestNow('2026-06-15 10:00:00');
        $this->company = Company::factory()->create();
        app(AccountingSetupService::class)->provision($this->company);
        app(TenantManager::class)->setTenant($this->company);
        $this->actingAs($this->userWithRole($this->company));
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

    public function test_overtime_is_priced_from_the_wage_or_at_a_fixed_hourly_rate(): void
    {
        $employee = $this->employee();
        $special = $this->employee(['name' => 'فني', 'overtime_hourly_rate' => 50]);
        foreach ([$employee, $special] as $e) {
            EmployeeAdjustment::create(['employee_id' => $e->id, 'year' => 2026, 'month' => 6, 'type' => 'overtime_hours', 'amount' => 10]);
        }
        $overtime = fn (Employee $e) => app(PayrollCalculator::class)->calculate($e->fresh(), 2026, 6)['overtime'];

        // From the wage: (7,500 + half of 6,000) / 240 hours = 43.75 an hour; the employee's own rate plays no part.
        $this->assertSame([437.5, 437.5], [$overtime($employee), $overtime($special)]);

        // At a fixed rate: the company's 30 an hour, or the 50 written on the employee's file.
        $this->policy('hr.overtime', ['mode' => 'fixed', 'fixed_rate' => 30, 'requires_approval' => false]);
        $this->assertSame([300.0, 500.0], [$overtime($employee), $overtime($special)]);
        $this->assertSame('fixed', app(PayrollCalculator::class)->calculate($employee->fresh(), 2026, 6)['breakdown']['overtime_mode']);

        // The hourly wage plus a premium of a sum per hour: 7,500 / 240 = 31.25, and 10 on top.
        $this->policy('hr.overtime', ['mode' => 'premium_amount', 'premium_amount' => 10, 'fixed_rate' => 30, 'requires_approval' => false]);
        $this->assertSame([412.5, 412.5], [$overtime($employee), $overtime($special)]);

        // The setting is saved from the settings page.
        $this->put(route('hr.settings.update', 'hr.overtime'), ['value' => ['mode' => 'fixed', 'fixed_rate' => 42.5, 'requires_approval' => true]])->assertSessionHasNoErrors();
        app(TenantManager::class)->setTenant($this->company->fresh());
        $this->assertEquals(['mode' => 'fixed', 'premium_amount' => 0, 'fixed_rate' => 42.5, 'requires_approval' => true], CompanyPolicy::get('hr.overtime'));
        $this->put(route('hr.settings.update', 'hr.overtime'), ['value' => ['mode' => 'hourly']])->assertSessionHasErrors();
    }

    public function test_overtime_from_attendance_waits_for_approval_when_the_company_asks_for_it(): void
    {
        $employee = $this->employee();
        $day = AttendanceRecord::create(['employee_id' => $employee->id, 'date' => '2026-06-10', 'check_in' => '08:00', 'check_out' => '19:00', 'status' => 'present', 'worked_minutes' => 600, 'overtime_minutes' => 120]);
        $other = AttendanceRecord::create(['employee_id' => $employee->id, 'date' => '2026-06-11', 'check_in' => '08:00', 'check_out' => '18:00', 'status' => 'present', 'worked_minutes' => 540, 'overtime_minutes' => 60]);
        $calc = fn () => app(PayrollCalculator::class)->calculate($employee->fresh(), 2026, 6);

        // Not asked for: the three hours are paid as recorded (43.75 an hour).
        $this->assertSame(131.25, $calc()['overtime']);

        $this->policy('hr.overtime', ['mode' => 'premium', 'fixed_rate' => 0, 'requires_approval' => true]);
        $this->assertSame([0.0, 180], [$calc()['overtime'], $calc()['breakdown']['overtime_unapproved_minutes']]);

        // An hour and a half of the first day approved (never more than was worked); the second still waits.
        $this->post(route('hr.overtime.decide'), ['rows' => [['id' => $day->id, 'minutes' => 90]]])->assertSessionHasNoErrors();
        $this->assertSame([65.63, 90], [$calc()['overtime'], $calc()['breakdown']['overtime_unapproved_minutes']]);
        app(AttendanceService::class)->decideOvertime([$day->id => 999]);
        $this->assertSame(120, (int) $day->fresh()->overtime_approved_minutes);

        // Everything waiting in the month at once.
        $this->post(route('hr.overtime.decide'), ['all' => true, 'month' => '2026-06'])->assertSessionHasNoErrors();
        $this->assertSame(60, (int) $other->fresh()->overtime_approved_minutes);
        $this->assertSame(131.25, $calc()['overtime']);

        // A day recorded again with different hours is no longer the day that was approved.
        WorkShift::create(['name' => 'نهارية', 'start_time' => '08:00', 'end_time' => '17:00', 'break_minutes' => 60, 'grace_minutes' => 10, 'work_days' => [1, 2, 3, 4, 7], 'is_default' => true]);
        app(AttendanceService::class)->record($employee->fresh(), '2026-06-10', '08:00', '20:00');
        $this->assertSame([180, null], [(int) $day->fresh()->overtime_minutes, $day->fresh()->overtime_approved_minutes]);

        $this->get(route('hr.overtime.index', ['month' => '2026-06', 'status' => 'all']))->assertOk()
            ->assertInertia(fn ($page) => $page->component('HR/Overtime')->has('records.data', 2)->where('totals.worked', 240)->where('requiresApproval', true));

        // Decided overtime of a month already approved stays as paid.
        $payroll = app(PayrollService::class)->generate(2026, 6);
        app(PayrollService::class)->approve($payroll);
        $this->post(route('hr.overtime.decide'), ['rows' => [['id' => $other->id, 'minutes' => 0]]])->assertSessionHasErrors('date');
    }

    public function test_a_run_is_worked_out_in_a_few_queries_and_agrees_with_each_employee_on_his_own(): void
    {
        $employees = collect(range(1, 40))->map(fn ($i) => $this->employee(['name' => "موظف {$i}", 'basic_salary' => 4000 + $i * 100, 'gosi_registered' => $i % 2 === 0]));
        $unpaid = LeaveType::where('code', 'unpaid')->value('id');
        $sick = LeaveType::where('code', 'sick')->value('id');
        LeaveRequest::create(['employee_id' => $employees[0]->id, 'leave_type_id' => $unpaid, 'start_date' => '2026-06-07', 'end_date' => '2026-06-09', 'days' => 3, 'status' => 'approved']);
        LeaveRequest::create(['employee_id' => $employees[1]->id, 'leave_type_id' => $sick, 'start_date' => '2026-02-01', 'end_date' => '2026-03-10', 'days' => 38, 'status' => 'approved']);
        LeaveRequest::create(['employee_id' => $employees[1]->id, 'leave_type_id' => $sick, 'start_date' => '2026-06-01', 'end_date' => '2026-06-05', 'days' => 5, 'status' => 'approved']);
        AttendanceRecord::create(['employee_id' => $employees[2]->id, 'date' => '2026-06-03', 'status' => 'absent']);
        AttendanceRecord::create(['employee_id' => $employees[2]->id, 'date' => '2026-06-04', 'status' => 'present', 'overtime_minutes' => 90, 'late_minutes' => 20]);
        EmployeeAdjustment::create(['employee_id' => $employees[3]->id, 'year' => 2026, 'month' => 6, 'type' => 'bonus', 'amount' => 750]);
        EmployeeLoan::create(['employee_id' => $employees[4]->id, 'date' => '2026-05-01', 'amount' => 3000, 'monthly_installment' => 500, 'first_deduction_month' => '2026-06-01', 'status' => 'active']);

        DB::enableQueryLog();
        $payroll = app(PayrollService::class)->generate(2026, 6);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();
        // Some fifteen queries an employee before: six hundred for these forty.
        $this->assertLessThan(60, $queries, "{$queries} queries for 40 employees");
        $this->assertSame(40, $payroll->items()->count());

        $calculator = app(PayrollCalculator::class);
        foreach ($payroll->items()->get() as $item) {
            $alone = $calculator->calculate(Employee::with('departmentRef')->find($item->employee_id), 2026, 6);
            $this->assertSame([(float) $alone['gross_salary'], (float) $alone['net_salary']], [(float) $item->gross_salary, (float) $item->net_salary], "employee {$item->employee_id}");
            $this->assertEquals($alone['breakdown'], $item->breakdown, "employee {$item->employee_id}"); // 3.0 comes back from JSON as 3
        }
        $this->assertSame(round((float) $payroll->items()->sum('net_salary'), 2), (float) $payroll->fresh()->net_total);

        // The page carries a page of lines and the totals of all of them.
        $this->get(route('hr.payroll.show', ['payroll' => $payroll->id, 'per_page' => 10]))->assertOk()
            ->assertInertia(fn ($page) => $page->has('items.data', 10)->where('items.total', 40)->where('totals.lines', 40)->missing('payroll.items'));
        $this->get(route('hr.payroll.show', ['payroll' => $payroll->id, 'search' => 'موظف 17']))->assertInertia(fn ($page) => $page->has('items.data', 1));
        $this->get(route('hr.attendance.index', ['date' => '2026-06-04', 'per_page' => 10]))->assertOk()
            ->assertInertia(fn ($page) => $page->has('employees.data', 10)->where('employees.total', 40)->has('summary'));
    }

    public function test_an_adjustment_works_out_its_employee_only_and_a_draft_can_be_dropped(): void
    {
        $a = $this->employee();
        $b = $this->employee(['name' => 'سعد']);
        $payroll = app(PayrollService::class)->generate(2026, 6);
        $lineOfB = $payroll->items()->where('employee_id', $b->id)->value('id');

        $this->post(route('hr.payroll.adjustments.store', $payroll), ['employee_id' => $a->id, 'type' => 'bonus', 'amount' => 500])->assertSessionHasNoErrors();
        $this->assertSame(8000.0, (float) $payroll->items()->where('employee_id', $a->id)->value('net_salary'));
        $this->assertSame($lineOfB, $payroll->items()->where('employee_id', $b->id)->value('id')); // untouched
        $this->assertSame(15500.0, (float) $payroll->fresh()->net_total);

        $this->delete(route('hr.payroll.adjustments.destroy', [$payroll, EmployeeAdjustment::first()]))->assertSessionHasNoErrors();
        $this->assertSame(15000.0, (float) $payroll->fresh()->net_total);

        // The wrong month: the draft goes, and the month can be prepared again.
        $this->delete(route('hr.payroll.destroy', $payroll))->assertRedirect(route('hr.payroll.index'));
        $this->assertSame([0, 0], [Payroll::count(), PayrollItem::count()]);
        $again = app(PayrollService::class)->generate(2026, 6);
        app(PayrollService::class)->approve($again);
        $this->delete(route('hr.payroll.destroy', $again))->assertSessionHasErrors('payroll');
    }

    public function test_a_payment_recorded_by_mistake_is_undone_for_a_payroll_and_a_settlement(): void
    {
        $this->employee();
        $leaver = $this->employee(['name' => 'مغادر']);
        $service = app(PayrollService::class);
        $payroll = $service->generate(2026, 5);
        $service->approve($payroll);
        $service->pay($payroll->fresh(), null, '2026-05-31');
        $this->assertSame(0.0, $this->balance('salaries_payable'));

        $this->refused(fn () => $service->unapprove($payroll->fresh()), 'payroll'); // paid: the payment first
        $this->post(route('hr.payroll.unpay', $payroll))->assertSessionHasNoErrors();
        $this->assertSame(['approved', 15000.0], [$payroll->fresh()->status, abs($this->balance('salaries_payable'))]);
        $service->unapprove($payroll->fresh());
        $this->assertSame(['draft', 0.0], [$payroll->fresh()->status, $this->balance('salaries_payable')]);
        $service->deleteDraft($payroll->fresh());

        $finance = app(EmployeeFinanceService::class);
        $settlement = $finance->draftSettlement($leaver, ['termination_date' => '2026-06-10', 'reason' => 'termination']);
        $finance->approveSettlement($settlement);
        $due = abs($this->balance('salaries_payable'));
        $finance->paySettlement($settlement->fresh(), null, '2026-06-12');
        $this->assertSame(0.0, $this->balance('salaries_payable'));
        $this->post(route('hr.settlements.unpay', $settlement))->assertSessionHasNoErrors();
        $this->assertSame(['approved', $due], [$settlement->fresh()->status, abs($this->balance('salaries_payable'))]);
        $this->refused(fn () => $finance->unpaySettlement($settlement->fresh()), 'settlement');
    }

    public function test_a_loan_is_repaid_in_cash_rescheduled_or_cancelled(): void
    {
        $employee = $this->employee();
        $finance = app(EmployeeFinanceService::class);
        $loan = EmployeeLoan::create(['employee_id' => $employee->id, 'date' => '2026-06-01', 'amount' => 3000, 'monthly_installment' => 500, 'first_deduction_month' => '2026-07-01', 'status' => 'pending']);
        $finance->approveLoan($loan, null);
        $this->assertSame(3000.0, $this->balance('employee_advances'));

        $this->post(route('hr.loans.repay', $loan), ['amount' => 1000, 'date' => '2026-06-14'])->assertSessionHasNoErrors();
        $this->assertSame([1000.0, 'active', 2000.0], [(float) $loan->fresh()->repaid, $loan->fresh()->status, $this->balance('employee_advances')]);
        $this->post(route('hr.loans.repay', $loan), ['amount' => 2500, 'date' => '2026-06-14'])->assertSessionHasErrors('amount');

        $this->post(route('hr.loans.reschedule', $loan), ['monthly_installment' => 250, 'first_deduction_month' => '2026-08-01'])->assertSessionHasNoErrors();
        $this->assertSame([250.0, '2026-08-01'], [(float) $loan->fresh()->monthly_installment, $loan->fresh()->first_deduction_month->toDateString()]);
        $this->post(route('hr.loans.reschedule', $loan), ['monthly_installment' => 5000])->assertSessionHasErrors('monthly_installment');

        // Something was repaid: it is settled in cash, not cancelled.
        $this->post(route('hr.loans.cancel', $loan))->assertSessionHasErrors('loan');
        $finance->repayLoan($loan->fresh(), 2000, null, '2026-06-15');
        $this->assertSame(['settled', 0.0], [$loan->fresh()->status, $this->balance('employee_advances')]);

        // Paid out by mistake, nothing recovered: the payment is reversed.
        $wrong = EmployeeLoan::create(['employee_id' => $employee->id, 'date' => '2026-06-01', 'amount' => 800, 'monthly_installment' => 400, 'first_deduction_month' => '2026-07-01', 'status' => 'pending']);
        $finance->approveLoan($wrong, null);
        $this->post(route('hr.loans.cancel', $wrong))->assertSessionHasNoErrors();
        $this->assertSame(['cancelled', 0.0], [$wrong->fresh()->status, $this->balance('employee_advances')]);
        // A cancelled loan is not deducted from pay.
        $this->assertSame(0.0, (float) app(PayrollCalculator::class)->calculate($employee->fresh(), 2026, 7)['loan_deduction']);
    }

    public function test_titles_shifts_and_departments_are_edited_and_deleted_only_when_unused(): void
    {
        $position = JobPosition::create(['title' => 'محاسب']);
        $shift = WorkShift::create(['name' => 'نهارية', 'start_time' => '08:00', 'end_time' => '17:00', 'break_minutes' => 60, 'grace_minutes' => 10, 'work_days' => [1, 2, 3, 4, 7], 'is_default' => true]);
        $department = Department::create(['name' => 'المالية']);
        $this->employee(['position_id' => $position->id, 'shift_id' => $shift->id, 'department_id' => $department->id]);

        $this->put(route('hr.positions.update', $position), ['title' => 'محاسب أول', 'grade' => 'ب'])->assertSessionHasNoErrors();
        $this->assertSame(['محاسب أول', 'ب'], [$position->fresh()->title, $position->fresh()->grade]);
        $this->put(route('hr.shifts.update', $shift), ['name' => 'نهارية', 'start_time' => '07:30:00', 'end_time' => '16:30', 'break_minutes' => 30, 'grace_minutes' => 5, 'work_days' => [1, 2, 3, 4, 7], 'is_default' => true])->assertSessionHasNoErrors();
        $this->assertSame(['07:30', 30, true], [substr($shift->fresh()->start_time, 0, 5), (int) $shift->fresh()->break_minutes, (bool) $shift->fresh()->is_default]);

        // In use: kept.
        $this->delete(route('hr.positions.destroy', $position))->assertSessionHasErrors('position');
        $this->delete(route('hr.shifts.destroy', $shift))->assertSessionHasErrors('shift');
        $this->delete(route('hr.departments.destroy', $department))->assertSessionHasErrors('department');

        // Unused: removed.
        $spare = [JobPosition::create(['title' => 'زائد']), WorkShift::create(['name' => 'زائدة', 'start_time' => '09:00', 'end_time' => '12:00', 'break_minutes' => 0, 'grace_minutes' => 0, 'work_days' => [1]]), Department::create(['name' => 'زائدة'])];
        $this->delete(route('hr.positions.destroy', $spare[0]))->assertSessionHasNoErrors();
        $this->delete(route('hr.shifts.destroy', $spare[1]))->assertSessionHasNoErrors();
        $this->delete(route('hr.departments.destroy', $spare[2]))->assertSessionHasNoErrors();
        $this->assertSame([1, 1, 1], [JobPosition::count(), WorkShift::count(), Department::count()]);
    }

    public function test_leave_balance_above_the_carry_over_limit_is_dropped_at_the_end_of_each_year(): void
    {
        $employee = $this->employee(['hire_date' => '2024-01-01', 'annual_leave_days' => 21]);
        $leaves = app(LeaveService::class);

        $all = $leaves->balance($employee);
        $this->assertSame(0.0, $all['forfeited']); // no limit: everything carries over

        $this->policy('hr.annual_leave', ['days' => 21, 'senior_days' => 30, 'senior_after_years' => 5, 'carry_over_max' => 10]);
        $capped = $leaves->balance($employee);
        // Ten days came into 2026, plus what this year has earned so far.
        $expected = 10 + $leaves->accrued($employee, now()) - $leaves->accrued($employee, Carbon::parse('2025-12-31')->endOfDay());
        $this->assertEqualsWithDelta($expected, $capped['balance'], 0.02);
        $this->assertEqualsWithDelta($all['balance'] - $capped['balance'], $capped['forfeited'], 0.02);
        $this->assertGreaterThan(30, $capped['forfeited']);
    }
}
