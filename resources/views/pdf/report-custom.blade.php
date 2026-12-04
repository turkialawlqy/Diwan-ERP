@php
    $h = $layout['header']; $t = $layout['table']; $color = $layout['color'];
    $border = ['none' => 'none', 'light' => '0.5pt solid #e2e8f0', 'full' => '0.5pt solid #94a3b8'][$t['borders']];
    $cols = $table['columns']; $sum = array_sum(array_column($cols, 'width'));
@endphp
<html dir="rtl" lang="ar">
<head><meta charset="utf-8">
<style>
    body { font-size: {{ $layout['page']['font_size'] }}pt; color: #0f172a; }
    .num { direction: ltr; font-family: dejavusanscondensed; }
    table { border-collapse: collapse; width: 100%; }
    th { background: {{ $t['header_bg'] }}; color: {{ $t['header_color'] }}; padding: 5pt 4pt; border-bottom: 1pt solid {{ $color }}; font-size: {{ $layout['page']['font_size'] - 0.5 }}pt; }
    td { padding: 4pt; border-bottom: {{ $border }}; @if($t['borders'] === 'full') border-left: {{ $border }}; border-right: {{ $border }}; @endif }
    .b td { font-weight: bold; background: {{ $t['total_bg'] }}; }
    .z td { background: #f8fafc; }
    .muted { color: #64748b; }
</style></head>
<body>
@if($layout['footer']['show_page_number'] || $layout['footer']['text'])
<htmlpagefooter name="f"><div style="border-top: 0.5pt solid #cbd5e1; padding-top: 3pt; font-size: 8pt;" class="muted">
    <table><tr>
        <td style="border: 0; text-align: right;">{{ $layout['footer']['text'] }}</td>
        <td style="border: 0; text-align: left; width: 18%;">@if($layout['footer']['show_page_number']){PAGENO} / {nbpg}@endif</td>
    </tr></table></div></htmlpagefooter>
<sethtmlpagefooter name="f" value="on" />
@endif
<table><tr>
    <td style="border: 0; width: 34%;">
        @if($h['show_company'])<div style="font-size: 12pt; font-weight: bold;">{{ $companyName }}</div>@endif
        @if($h['show_company'] && $h['show_tax_number'] && $taxNumber)<div class="muted">الرقم الضريبي: <span class="num">{{ $taxNumber }}</span></div>@endif
    </td>
    <td style="border: 0; text-align: {{ $h['title_align'] }};">
        <div style="font-size: {{ $h['title_size'] }}pt; font-weight: bold; color: {{ $color }};">{{ $h['title'] ?: $table['title'] }}</div>
        @if($h['show_subtitle'])<div class="muted">{{ $table['subtitle'] }}</div>@endif
    </td>
    <td style="border: 0; text-align: left; width: 26%;">
        @if($logo)<img src="{{ $logo }}" style="max-height: 60px; max-width: 160px;" />@endif
        @if($h['show_date'])<div class="muted">{{ now()->format('Y-m-d H:i') }}</div>@endif
    </td>
</tr></table>
<div style="border-bottom: 1.5pt solid {{ $color }}; margin: 4pt 0 6pt;"></div>
@foreach(array_chunk($table['rows'], 300, true) as $chunk)
<table style="margin-top: 8pt;">
    <thead><tr>@foreach($cols as $c)<th style="text-align: {{ $c['align'] ?? 'right' }}; @if(($c['width'] ?? 0) > 0) width: {{ $c['width'] }}%; @endif">{{ $c['label'] }}</th>@endforeach</tr></thead>
    <tbody>
    @foreach($chunk as $i => $row)
        <tr class="{{ in_array($i, $table['bold'] ?? [], true) ? 'b' : (($t['zebra'] && $i % 2) ? 'z' : '') }}">
            @foreach($cols as $c)
                @php $v = $row[$c['key']] ?? null; @endphp
                @if(($c['type'] ?? 'text') === 'money')
                    <td class="num" style="text-align: {{ $c['align'] ?? 'left' }};">{{ $v === null || $v === '' ? '' : number_format((float) $v, 2) }}</td>
                @else
                    <td style="text-align: {{ $c['align'] ?? 'right' }};">{{ $v }}</td>
                @endif
            @endforeach
        </tr>
    @endforeach
    </tbody>
</table>
@endforeach
@if(count($layout['footer']['signatures']))
<table style="margin-top: 30pt;"><tr>
    @foreach($layout['footer']['signatures'] as $s)
        <td style="border: 0; text-align: center;"><div style="border-top: 0.5pt solid #64748b; margin: 0 14pt; padding-top: 3pt;">{{ $s }}</div></td>
    @endforeach
</tr></table>
@endif
</body></html>
