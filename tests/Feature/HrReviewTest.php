<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AttendanceRecord;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeAdjustment;
use App\Models\EmployeeLoan;
use App\Models\EmployeePayItem;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Nationality;
use App\Models\Payroll;
use App\Models\WorkShift;
use App\Services\Accounting\AccountingSetupService;
use App\Services\Accounting\AccountMap;
use App\Services\HR\AttendanceService;
use App\Services\HR\EmployeeFinanceService;
use App\Services\HR\LeaveService;
use App\Services\HR\PayrollCalculator;
use App\Services\HR\PayrollService;
use App\Services\Saas\AlertService;
use App\Services\Settings\CompanyPolicy;
use App\Services\TenantManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * HR manager review: payroll, leave, settlement and approval controls.
 */
class HrReviewTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected int $sequence = 100;

    protected function setUp(): void
    {
        parent::setUp();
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

    protected function balance(string $role): float
    {
        return round((float) Account::find(app(AccountMap::class)->id($role))->balance, 2);
    }

    protected function leave(Employee $employee, string $code, string $from, string $to, string $status = 'approved'): LeaveRequest
    {
        return LeaveRequest::create(['employee_id' => $employee->id, 'leave_type_id' => LeaveType::where('code', $code)->value('id'),
            'start_date' => $from, 'end_date' => $to, 'days' => Carbon::parse($from)->diffInDays(Carbon::parse($to)) + 1, 'status' => $status]);
    }

    // ------------------------------------------------------------------ H1

    public function test_final_settlement_and_payroll_never_pay_the_last_days_twice(): void
    {
        $leaver = $this->employee();
        $this->employee(['name' => 'باقٍ']);
        $finance = app(EmployeeFinanceService::class);

        $settlement = $finance->draftSettlement($leaver, ['termination_date' => '2026-06-15', 'reason' => 'termination', 'salary_days' => 15]);
        $this->assertSame(3750.0, (float) $settlement->salary_due); // 15 x 7500 / 30
        $finance->approveSettlement($settlement);

        $payroll = app(PayrollService::class)->generate(2026, 6);
        $this->assertSame([Employee::where('name', 'باقٍ')->value('id')], $payroll->items()->pluck('employee_id')->all());
    }

    public function test_settlement_refuses_salary_days_already_in_an_approved_payroll(): void
    {
        $leaver = $this->employee();
        $service = app(PayrollService::class);
        $service->approve($service->generate(2026, 6));

        $this->expectException(ValidationException::class);
        app(EmployeeFinanceService::class)->draftSettlement($leaver, ['termination_date' => '2026-06-30', 'reason' => 'termination', 'salary_days' => 30]);
    }

    public function test_absence_inside_approved_leave_is_not_deducted_twice(): void
    {
        $e = $this->employee();
        $this->leave($e, 'unpaid', '2026-06-08', '2026-06-09');
        foreach (['2026-06-08', '2026-06-09', '2026-06-10'] as $date) {
            AttendanceRecord::create(['employee_id' => $e->id, 'date' => $date, 'status' => 'absent']);
        }

        $pay = app(PayrollCalculator::class)->calculate($e, 2026, 6);
        // Two unpaid leave days + one real absence = three days at 250.
        $this->assertSame(1, $pay['breakdown']['absent_days']);
        $this->assertSame(750.0, $pay['absence_deduction']);
    }

    public function test_absence_never_takes_the_wage_below_nil(): void
    {
        $e = $this->employee(['hire_date' => '2026-06-20']);
        foreach (range(1, 30) as $day) {
            AttendanceRecord::create(['employee_id' => $e->id, 'date' => sprintf('2026-06-%02d', $day), 'status' => 'absent']);
        }

        $pay = app(PayrollCalculator::class)->calculate($e, 2026, 6);
        $this->assertSame(0.0, $pay['gross_salary']);
        $this->assertGreaterThanOrEqual(0.0, $pay['net_salary']);
    }

    public function test_nobody_approves_their_own_leave_or_loan(): void
    {
        $me = $this->employee(['user_id' => auth()->id()]);
        $leave = $this->leave($me, 'annual', '2026-07-01', '2026-07-03', 'pending');
        $this->post(route('hr.leaves.decide', $leave), ['approve' => true])->assertSessionHasErrors('approval');
        $this->assertSame('pending', $leave->fresh()->status);

        $loan = EmployeeLoan::create(['employee_id' => $me->id, 'date' => '2026-06-15', 'amount' => 1000, 'monthly_installment' => 500, 'first_deduction_month' => '2026-07-01', 'status' => 'pending']);
        $this->post(route('hr.loans.decide', $loan), ['approve' => true])->assertSessionHasErrors('approval');
        $this->post(route('hr.loans.decide', $loan), ['approve' => false])->assertSessionHasErrors('approval');
        $this->assertSame('pending', $loan->fresh()->status);

        // Someone else's request is fine.
        $other = $this->leave($this->employee(['name' => 'سالم']), 'annual', '2026-07-01', '2026-07-03', 'pending');
        $this->post(route('hr.leaves.decide', $other), ['approve' => true])->assertSessionHasNoErrors();
    }

    public function test_leave_balance_is_checked_again_at_approval(): void
    {
        $e = $this->employee(['hire_date' => '2026-01-01']); // ~10 days accrued by mid-July
        $leaves = app(LeaveService::class);
        $annual = LeaveType::where('code', 'annual')->value('id');
        $first = $leaves->request($e, ['leave_type_id' => $annual, 'start_date' => '2026-07-10', 'end_date' => '2026-07-15']);
        $second = $leaves->request($e, ['leave_type_id' => $annual, 'start_date' => '2026-07-20', 'end_date' => '2026-07-25']);

        $leaves->decide($first, true);
        $this->expectException(ValidationException::class);
        $leaves->decide($second, true);
    }

    public function test_a_fine_is_capped_at_five_days_wage(): void
    {
        $e = $this->employee();
        $payroll = app(PayrollService::class)->generate(2026, 6);

        // 7500 / 30 = 250 a day -> at most 1250 for one violation.
        $this->post(route('hr.payroll.adjustments.store', $payroll), ['employee_id' => $e->id, 'type' => 'penalty', 'amount' => 1300])->assertSessionHasErrors('amount');
        $this->post(route('hr.payroll.adjustments.store', $payroll), ['employee_id' => $e->id, 'type' => 'penalty', 'amount' => 1250])->assertSessionHasNoErrors();
        $this->post(route('hr.payroll.adjustments.store', $payroll), ['employee_id' => $e->id, 'type' => 'deduction', 'amount' => 1300])->assertSessionHasNoErrors();
    }

    public function test_final_settlement_closes_the_leavers_system_access(): void
    {
        $user = $this->userWithRole($this->company, 'employee');
        $e = $this->employee(['user_id' => $user->id]);
        $finance = app(EmployeeFinanceService::class);
        $finance->approveSettlement($finance->draftSettlement($e, ['termination_date' => '2026-06-15', 'reason' => 'resignation']));

        $this->assertSame('inactive', $user->fresh()->status);
    }

    public function test_long_unpaid_leave_is_not_service_for_the_gratuity(): void
    {
        $e = $this->employee(['hire_date' => '2021-06-15']);
        $finance = app(EmployeeFinanceService::class);
        $date = Carbon::parse('2026-06-15');
        $this->assertEqualsWithDelta(5.0, $finance->gratuity($e, $date, 'termination')['years'], 0.001);

        $this->leave($e, 'unpaid', '2024-01-01', '2024-01-10'); // 10 days: still service
        $this->assertEqualsWithDelta(5.0, $finance->gratuity($e, $date, 'termination')['years'], 0.001);

        $this->leave($e, 'unpaid', '2025-03-01', '2025-03-26'); // total 36 days: excluded
        $this->assertEqualsWithDelta(5 - 36 / 365, $finance->gratuity($e, $date, 'termination')['years'], 0.001);
    }

    // ------------------------------------------------------------------ H2

    public function test_unapproving_a_payroll_reverses_it_and_restores_loans(): void
    {
        $e = $this->employee();
        $loan = EmployeeLoan::create(['employee_id' => $e->id, 'date' => '2026-05-01', 'amount' => 1000, 'monthly_installment' => 400, 'first_deduction_month' => '2026-06-01', 'status' => 'active', 'repaid' => 0]);
        $service = app(PayrollService::class);
        $payroll = $service->generate(2026, 6);
        $service->approve($payroll);
        $this->assertSame(400.0, (float) $loan->fresh()->repaid);
        $this->assertGreaterThan(0, $this->balance('salaries_payable'));

        $this->post(route('hr.payroll.unapprove', $payroll))->assertSessionHasNoErrors();
        $this->assertSame('draft', $payroll->fresh()->status);
        $this->assertSame(0.0, (float) $loan->fresh()->repaid);
        $this->assertSame(0.0, $this->balance('salaries_payable'));

        // Approve again: the same instalment is recovered once.
        $service->approve($payroll->fresh());
        $this->assertSame(400.0, (float) $loan->fresh()->repaid);
    }

    public function test_a_paid_or_superseded_payroll_cannot_be_unapproved(): void
    {
        $this->employee();
        $service = app(PayrollService::class);
        $june = $service->generate(2026, 6);
        $service->approve($june);
        $july = $service->generate(2026, 7);
        $service->approve($july);

        $this->post(route('hr.payroll.unapprove', $june))->assertSessionHasErrors('payroll');
        $this->post(route('hr.payroll.unapprove', $july))->assertSessionHasNoErrors();
    }

    protected function employeeForm(array $overrides = []): array
    {
        return array_merge([
            'name' => 'خالد', 'nationality' => 'SA', 'id_type' => 'national_id', 'national_id' => '1098765432', 'job_title' => 'فني',
            'hire_date' => '2025-01-01', 'contract_type' => 'unlimited', 'basic_salary' => 5000, 'housing_allowance' => 1250, 'status' => 'active',
        ], $overrides);
    }

    public function test_employee_identity_and_iban_are_validated(): void
    {
        $this->post(route('hr.employees.store'), $this->employeeForm(['national_id' => '2098765432']))->assertSessionHasErrors('national_id');
        $this->post(route('hr.employees.store'), $this->employeeForm(['iban' => 'SA0480000000608010167519']))->assertSessionHasErrors('iban');
        $this->post(route('hr.employees.store'), $this->employeeForm(['iban' => 'SA03 8000 0000 6080 1016 7519']))->assertSessionHasNoErrors();
        $this->assertSame('SA0380000000608010167519', Employee::where('national_id', '1098765432')->value('iban'));
        // The same ID cannot be registered twice.
        $this->post(route('hr.employees.store'), $this->employeeForm(['name' => 'مكرر']))->assertSessionHasErrors('national_id');
        $this->post(route('hr.employees.store'), $this->employeeForm(['name' => 'مقيم', 'nationality' => 'IN', 'id_type' => 'iqama', 'national_id' => '2098765432']))->assertSessionHasNoErrors();
    }

    public function test_users_without_salary_access_neither_see_nor_wipe_salaries(): void
    {
        $e = $this->employee(['national_id' => '1011111111', 'id_type' => 'national_id', 'contract_type' => 'unlimited', 'iban' => 'SA0380000000608010167519']);
        $clerk = $this->userWithRole($this->company, 'employee');
        $this->givePermissions($clerk, ['hr.employees.view', 'hr.employees.edit']);
        $this->actingAs($clerk->fresh());

        $props = $this->get(route('hr.employees.edit', $e))->assertOk()->viewData('page')['props']['employee'];
        $this->assertArrayNotHasKey('basic_salary', $props);
        $this->assertArrayNotHasKey('iban', $props);

        $this->put(route('hr.employees.update', $e), $this->employeeForm(['name' => 'أحمد المحدث', 'national_id' => '1011111111', 'basic_salary' => 0, 'housing_allowance' => 0, 'iban' => '']))->assertSessionHasNoErrors();
        $e->refresh();
        $this->assertSame('أحمد المحدث', $e->name);
        $this->assertSame(6000.0, (float) $e->basic_salary);
        $this->assertSame('SA0380000000608010167519', $e->iban);

        $this->post(route('hr.employees.pay-items.store', $e), ['kind' => 'allowance', 'name' => 'بدل', 'amount' => 500])->assertForbidden();
    }

    public function test_status_cannot_jump_to_terminated_with_open_loans(): void
    {
        $e = $this->employee(['national_id' => '1011111112', 'id_type' => 'national_id', 'contract_type' => 'unlimited']);
        EmployeeLoan::create(['employee_id' => $e->id, 'date' => '2026-05-01', 'amount' => 1000, 'monthly_installment' => 400, 'first_deduction_month' => '2026-06-01', 'status' => 'active', 'repaid' => 0]);

        $this->put(route('hr.employees.update', $e), $this->employeeForm(['national_id' => '1011111112', 'status' => 'terminated', 'termination_date' => '2026-06-15']))->assertSessionHasErrors('status');
    }

    public function test_hr_alerts_for_contracts_probation_and_gosi_numbers(): void
    {
        $this->employee(['contract_type' => 'limited', 'contract_end' => '2026-07-20']);
        $this->employee(['probation_end' => '2026-06-20']);
        $this->employee(['gosi_registered' => true, 'gosi_number' => null]);

        $kinds = collect(app(AlertService::class)->collect())->pluck('kind')->all();
        $this->assertContains('contracts_ending', $kinds);
        $this->assertContains('probation_ending', $kinds);
        $this->assertContains('gosi_numbers', $kinds);
    }

    public function test_employee_withdraws_a_pending_request_and_sees_the_rejection_note(): void
    {
        $user = $this->userWithRole($this->company, 'employee');
        $me = $this->employee(['user_id' => $user->id]);
        $pending = $this->leave($me, 'annual', '2026-07-01', '2026-07-02', 'pending');
        $rejected = $this->leave($me, 'annual', '2026-08-01', '2026-08-02', 'pending');

        $this->post(route('hr.leaves.decide', $rejected), ['approve' => false, 'note' => 'ضغط العمل في أغسطس'])->assertSessionHasNoErrors();

        $this->actingAs($user);
        $this->post(route('hr.me.leaves.cancel', $pending))->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $pending->fresh()->status);
        $this->post(route('hr.me.leaves.cancel', $rejected))->assertStatus(422);

        $requests = collect($this->get(route('hr.me'))->assertOk()->viewData('page')['props']['leaveRequests']);
        $this->assertSame('ضغط العمل في أغسطس', $requests->firstWhere('id', $rejected->id)['decision_note']);

        $other = $this->leave($this->employee(['name' => 'غيري']), 'annual', '2026-07-05', '2026-07-06', 'pending');
        $this->post(route('hr.me.leaves.cancel', $other))->assertNotFound();
    }

    protected function givePermissions($user, array $permissions): void
    {
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->company->id);
        $user->givePermissionTo($permissions);
    }

    // ------------------------------------------------------------------ H3

    public function test_a_mid_month_raise_is_prorated_and_logged(): void
    {
        $e = $this->employee(['national_id' => '1022222222', 'id_type' => 'national_id', 'contract_type' => 'unlimited']);

        // From 16 June (30-day month): 15 days at 6000/1500, 15 days at 9000/1500.
        $this->put(route('hr.employees.update', $e), $this->employeeForm(['name' => 'أحمد', 'national_id' => '1022222222', 'basic_salary' => 9000, 'housing_allowance' => 1500,
            'salary_effective_date' => '2026-06-16', 'salary_change_reason' => 'ترقية']))->assertSessionHasNoErrors();
        $change = $e->salaryChanges()->first();
        $this->assertSame(6000.0, (float) $change->previous['basic_salary']);
        $this->assertSame('ترقية', $change->reason);

        $pay = app(PayrollCalculator::class)->calculate($e->fresh(), 2026, 6);
        $this->assertSame(7500.0, $pay['basic_salary']);
        $this->assertSame(1500.0, $pay['housing_allowance']);
        // May was entirely at the old pay; July entirely at the new one.
        $this->assertSame(6000.0, app(PayrollCalculator::class)->calculate($e->fresh(), 2026, 5)['basic_salary']);
        $this->assertSame(9000.0, app(PayrollCalculator::class)->calculate($e->fresh(), 2026, 7)['basic_salary']);
    }

    public function test_a_raise_cannot_take_effect_inside_an_approved_payroll(): void
    {
        $e = $this->employee(['national_id' => '1022222223', 'id_type' => 'national_id', 'contract_type' => 'unlimited']);
        $service = app(PayrollService::class);
        $service->approve($service->generate(2026, 6));

        $this->put(route('hr.employees.update', $e), $this->employeeForm(['national_id' => '1022222223', 'basic_salary' => 9000, 'housing_allowance' => 1500, 'salary_effective_date' => '2026-06-01']))
            ->assertSessionHasErrors('salary_effective_date');
        $this->put(route('hr.employees.update', $e), $this->employeeForm(['national_id' => '1022222223', 'basic_salary' => 9000, 'housing_allowance' => 1500, 'salary_effective_date' => '2026-07-01']))
            ->assertSessionHasNoErrors();
        $this->assertSame(9000.0, (float) $e->fresh()->basic_salary);
    }

    public function test_public_holidays_are_not_taken_from_annual_leave_nor_marked_absent(): void
    {
        $this->post(route('hr.holidays.store'), ['name' => 'عطلة عيد الأضحى', 'start_date' => '2026-05-26', 'end_date' => '2026-05-29'])->assertSessionHasNoErrors();
        $e = $this->employee();

        $leave = app(LeaveService::class)->request($e, ['leave_type_id' => LeaveType::where('code', 'annual')->value('id'), 'start_date' => '2026-05-24', 'end_date' => '2026-06-02']);
        $this->assertSame(6.0, (float) $leave->days); // 10 calendar days less 4 holiday days

        $record = app(AttendanceService::class)->record($e, '2026-05-27', null, null);
        $this->assertSame('holiday', $record->status);
    }

    public function test_lateness_is_deducted_only_when_the_policy_is_on(): void
    {
        $e = $this->employee();
        foreach (['2026-06-02', '2026-06-03'] as $day) {
            AttendanceRecord::create(['employee_id' => $e->id, 'date' => $day, 'status' => 'present', 'late_minutes' => 75]);
        }
        $calc = app(PayrollCalculator::class);
        $this->assertSame(0.0, $calc->calculate($e, 2026, 6)['absence_deduction']);

        app(CompanyPolicy::class)->set($this->company, 'hr.late_deduction', ['enabled' => true, 'monthly_grace_minutes' => 30]);
        $pay = $calc->calculate($e, 2026, 6);
        // 150 - 30 = 120 minutes at 7500 / (30 x 8 x 60) = 0.5208 a minute.
        $this->assertSame(120, $pay['breakdown']['late_deducted_minutes']);
        $this->assertSame(62.5, $pay['absence_deduction']);
    }

    public function test_date_columns_reach_the_browser_as_the_same_day(): void
    {
        config(['app.timezone' => 'Asia/Riyadh']);
        date_default_timezone_set('Asia/Riyadh');
        $leave = $this->leave($this->employee(), 'annual', '2026-07-01', '2026-07-03', 'pending');

        $array = LeaveRequest::find($leave->id)->toArray();
        $this->assertStringStartsWith('2026-07-01', $array['start_date']);
        $this->assertStringStartsWith('2026-07-03', $array['end_date']);
        $this->assertStringEndsWith('+03:00', $array['start_date']);
        $this->assertStringStartsWith('2026-07-01', auth()->user()->forceFill(['email_verified_at' => '2026-07-01 00:30:00'])->toArray()['email_verified_at']);
    }

    // ------------------------------------------------------------------ audit of December 2026

    public function test_a_payroll_made_in_one_branch_still_locks_its_month_in_every_other_branch(): void
    {
        $a = Branch::create(['name_ar' => 'أ', 'code' => 'A', 'is_main' => true, 'is_active' => true]);
        $b = Branch::create(['name_ar' => 'ب', 'code' => 'B', 'is_active' => true]);
        $employee = $this->employee();
        $this->post(route('context.branch'), ['branch_id' => $a->id]);
        $service = app(PayrollService::class);
        $payroll = $service->generate(2026, 5);
        $service->approve($payroll);

        // Working in the other branch: the run is still there, and its month is still closed.
        $this->post(route('context.branch'), ['branch_id' => $b->id]);
        $this->assertSame(1, Payroll::where('year', 2026)->where('month', 5)->count());
        $this->assertThrows(fn () => app(AttendanceService::class)->record($employee, '2026-05-10', '08:00', '16:00'), ValidationException::class);
        $leave = $this->leave($employee, 'unpaid', '2026-05-20', '2026-05-21', 'pending');
        $this->actingAs($this->userWithRole($this->company));
        $this->post(route('context.branch'), ['branch_id' => $b->id]);
        $this->assertThrows(fn () => app(LeaveService::class)->decide($leave, true), ValidationException::class);
        $this->get(route('hr.payroll.show', $payroll))->assertOk();
    }

    public function test_the_employee_share_of_gosi_never_makes_net_pay_negative(): void
    {
        $away = $this->employee(['basic_salary' => 10000, 'housing_allowance' => 2500, 'total_salary' => 12500, 'gosi_registered' => true]);
        $this->employee(['name' => 'حاضر']);
        $this->leave($away, 'unpaid', '2026-06-01', '2026-06-30');
        [$share, $employer] = app(PayrollCalculator::class)->gosi($away, 12500, 1.0, Carbon::parse('2026-06-30'));
        $this->assertGreaterThan(0, $share);

        $service = app(PayrollService::class);
        $payroll = $service->generate(2026, 6);
        $item = $payroll->items()->where('employee_id', $away->id)->firstOrFail();
        $this->assertSame([0.0, 0.0, 0.0], [(float) $item->gross_salary, (float) $item->net_salary, (float) $item->gosi_employee]);
        // The contribution is still owed in full: the employer carries the employee's share this month.
        $this->assertSame(round($share + $employer, 2), (float) $item->gosi_employer);
        $this->assertSame($share, (float) $item->breakdown['gosi_shortfall']);

        $service->approve($payroll);
        $this->assertSame(7500.0, abs($this->balance('salaries_payable')));
        $this->assertSame(round($share + $employer, 2), abs($this->balance('gosi_payable')));
    }

    public function test_approval_works_the_draft_out_again_and_stops_when_the_figures_changed(): void
    {
        $employee = $this->employee();
        $service = app(PayrollService::class);
        $payroll = $service->generate(2026, 6);
        // Something changed after the draft was calculated, and nobody pressed "recalculate".
        EmployeeAdjustment::create(['employee_id' => $employee->id, 'year' => 2026, 'month' => 6, 'type' => 'bonus', 'amount' => 500, 'description' => 'مكافأة']);

        try {
            $service->approve($payroll);
            $this->fail('the stale draft must not be approved unseen');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('payroll', $e->errors());
        }
        $this->assertSame('draft', $payroll->fresh()->status);
        $this->assertSame(8000.0, (float) $payroll->fresh()->net_total); // the new figures are kept for review

        $service->approve($payroll->fresh());
        $this->assertSame('approved', $payroll->fresh()->status);
        $this->assertSame(8000.0, abs($this->balance('salaries_payable')));
    }

    public function test_a_user_account_is_linked_to_one_file_and_only_by_people_who_see_salaries(): void
    {
        $chief = $this->employee(['name' => 'المدير']);
        $clerkFile = $this->employee(['name' => 'موظف شؤون']);
        $user = $this->userWithRole($this->company);
        $chief->update(['user_id' => $user->id]);
        $form = fn (Employee $e, array $more) => $more + ['name' => $e->name, 'nationality' => 'SA', 'id_type' => 'national_id', 'job_title' => 'محاسب', 'hire_date' => '2020-01-01', 'contract_type' => 'unlimited', 'status' => 'active'];

        // The same account on a second file is refused.
        $this->put(route('hr.employees.update', $clerkFile), $form($clerkFile, ['user_id' => $user->id]))->assertSessionHasErrors('user_id');

        // A clerk who edits employees but does not see salaries cannot point an account at a file.
        $clerk = $this->userWithRole($this->company);
        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId($this->company->id);
        $clerk->syncRoles([]);
        $clerk->givePermissionTo(['hr.employees.view', 'hr.employees.edit']);
        $registrar->forgetCachedPermissions();
        $this->actingAs($clerk->fresh());
        $this->put(route('hr.employees.update', $clerkFile), $form($clerkFile, ['user_id' => $clerk->id]))->assertSessionHasErrors('user_id');
        $this->assertNull($clerkFile->fresh()->user_id);
        // Everything else he may still change.
        $this->put(route('hr.employees.update', $clerkFile), $form($clerkFile, ['job_title' => 'أمين صندوق']))->assertSessionHasNoErrors();
        $this->assertSame('أمين صندوق', $clerkFile->fresh()->job_title);
    }

    public function test_night_shift_punches_keep_their_order_however_often_the_file_is_imported(): void
    {
        $night = WorkShift::create(['name' => 'ليلية', 'start_time' => '22:00', 'end_time' => '06:00', 'break_minutes' => 0, 'grace_minutes' => 10, 'work_days' => [1, 2, 3, 4, 7]]);
        $guard = $this->employee(['shift_id' => $night->id]);
        $late = $this->employee(['name' => 'متأخر', 'shift_id' => $night->id]);
        $file = "employee_number,date,check_in,check_out\n{$guard->employee_number},2026-06-08,22:00,06:00\n{$late->employee_number},2026-06-08,00:30,06:00";
        $attendance = app(AttendanceService::class);
        $attendance->import($file);
        $attendance->import($file); // the same file again

        $row = AttendanceRecord::where('employee_id', $guard->id)->firstOrFail();
        $this->assertSame(['22:00', '06:00', 480, 0, 0], [substr($row->check_in, 0, 5), substr($row->check_out, 0, 5), (int) $row->worked_minutes, (int) $row->overtime_minutes, (int) $row->late_minutes]);
        // In after midnight on a 22:00 shift: two and a half hours late, five and a half worked.
        $row = AttendanceRecord::where('employee_id', $late->id)->firstOrFail();
        $this->assertSame([330, 150, 0], [(int) $row->worked_minutes, (int) $row->late_minutes, (int) $row->overtime_minutes]);
    }

    public function test_ending_service_from_the_file_needs_its_date_and_coming_back_clears_it(): void
    {
        $employee = $this->employee();
        $this->employee(['name' => 'باقٍ']);
        $form = fn (array $more) => $more + ['name' => $employee->name, 'nationality' => 'SA', 'id_type' => 'national_id', 'job_title' => 'محاسب', 'hire_date' => '2020-01-01', 'contract_type' => 'unlimited',
            'basic_salary' => 6000, 'housing_allowance' => 1500, 'transport_allowance' => 0, 'other_allowances' => 0, 'annual_leave_days' => 21];

        $this->put(route('hr.employees.update', $employee), $form(['status' => 'terminated']))->assertSessionHasErrors('termination_date');
        $this->put(route('hr.employees.update', $employee), $form(['status' => 'terminated', 'termination_date' => '2026-06-10']))->assertSessionHasNoErrors();
        $this->assertSame(['terminated', '2026-06-10'], [$employee->fresh()->status, $employee->fresh()->termination_date->toDateString()]);
        // The leaver is paid for his ten days, not dropped from the month.
        $payroll = app(PayrollService::class)->generate(2026, 6);
        $this->assertSame(2500.0, (float) $payroll->items()->where('employee_id', $employee->id)->value('net_salary'));

        // Back in service: no leaving date is left behind to stop his pay.
        $this->put(route('hr.employees.update', $employee), $form(['status' => 'active']))->assertSessionHasNoErrors();
        $this->assertNull($employee->fresh()->termination_date);
        app(PayrollService::class)->recalculate($payroll);
        $this->assertSame(7500.0, (float) $payroll->items()->where('employee_id', $employee->id)->value('net_salary'));
    }

    // ------------------------------------------------------------------ audit of December 2026: medium findings

    public function test_the_yearly_allowance_of_a_leave_type_counts_waiting_requests_and_is_checked_at_approval(): void
    {
        $employee = $this->employee();
        $leaves = app(LeaveService::class);
        $type = LeaveType::where('code', 'paternity')->value('id'); // three days a year

        $leaves->request($employee, ['leave_type_id' => $type, 'start_date' => '2026-07-01', 'end_date' => '2026-07-02']);
        try {
            $leaves->request($employee, ['leave_type_id' => $type, 'start_date' => '2026-08-01', 'end_date' => '2026-08-02']);
            $this->fail('two waiting requests must not each fit the allowance on their own');
        } catch (ValidationException $e) {
            $this->assertNotEmpty($e->errors());
        }

        // Two requests filed before the rule (or imported) are both waiting: only the first is approved.
        $other = $this->employee(['name' => 'سعد']);
        $first = $this->leave($other, 'paternity', '2026-07-01', '2026-07-02', 'pending');
        $second = $this->leave($other, 'paternity', '2026-08-01', '2026-08-02', 'pending');
        $leaves->decide($first, true);
        try {
            $leaves->decide($second, true);
            $this->fail('the second approval goes past three days');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('leave', $e->errors());
        }
        $this->assertSame('pending', $second->fresh()->status);
    }

    public function test_half_a_day_without_pay_costs_half_a_day_and_a_whole_february_costs_the_whole_wage(): void
    {
        $employee = $this->employee();
        $half = $this->leave($employee, 'unpaid', '2026-06-08', '2026-06-08');
        $half->update(['days' => 0.5]);
        $this->assertSame(0.5, app(LeaveService::class)->daysInPeriod($employee, 'unpaid', Carbon::parse('2026-06-01'), Carbon::parse('2026-06-30')));
        // 7,500 less half a day (125).
        $this->assertSame(7375.0, (float) app(PayrollService::class)->generate(2026, 6)->items()->where('employee_id', $employee->id)->value('net_salary'));

        // Away without pay for the 28 days of February: nothing is paid (not two days' wage).
        $away = $this->employee(['name' => 'غائب']);
        $this->leave($away, 'unpaid', '2026-02-01', '2026-02-28');
        $this->assertSame(0.0, (float) app(PayrollService::class)->generate(2026, 2)->items()->where('employee_id', $away->id)->value('net_salary'));
    }

    public function test_an_approved_leave_is_cut_short_or_cancelled_until_its_month_is_paid(): void
    {
        $employee = $this->employee();
        $leaves = app(LeaveService::class);
        $leave = $this->leave($employee, 'annual', '2026-06-21', '2026-06-30');
        $before = $leaves->balance($employee)['remaining'] ?? null;

        // Back at work on the 25th: four days were taken.
        $leaves->endEarly($leave, '2026-06-25', 'عاد مبكرًا');
        $this->assertSame(['approved', '2026-06-24', 4.0], [$leave->fresh()->status, $leave->fresh()->end_date->toDateString(), (float) $leave->fresh()->days]);
        if ($before !== null) {
            $this->assertSame(round($before + 6, 2), round($leaves->balance($employee)['remaining'], 2));
        }
        // A date after the leave shortens nothing.
        try {
            $leaves->endEarly($leave->fresh(), '2026-07-05');
            $this->fail('nothing to shorten');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('return_date', $e->errors());
        }

        // Once June is approved the leave inside it stays as paid.
        $payroll = app(PayrollService::class)->generate(2026, 6);
        app(PayrollService::class)->approve($payroll);
        try {
            $leaves->endEarly($leave->fresh(), null);
            $this->fail('the month is paid');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('leave', $e->errors());
        }
        app(PayrollService::class)->unapprove($payroll->fresh());
        $this->post(route('hr.leaves.end', $leave), [])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $leave->fresh()->status);
        // Only an approved leave is ended this way.
        $this->post(route('hr.leaves.end', $leave), [])->assertSessionHasErrors('leave');
    }

    public function test_salaries_stay_off_the_loans_page_and_the_bank_file_waits_for_approval(): void
    {
        $this->withoutVite();
        $this->employee();
        $this->get(route('hr.loans.index'))->assertOk()->assertInertia(fn ($page) => $page->has('employees.0.name')->missing('employees.0.total_salary'));

        $payroll = app(PayrollService::class)->generate(2026, 6);
        $this->get(route('hr.payroll.wps', $payroll))->assertSessionHasErrors('wps');
    }

    public function test_the_end_of_service_wage_includes_the_recurring_allowances_of_the_file(): void
    {
        $employee = $this->employee();
        EmployeePayItem::create(['employee_id' => $employee->id, 'kind' => 'allowance', 'name' => 'بدل طبيعة عمل', 'amount' => 500]);
        EmployeePayItem::create(['employee_id' => $employee->id, 'kind' => 'allowance', 'name' => 'بدل منتهٍ', 'amount' => 300, 'end_date' => '2026-01-31']);
        EmployeePayItem::create(['employee_id' => $employee->id, 'kind' => 'deduction', 'name' => 'استقطاع', 'amount' => 200]);

        $this->assertSame(8000.0, app(EmployeeFinanceService::class)->gratuity($employee, Carbon::parse('2026-06-15'), 'termination')['wage']);
    }

    public function test_a_department_gets_its_manager_from_the_organization_page(): void
    {
        $head = $this->employee(['name' => 'رئيس القسم']);
        $department = Department::create(['name' => 'المالية']);
        $section = Department::create(['name' => 'الخزينة', 'parent_id' => $department->id]);

        $this->put(route('hr.departments.update', $department), ['name' => 'الإدارة المالية', 'manager_employee_id' => $head->id])->assertSessionHasNoErrors();
        $this->assertSame(['الإدارة المالية', $head->id], [$department->fresh()->name, $department->fresh()->manager_employee_id]);
        // Never under itself or under one of its own sections.
        $this->put(route('hr.departments.update', $department), ['name' => 'الإدارة المالية', 'parent_id' => $section->id])->assertSessionHasErrors('parent_id');
        $this->post(route('hr.departments.store'), ['name' => 'التشغيل', 'manager_employee_id' => $head->id])->assertSessionHasNoErrors();
        $this->assertSame($head->id, Department::where('name', 'التشغيل')->value('manager_employee_id'));
    }

    public function test_an_attendance_file_with_bad_cells_reports_them_and_reads_dates_day_first(): void
    {
        $employee = $this->employee();
        $n = $employee->employee_number;
        $result = app(AttendanceService::class)->import("رقم الموظف,التاريخ,دخول,خروج\n{$n},05/06/2026,8:05,17:00\n{$n},2026-06-07,حاضر,17:00\n{$n},2026-06-20,08:00,17:00\n{$n},2026-02-30,08:00,17:00\n{$n},2026-06-09,08:00:30,");

        // 05/06 is the fifth of June, not the sixth of May; the seconds are dropped.
        $this->assertSame(['2026-06-05', '2026-06-09'], AttendanceRecord::where('employee_id', $employee->id)->orderBy('date')->get()->map(fn ($r) => Carbon::parse($r->date)->toDateString())->all());
        $this->assertSame('08:05', substr(AttendanceRecord::where('employee_id', $employee->id)->orderBy('date')->first()->check_in, 0, 5));
        $this->assertSame(2, $result['imported']);
        $this->assertCount(3, $result['errors']); // a word for a time, a day still to come, the 30th of February
    }

    public function test_a_corrected_nationality_code_follows_to_the_files_and_a_retired_one_stays_valid_on_them(): void
    {
        $nationality = Nationality::updateOrCreate(['code' => 'XK'], ['name_ar' => 'كوسوفو', 'is_active' => true]);
        Nationality::updateOrCreate(['code' => 'SA'], ['name_ar' => 'السعودية', 'is_active' => true]);
        Nationality::where('code', 'KS')->delete();
        $employee = $this->employee(['nationality' => 'XK']);
        $this->employee(['name' => 'آخر']);

        $this->put(route('hr.nationalities.update', $nationality), ['code' => 'ks', 'name_ar' => 'كوسوفو', 'is_active' => false])->assertSessionHasNoErrors();
        $this->assertSame('KS', $employee->fresh()->nationality);

        // Switched off for new files, yet the file that has it is still saved; a new file cannot take it.
        $form = ['name' => $employee->name, 'nationality' => 'KS', 'id_type' => 'iqama', 'job_title' => 'فني', 'hire_date' => '2020-01-01', 'contract_type' => 'unlimited', 'status' => 'active',
            'basic_salary' => 6000, 'housing_allowance' => 1500];
        $this->put(route('hr.employees.update', $employee), $form)->assertSessionDoesntHaveErrors('nationality');
        $this->post(route('hr.employees.store'), ['name' => 'جديد'] + $form)->assertSessionHasErrors('nationality');
    }
}
