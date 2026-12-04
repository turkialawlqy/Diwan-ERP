<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\PrintTemplate;
use App\Services\Reports\ReportExporter;
use App\Services\Reports\ReportTemplates;
use App\Services\TenantManager;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** The print design of each report of the catalog (header, columns, colours, page, footer). */
class ReportTemplateController extends Controller
{
    /** Opens the design of a report; the first time it is made from the standard one. */
    public function open(string $key, ReportTemplates $designs)
    {
        abort_unless(isset(ReportTemplates::TITLES[$key]), 404);
        $template = $designs->forReport($key) ?? PrintTemplate::create([
            'template_type' => ReportTemplates::type($key),
            'name' => 'تصميم: '.ReportTemplates::TITLES[$key],
            'primary_color' => '#0f172a',
            'show_logo' => true, 'show_qr' => false, 'show_stamp' => false, 'show_bank_details' => false,
            'layout_data' => $designs->defaultLayout($designs->sample($key)['columns'] ?? []),
            'is_default' => true,
        ]);

        return redirect()->route('templates.reports.designer', $template);
    }

    public function designer(PrintTemplate $template, ReportTemplates $designs)
    {
        abort_unless(ReportTemplates::isReportType($template->template_type), 404);
        $key = ReportTemplates::keyOf($template);
        $sample = $designs->sample($key);
        $columns = $sample['columns'] ?? $this->savedColumns($template);
        $company = app(TenantManager::class)->getCompany() ?? Company::first();

        return Inertia::render('Templates/ReportDesigner', [
            'template' => $template->only(['id', 'name']),
            'report' => ['key' => $key, 'title' => ReportTemplates::TITLES[$key]],
            'layout' => $designs->sanitize((array) $template->layout_data, $columns),
            'sample' => $sample,
            'company' => ['name' => $company?->name, 'tax_number' => $company?->tax_number, 'logo' => $company?->logo_url ?? null],
        ]);
    }

    public function update(Request $request, PrintTemplate $template, ReportTemplates $designs)
    {
        abort_unless(ReportTemplates::isReportType($template->template_type), 404);
        $request->validate(['layout' => 'required|array', 'name' => 'nullable|string|max:120']);
        $columns = $designs->sample(ReportTemplates::keyOf($template))['columns'] ?? $this->savedColumns($template);
        $template->update(['layout_data' => $designs->sanitize($request->input('layout'), $columns)] + ($request->filled('name') ? ['name' => $request->input('name')] : []));

        return back()->with('success', 'تم حفظ تصميم التقرير؛ سيُطبَع به من الآن');
    }

    /** The design drawn on the sample data, to look at before relying on it. */
    public function pdf(PrintTemplate $template, ReportTemplates $designs, ReportExporter $exporter)
    {
        abort_unless(ReportTemplates::isReportType($template->template_type), 404);
        $sample = $designs->sample(ReportTemplates::keyOf($template));
        abort_unless($sample, 422, 'لا توجد بيانات نموذجية لمعاينة هذا التقرير بعد.');

        return response($designs->pdf($sample, $template), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="report-design.pdf"']);
    }

    /** Back to the standard print: the design is removed. */
    public function reset(PrintTemplate $template)
    {
        abort_unless(ReportTemplates::isReportType($template->template_type), 404);
        $template->delete();

        return redirect()->route('templates.index')->with('success', 'عاد التقرير إلى الطباعة الافتراضية');
    }

    /** The columns of a design when the report cannot be built for a sample (the ones it was saved with). */
    protected function savedColumns(PrintTemplate $template): array
    {
        return array_map(fn ($c) => ['key' => $c['key'], 'label' => $c['label'] ?? $c['key'], 'type' => 'text'], (array) ($template->layout_data['table']['columns'] ?? []));
    }
}
