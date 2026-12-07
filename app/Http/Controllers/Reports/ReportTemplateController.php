<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Models\PrintTemplate;
use App\Services\Reports\ReportTemplates;
use App\Services\TenantManager;

/** The company's own print design of a report of the catalog, made in the designer documents use. */
class ReportTemplateController extends Controller
{
    /** Opens the design of a report; the first time it is made from the built-in one. */
    public function open(string $key, ReportTemplates $designs)
    {
        abort_unless(isset(ReportTemplates::TITLES[$key]), 404);
        $companyId = (int) app(TenantManager::class)->getTenantId();
        $template = PrintTemplate::where('template_type', ReportTemplates::type($key))->latest('id')->first();

        if (! $template) {
            $template = PrintTemplate::create([
                'template_type' => ReportTemplates::type($key),
                'name' => mb_substr((string) (session('report_template_name') ?: 'تصميم: '.ReportTemplates::TITLES[$key]), 0, 100),
                'primary_color' => '#0f172a',
                'show_logo' => true, 'show_qr' => false, 'show_stamp' => false, 'show_bank_details' => false,
                'layout_data' => $designs->newLayout($key, $designs->columnsOf($key), $companyId) + ['auto' => true],
                'is_default' => true,
            ]);
        } elseif (! ReportTemplates::isFreeform($template)) {
            // A design left by the retired quick designer starts over from the built-in one.
            $template->update(['layout_data' => $designs->newLayout($key, $designs->columnsOf($key), $companyId) + ['auto' => true]]);
        }

        return redirect()->route('templates.designer', $template);
    }

    /** Back to the standard print: the design is removed. */
    public function reset(PrintTemplate $template)
    {
        abort_unless(ReportTemplates::isReportType($template->template_type), 404);
        $template->delete();

        return redirect()->route('templates.index')->with('success', 'عاد التقرير إلى التصميم الافتراضي');
    }
}
