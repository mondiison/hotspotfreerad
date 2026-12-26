@props(['url'])
{{-- MMS Radius logo in every email (2026-12-26). The PNG is 600px wide, shown at 300px for sharpness; many email apps block SVG. --}}
<tr>
<td class="header">
<a href="{{ $url }}" style="display: inline-block;">
<img src="{{ asset('brand/mms-radius-horizontal-email-600.png') }}" width="300" alt="{{ config('app.name') }}" style="width: 300px; max-width: 100%; height: auto; border: 0;">
</a>
</td>
</tr>
