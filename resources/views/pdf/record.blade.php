<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><style>body{font-family:DejaVu Sans,sans-serif;font-size:10px;color:#182b35}h1{font-size:20px}table{border-collapse:collapse;width:100%}th,td{padding:7px;border-bottom:1px solid #ddd;text-align:left;word-wrap:break-word}thead{display:table-header-group}tr{page-break-inside:avoid}th{width:30%}</style></head>
<body>
<h1>DriveCore · {{ $title }}</h1>
<p>Currency: {{ $currency }} · Authoritative record export</p>
<table><tbody>
@foreach($data as $key => $value)
    @if(!str_ends_with($key, '_data_url') && !is_array($value) && (!is_object($value) || $value instanceof \DateTimeInterface))
    <tr><th>{{ str_replace('_', ' ', ucfirst($key)) }}</th><td>{{ $value instanceof \DateTimeInterface ? $value->format('Y-m-d H:i:s T') : (is_bool($value) ? ($value ? 'Yes' : 'No') : ($value ?? '—')) }}</td></tr>
    @endif
@endforeach
</tbody></table>
@if(isset($data['vehicles']))
<h2>Vehicles and snapshotted charges</h2>
<table><thead><tr><th>Vehicle</th><th>Daily rate (minor units)</th><th>Line total (minor units)</th></tr></thead><tbody>
@foreach($data['vehicles'] as $vehicle)
<tr><td>{{ $vehicle['registration'] }} · {{ $vehicle['make'] }} {{ $vehicle['model'] }}</td><td>{{ $vehicle['daily_rate_minor'] }}</td><td>{{ $vehicle['line_subtotal_minor'] }}</td></tr>
@endforeach
</tbody></table>
@endif
@if(isset($data['lines']))
<h2>Invoice lines</h2>
<table><thead><tr><th>Description</th><th>Quantity</th><th>Unit price (minor units)</th><th>Line total (minor units)</th></tr></thead><tbody>
@foreach($data['lines'] as $line)
<tr><td>{{ $line['description'] }}</td><td>{{ $line['quantity'] }}</td><td>{{ $line['unit_price_minor'] }}</td><td>{{ $line['line_total_minor'] }}</td></tr>
@endforeach
</tbody></table>
@endif
@if(!empty($data['contract_signatures']))
<h2>Phase 4 · Executed contract</h2>
<p>Terms version: {{ $data['contract_signatures']['terms_version'] ?? '—' }}</p>
@foreach(['customer', 'guarantor'] as $party)
<p>{{ ucfirst($party) }}: {{ $data['contract_signatures'][$party.'_name'] ?? '—' }} · {{ $data['contract_signatures'][$party.'_signed_at'] ?? '—' }}</p>
@if(str_starts_with($data['contract_signatures'][$party.'_signature_data_url'] ?? '', 'data:image/png;base64,'))
<img alt="{{ $party }} signature" src="{{ $data['contract_signatures'][$party.'_signature_data_url'] }}" style="max-width:220px;max-height:80px">
@endif
@endforeach
@endif
@foreach($inspections as $inspection)
<h2>{{ $inspection->type === 'handover' ? 'Phase 5 · Handover' : 'Phase 7 · Return' }} certificate #{{ $inspection->id }}</h2>
<p>Recorded by user #{{ $inspection->recorded_by }} · {{ $inspection->created_at }} UTC · {{ $inspection->odometer }} km · {{ $inspection->engine_hours ?? '—' }} engine hours · Fuel {{ $inspection->fuel_level_pct }}%</p>
<table><tbody>
@foreach(\App\Support\LeaseExecution::CHECKS as $check)
<tr><th>{{ str_replace('_', ' ', ucfirst($check)) }}</th><td>{{ $inspection->$check === null ? 'Not recorded' : ($inspection->$check ? 'Pass' : 'Fail') }}</td></tr>
@endforeach
</tbody></table>
<p>Damage notes: {{ $inspection->damage_notes ?? 'None recorded' }}</p>
<p>Customer acknowledgement: {{ $inspection->customer_acknowledged_by ?? 'Wet-ink sheet / not captured digitally' }} · {{ $inspection->customer_acknowledged_at }}</p>
@if(str_starts_with($inspection->signature_data_url ?? '', 'data:image/png;base64,'))
<img alt="Acknowledgement signature" src="{{ $inspection->signature_data_url }}" style="max-width:220px;max-height:80px">
@endif
<table><thead><tr><th>Photo slot</th><th>Captured UTC</th><th>Coordinates</th><th>Evidence</th></tr></thead><tbody>
@foreach($inspection->photos ?? [] as $photo)
<tr><td>{{ $photo['slot'] }}</td><td>{{ $photo['captured_at'] }}</td><td>{{ $photo['latitude'] }}, {{ $photo['longitude'] }}</td><td>{{ $photo['file_name'] }}{{ isset($photo['document_id']) ? ' / Document #'.$photo['document_id'] : '' }}</td></tr>
@endforeach
</tbody></table>
@endforeach
@if($settlement)
<h2>Phase 7 · Deposit reconciliation #{{ $settlement->id }}</h2>
<p>Status: {{ $settlement->status }} · Deductions: {{ $settlement->total_deductions_minor }} · Deposit: {{ $settlement->security_deposit_minor }} · Net refund: {{ $settlement->net_refund_minor }} · Balance due: {{ $settlement->balance_due_minor }} (minor units)</p>
@endif
</body></html>
