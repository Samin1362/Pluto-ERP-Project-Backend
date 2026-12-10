@php
    /** @var array $label name, code, barcode (SVG data URI), price|null, company; @var int $copies; @var string $layout roll|a4 */
    $roll = $layout === 'roll';
    $rows = $roll ? [] : array_chunk(range(1, $copies), 3);
    $sheets = $roll ? [] : array_chunk($rows, 8);
@endphp
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Labels {{ $label['code'] }}</title>
<style>
    @page { margin: 0; }
    body { margin: 0; font-family: 'DejaVu Sans', sans-serif; color: #000; }
    .label { overflow: hidden; text-align: center; line-height: 1.1; }
    .name { font-weight: bold; white-space: nowrap; overflow: hidden; }
    .code { font-family: 'DejaVu Sans Mono', monospace; letter-spacing: 0.5px; }
    .bars { display: block; margin: 0 auto; }
@if ($roll)
    /* dompdf has no box-sizing: width/height + padding = the 50 x 25 mm page, kept a little under so nothing spills onto a blank page */
    .label { width: 46mm; height: 22.5mm; padding: 1.5mm 2mm 0; }
    .label.next { page-break-before: always; }
    .name { font-size: 6.5pt; height: 3.2mm; }
    .bars { width: 44mm; height: 10mm; margin-top: 0.5mm; }
    .code { font-size: 7pt; margin-top: 0.4mm; }
    .price { font-size: 7.5pt; font-weight: bold; margin-top: 0.3mm; }
@else
    .sheet { page-break-after: always; }
    .sheet.last { page-break-after: auto; }
    table { border-collapse: collapse; table-layout: fixed; }
    td { width: 70mm; height: 37mm; padding: 0; vertical-align: top; }
    .label { width: 62mm; height: 33.5mm; padding: 3mm 4mm 0; }
    .company { font-size: 6pt; color: #444; white-space: nowrap; overflow: hidden; height: 3mm; }
    .name { font-size: 8pt; height: 4mm; margin-top: 0.5mm; }
    .bars { width: 58mm; height: 14mm; margin-top: 1mm; }
    .code { font-size: 8.5pt; margin-top: 0.6mm; }
    .price { font-size: 9pt; font-weight: bold; margin-top: 0.5mm; }
@endif
</style>
</head>
<body>
@if ($roll)
    @for ($i = 1; $i <= $copies; $i++)
        <div class="label{{ $i > 1 ? ' next' : '' }}">
            <div class="name">{{ $label['name'] }}</div>
            <img class="bars" src="{{ $label['barcode'] }}" alt="">
            <div class="code">{{ $label['code'] }}</div>
            @if ($label['price'])<div class="price">{{ $label['price'] }}</div>@endif
        </div>
    @endfor
@else
    @foreach ($sheets as $s => $sheetRows)
        <div class="sheet{{ $s === count($sheets) - 1 ? ' last' : '' }}">
            <table>
                @foreach ($sheetRows as $row)
                    <tr>
                        @for ($c = 0; $c < 3; $c++)
                            <td>
                                @if (isset($row[$c]))
                                    <div class="label">
                                        <div class="company">{{ $label['company'] }}</div>
                                        <div class="name">{{ $label['name'] }}</div>
                                        <img class="bars" src="{{ $label['barcode'] }}" alt="">
                                        <div class="code">{{ $label['code'] }}</div>
                                        @if ($label['price'])<div class="price">{{ $label['price'] }}</div>@endif
                                    </div>
                                @endif
                            </td>
                        @endfor
                    </tr>
                @endforeach
            </table>
        </div>
    @endforeach
@endif
</body>
</html>
