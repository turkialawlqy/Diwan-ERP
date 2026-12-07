<?php

namespace App\Services\Documents;

use App\Models\Company;
use App\Models\PrintTemplate;
use Illuminate\Database\Eloquent\Model;

/**
 * Picks the layout a document prints with: the template asked for, else the
 * company's default template of that kind, else its first one, else the
 * built-in layout of the kind. Templates left by the retired quick designer are not used.
 */
class FreeformTemplates
{
    /** Template types whose "default" flag is shared: one default per group. */
    public const GROUPS = ['invoice' => ['invoice', 'invoice_a4']];

    public static function isFreeform(?PrintTemplate $template): bool
    {
        return $template && (($template->layout_data['mode'] ?? null) === 'freeform');
    }

    public static function group(string $type): array
    {
        foreach (self::GROUPS as $members) {
            if (in_array($type, $members, true)) {
                return $members;
            }
        }

        return [$type];
    }

    /** @return array|null sanitized layout */
    public function resolve(Model $document, ?int $templateId = null): ?array
    {
        $kind = collect(TemplateData::KINDS)->search(fn ($k) => $document instanceof $k[1]);
        if ($kind === false) {
            return null; // not a designed kind (it has its own fixed layout)
        }
        $query = PrintTemplate::withoutGlobalScopes()->where('company_id', $document->company_id)->where('template_type', $kind);

        $template = $templateId ? (clone $query)->find($templateId) : null;
        if (! self::isFreeform($template)) {
            $template = (clone $query)->where('is_default', true)->get()->first(fn ($t) => self::isFreeform($t))
                ?? (clone $query)->orderBy('id')->get()->first(fn ($t) => self::isFreeform($t));
        }

        return FreeformLayout::sanitize($template ? ($template->layout_data['freeform'] ?? []) : FreeformPresets::for($kind), $document->company_id);
    }

    public function render(Model $document, array $layout, array $attachments, string $title): string
    {
        $company = Company::findOrFail($document->company_id);

        return app(FreeformRenderer::class)->render($layout, app(TemplateData::class)->build($document), $company, $attachments, $title);
    }
}
