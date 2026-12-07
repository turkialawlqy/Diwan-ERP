<?php

namespace App\Http\Controllers;

use App\Models\PrintTemplate;
use App\Services\Documents\FreeformLayout;
use App\Services\Documents\FreeformPresets;
use App\Services\Documents\FreeformTemplates;
use App\Services\Documents\TemplateData;
use App\Services\Reports\ExtraReports;
use App\Services\Reports\ReportFreeform;
use App\Services\Reports\ReportTemplates;
use App\Services\Saas\PlanGuard;
use App\Services\TenantManager;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class TemplateController extends Controller
{
    /**
     * List all print templates.
     */
    public function index(): Response
    {
        $tenantManager = app(TenantManager::class);
        $companyId = $tenantManager->getTenantId();

        $templates = PrintTemplate::when($companyId, function ($query) use ($companyId) {
            return $query->where('company_id', $companyId);
        })
            ->where('template_type', 'not like', ReportTemplates::PREFIX.'%')
            ->latest()
            ->get();
        // Every report has its free design in the list, ready to open and edit.
        $reportKeys = collect(ReportTemplates::TITLES)->keys()->filter(fn ($key) => $this->reportModuleOn($key))->values()->all();
        if ($companyId) {
            app(ReportTemplates::class)->ensureAll($reportKeys, (int) $companyId);
        }
        $designs = PrintTemplate::where('template_type', 'like', ReportTemplates::PREFIX.'%')->get()->filter(fn ($t) => ReportTemplates::isFreeform($t))->keyBy(fn ($t) => ReportTemplates::keyOf($t));

        return Inertia::render('Templates/Index', [
            'templates' => $templates,
            'documentKinds' => $this->documentKinds(),
            // Every report of the catalog with its design: edited by the company, or still the ready one.
            'reports' => collect($reportKeys)->map(fn ($key) => ['key' => $key, 'title' => ReportTemplates::TITLES[$key], 'template_id' => $designs[$key]->id ?? null,
                'edited' => isset($designs[$key]) && ! ReportTemplates::isUntouched($designs[$key])])->values(),
        ]);
    }

    /** Document kinds of an optional module: offered only while the module is on. */
    protected const KIND_MODULES = ['billing' => 'projects', 'sub_certificate' => 'projects', 'payslip' => 'hr', 'production_order' => 'manufacturing', 'pos_receipt' => 'pos'];

    /**
     * Every document kind a template can be made for (kind => name), so a kind added to TemplateData::KINDS shows in
     * the screens without listing it again there.
     */
    protected function documentKinds(): array
    {
        $company = app(TenantManager::class)->getCompany();

        return collect(TemplateData::KINDS)
            ->reject(fn ($kind, $key) => isset(self::KIND_MODULES[$key]) && ! ($company && app(PlanGuard::class)->hasModuleHere($company, self::KIND_MODULES[$key])))
            ->map(fn ($kind) => $kind[0])->all();
    }

    /** A report of a module that is switched off is not offered in the designer. */
    protected function reportModuleOn(string $key): bool
    {
        $company = app(TenantManager::class)->getCompany();
        foreach (ExtraReports::MODULES as $prefix => $module) {
            if (str_starts_with($key, $prefix) && ! ($company && app(PlanGuard::class)->hasModuleHere($company, $module))) {
                return false;
            }
        }

        return true;
    }

    /** Document kind a template left by the retired quick designer becomes when it is opened. */
    protected const LEGACY_KINDS = ['invoice_a4' => 'invoice', 'invoice_thermal_80mm' => 'invoice', 'voucher' => 'receipt'];

    /** The designer: elements placed anywhere on the page, for documents and reports alike. */
    public function designer(PrintTemplate $template)
    {
        if (! FreeformTemplates::isFreeform($template)) {
            if (ReportTemplates::isReportType($template->template_type)) {
                return redirect()->route('templates.reports.open', ReportTemplates::keyOf($template));
            }
            // A template of the retired quick designer starts over from the built-in layout of its document.
            $kind = self::LEGACY_KINDS[$template->template_type] ?? $template->template_type;
            $kind = isset(TemplateData::KINDS[$kind]) ? $kind : 'invoice';
            $hasDefault = PrintTemplate::where('company_id', $template->company_id)->where('template_type', $kind)->where('is_default', true)->get()->contains(fn ($t) => FreeformTemplates::isFreeform($t));
            $template->update([
                'template_type' => $kind,
                'layout_data' => ['mode' => 'freeform', 'freeform' => FreeformLayout::sanitize(FreeformPresets::for($kind), $template->company_id)],
                'is_default' => $template->is_default && ! $hasDefault,
            ]);
            session()->flash('success', 'حُوِّل هذا القالب إلى التصميم الحر وبدأ من التصميم الجاهز لمستنده.');
        }

        return app(FreeformTemplateController::class)->designer($template);
    }

    /**
     * Store a new template.
     */
    public function create(): Response
    {
        return Inertia::render('Templates/Create', [
            'documentKinds' => $this->documentKinds(),
            // Reports are designed the way documents are: each report of the catalog is a kind to choose.
            'reports' => collect(ReportTemplates::TITLES)->filter(fn ($title, $key) => $this->reportModuleOn($key))->map(fn ($title, $key) => ['key' => $key, 'title' => $title])->values(),
        ]);
    }

    public function store(Request $request)
    {
        $tenantManager = app(TenantManager::class);
        $companyId = $tenantManager->getTenantId();

        $validated = $request->validate([
            'name' => 'required|string|max:100',
            'template_type' => 'required|string|max:60',
        ]);

        // A report: its design (one per report) is opened; the name typed here names a new one.
        if (ReportTemplates::isReportType($validated['template_type'])) {
            $key = substr($validated['template_type'], strlen(ReportTemplates::PREFIX));
            abort_unless($this->reportModuleOn($key), 404);
            if (! app(ReportTemplates::class)->forReport($key)) {
                session()->flash('report_template_name', $validated['name']);
            }

            return redirect()->route('templates.reports.open', ['key' => $key]);
        }
        // A report that does not exist is not a document kind either.
        abort_if(str_starts_with($validated['template_type'], ReportTemplates::PREFIX), 404);

        // Elements placed anywhere, starting from the kind's layout.
        $request->validate(['template_type' => 'in:'.implode(',', array_keys(TemplateData::KINDS))], ['template_type.in' => 'اختر نوع المستند.']);
        $template = PrintTemplate::create([
            'company_id' => $companyId,
            'name' => $validated['name'],
            'template_type' => $validated['template_type'],
            'primary_color' => '#000000',
            'layout_data' => ['mode' => 'freeform', 'freeform' => FreeformLayout::sanitize(FreeformPresets::for($validated['template_type']), $companyId)],
            'is_default' => ! PrintTemplate::where('company_id', $companyId)->where('template_type', $validated['template_type'])->where('is_default', true)->get()->contains(fn ($t) => FreeformTemplates::isFreeform($t)),
        ]);

        return redirect()->route('templates.designer', $template->id)->with('success', 'تم إنشاء القالب. اسحب العناصر لأي مكان، وأضف ما تريد من القائمة.');
    }

    /**
     * Update the template and its layout structure.
     */
    public function update(Request $request, PrintTemplate $template)
    {
        $validated = $request->validate([
            'name' => 'sometimes|string|max:100',
            'is_default' => 'nullable|boolean',
        ]);
        abort_unless(FreeformTemplates::isFreeform($template), 404);

        if ($request->has('freeform')) {
            $columns = null;
            if (ReportTemplates::isReportType($template->template_type)) {
                $columns = ReportFreeform::columns(app(ReportTemplates::class)->columnsOf(ReportTemplates::keyOf($template), $template));
            }
            $validated['layout_data'] = ['mode' => 'freeform', 'freeform' => FreeformLayout::sanitize((array) $request->input('freeform'), $template->company_id, $columns)];
        }

        $template->update($validated);

        return back()->with('success', 'تم حفظ إعدادات وتصميم القالب بنجاح');
    }

    /**
     * Duplicate an existing template.
     */
    public function duplicate(PrintTemplate $template)
    {
        $tenantManager = app(TenantManager::class);
        $companyId = $tenantManager->getTenantId() ?? $template->company_id;

        $newTemplate = $template->replicate();
        $newTemplate->name = 'نسخة من '.$template->name;
        $newTemplate->is_default = false;
        $newTemplate->company_id = $companyId;
        $newTemplate->save();

        return redirect()->route('templates.designer', $newTemplate->id)
            ->with('success', 'تم استنساخ القالب بنجاح');
    }

    /**
     * Set a template as default for its type.
     */
    public function setDefault(PrintTemplate $template)
    {
        $tenantManager = app(TenantManager::class);
        $companyId = $tenantManager->getTenantId() ?? $template->company_id;

        PrintTemplate::where('company_id', $companyId)
            ->whereIn('template_type', FreeformTemplates::group($template->template_type))
            ->update(['is_default' => false]);

        $template->update(['is_default' => true]);

        return back()->with('success', 'تم تعيين القالب كافتراضي بنجاح');
    }

    /**
     * Delete a template.
     */
    public function destroy(PrintTemplate $template)
    {
        if ($template->is_default) {
            return back()->with('error', 'لا يمكن حذف القالب الافتراضي. يرجى تعيين قالب آخر كافتراضي أولاً.');
        }

        $template->delete();

        return redirect()->route('templates.index')
            ->with('success', 'تم حذف القالب بنجاح');
    }
}
