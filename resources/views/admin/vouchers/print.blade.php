<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __(':name Vouchers', ['name' => $batch->name]) }}</title>
    @php
        $layout = \App\Support\VoucherPrintLayout::resolve($layout ?? null);
        $layouts = \App\Support\VoucherPrintLayout::all();
        $columns = max(2, min(5, (int) ($columns ?? 3)));
        $geometry = \App\Support\VoucherPrintLayout::geometry($layout, $columns);
        $printStatus = in_array(($printStatus ?? 'all'), ['all', 'unused', 'sold', 'used', 'void'], true) ? $printStatus : 'all';
        $statusLabel = ['all' => 'All codes', 'unused' => 'Unused only', 'sold' => 'Sold only', 'used' => 'Used only', 'void' => 'Voided only'][$printStatus];
        $package = $batch->package;
        $duration = \App\Support\VoucherPrintLayout::durationLabel($package->limit_uptime_seconds);
        $price = $package->currency.' '.number_format((float) $package->price, 0);
        $pages = $batch->vouchers->chunk($geometry['per_page']);
        $isStandard = $layout === 'standard';
        // Phase 5 (2026-12-18): a QR code that opens the hotspot sign-in
        // with the code pre-filled. Not offered on cut strips (no room).
        $withQr = ($withQr ?? false) && $layout !== 'strips';
    @endphp
    <style>
        @page { size: A4; margin: 8mm; }
        * { box-sizing: border-box; }
        body { margin: 0; font-family: Arial, sans-serif; color: #111827; }
        .toolbar { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 12px; margin-bottom: 10px; font-size: 12px; }
        .toolbar form { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
        .toolbar button, .toolbar select { border: 1px solid #d4d4d8; border-radius: 6px; padding: 8px 10px; }
        .toolbar button { background: #111827; color: #fff; cursor: pointer; }
        .toolbar select { background: #fff; color: #111827; }
        .toolbar .estimate { color: #52525b; }
        .page { break-after: page; }
        .page:last-child { break-after: auto; }
        .page-head { height: 7mm; margin-bottom: 2mm; display: flex; justify-content: space-between; align-items: baseline; border-bottom: 0.3mm solid #d4d4d8; font-size: 10px; color: #3f3f46; }
        .page-head strong { font-size: 11px; color: #111827; text-transform: uppercase; }
        .sheet { display: grid; grid-template-columns: repeat({{ $geometry['columns'] }}, minmax(0, 1fr)); gap: {{ $geometry['gap'] }}mm; }
        .voucher { height: {{ $geometry['height'] }}mm; overflow: hidden; border: 0.25mm dashed #a1a1aa; border-radius: 1.5mm; break-inside: avoid; display: flex; flex-direction: column; justify-content: space-between; }
        /* Codes are outlined, never on a solid dark block -- far less toner. */
        .code { border: 0.35mm solid #111827; border-radius: 1mm; text-align: center; font-family: "Courier New", monospace; font-weight: 700; overflow-wrap: anywhere; }
        .qr-row { display: flex; align-items: center; gap: 1.5mm; }
        .qr-row .qr { flex: none; }
        .qr-row .qr svg { display: block; }
        .qr-row > div:last-child { min-width: 0; flex: 1; }
        .tag { font-size: 7px; font-weight: 700; text-transform: uppercase; color: #52525b; }

        /* Standard: the full card. */
        .layout-standard .voucher { padding: {{ $geometry['columns'] >= 4 ? '3mm' : '4mm' }}; }
        .layout-standard .plan { font-size: 11px; font-weight: 700; }
        .layout-standard .code { margin: 6px 0; padding: 5px; font-size: {{ $geometry['columns'] >= 4 ? '12px' : '16px' }}; letter-spacing: .5px; }
        .layout-standard .meta { display: grid; gap: 2px; font-size: 9px; color: #3f3f46; }
        .layout-standard .foot { margin-top: 4px; font-size: 8px; color: #71717a; }

        /* Compact: code, plan, price, duration. */
        .layout-compact .voucher { padding: 1.8mm; }
        .layout-compact .plan { font-size: 8px; font-weight: 700; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .layout-compact .code { padding: 1.2mm 0.5mm; font-size: 14px; letter-spacing: .3px; }
        .layout-compact .meta { display: flex; justify-content: space-between; font-size: 7.5px; color: #3f3f46; }

        /* Cut strips: code plus one price/duration line. */
        .layout-strips .voucher { padding: 1.2mm; justify-content: center; gap: 0.8mm; }
        .layout-strips .code { padding: 0.8mm 0.3mm; font-size: 13px; }
        .layout-strips .meta { text-align: center; font-size: 7px; color: #3f3f46; white-space: nowrap; overflow: hidden; }

        @media print {
            .toolbar { display: none; }
        }
    </style>
</head>
<body class="layout-{{ $layout }}">
    <div class="toolbar">
        <div>
            <strong>{{ $batch->name }}</strong>
            <span>{{ trans_choice(':count voucher|:count vouchers', $batch->vouchers->count()) }} / {{ $batch->shop->name }} / {{ __($statusLabel) }}</span>
            <span class="estimate">&middot; {{ __(':count per A4 page', ['count' => $geometry['per_page']]) }} &middot; {{ trans_choice(':count page|:count pages', max(1, $pages->count())) }}</span>
        </div>
        <form method="GET">
            <label>
                {{ __('Layout') }}
                <select name="layout" onchange="this.form.submit()">
                    @foreach ($layouts as $key => $option)
                        <option value="{{ $key }}" @selected($layout === $key)>{{ $option['label'] }}</option>
                    @endforeach
                </select>
            </label>
            @if ($isStandard)
                <label>
                    {{ __('Columns') }}
                    <select name="columns" onchange="this.form.submit()">
                        @foreach ([2, 3, 4, 5] as $columnOption)
                            <option value="{{ $columnOption }}" @selected($columns === $columnOption)>{{ $columnOption }}</option>
                        @endforeach
                    </select>
                </label>
            @else
                <input type="hidden" name="columns" value="{{ $columns }}">
            @endif
            <label>
                {{ __('Codes') }}
                <select name="status" onchange="this.form.submit()">
                    <option value="all" @selected($printStatus === 'all')>{{ __('All') }}</option>
                    <option value="unused" @selected($printStatus === 'unused')>{{ __('Unused') }}</option>
                    <option value="sold" @selected($printStatus === 'sold')>{{ __('Sold') }}</option>
                    <option value="used" @selected($printStatus === 'used')>{{ __('Used') }}</option>
                    <option value="void" @selected($printStatus === 'void')>{{ __('Voided') }}</option>
                </select>
            </label>
            @unless ($layout === 'strips')
                <label><input type="checkbox" name="qr" value="1" onchange="this.form.submit()" @checked($withQr)> {{ __('QR codes') }}</label>
            @endunless
            <button type="button" onclick="window.print()">{{ __('Print / Save PDF') }}</button>
        </form>
    </div>

    @forelse ($pages as $pageVouchers)
        <section class="page">
            <header class="page-head">
                <span><strong>{{ $batch->shop->tenant->company_name }}</strong> &middot; {{ $batch->shop->name }}</span>
                <span>{{ $package->name }} &middot; {{ $price }} &middot; {{ $duration }}</span>
            </header>

            <main class="sheet">
                @foreach ($pageVouchers as $voucher)
                    <article class="voucher">
                        @if ($isStandard)
                            <div>
                                <div class="plan">{{ $package->name }}</div>
                                @if ($withQr)
                                    <div class="qr-row"><div class="qr">{!! \App\Support\QrCodeSvg::render(\App\Services\MikroTikProvisioningService::voucherQrUrl($voucher->code), 64) !!}</div><div class="code">{{ $voucher->code }}</div></div>
                                @else
                                    <div class="code">{{ $voucher->code }}</div>
                                @endif
                                <div class="meta">
                                    <span>{{ $price }} &middot; {{ $duration }}</span>
                                    <span>{{ __('Speed') }}: {{ $package->speed_limit_profile }}</span>
                                    @if ($voucher->sold_at)
                                        <span>{{ __('Sold') }}: {{ $voucher->sold_at?->displayTz()->format('M j, Y H:i') }} / {{ $package->currency }} {{ number_format((float) $voucher->sale_amount, 2) }}</span>
                                    @endif
                                    @if ($voucher->status === 'used')
                                        <span>{{ __('Used') }}: {{ $voucher->used_at?->displayTz()->format('M j, Y H:i') ?? __('Yes') }}</span>
                                    @endif
                                </div>
                            </div>
                            <div class="foot">{{ __('Connect to Wi-Fi, open the portal, choose voucher, and enter this code. One device only.') }}</div>
                        @elseif ($layout === 'compact')
                            <div class="plan">{{ $package->name }}@if ($voucher->status !== 'unused') <span class="tag">&middot; {{ $voucher->status }}</span>@endif</div>
                            @if ($withQr)
                                <div class="qr-row"><div class="qr">{!! \App\Support\QrCodeSvg::render(\App\Services\MikroTikProvisioningService::voucherQrUrl($voucher->code), 44) !!}</div><div class="code">{{ $voucher->code }}</div></div>
                            @else
                                <div class="code">{{ $voucher->code }}</div>
                            @endif
                            <div class="meta"><span>{{ $price }}</span><span>{{ $duration }}</span></div>
                        @else
                            <div class="code">{{ $voucher->code }}</div>
                            <div class="meta">{{ $price }} &middot; {{ $duration }}@if ($voucher->status !== 'unused') &middot; {{ $voucher->status }}@endif</div>
                        @endif
                    </article>
                @endforeach
            </main>
        </section>
    @empty
        <p>{{ __('No vouchers match this print filter.') }}</p>
    @endforelse
</body>
</html>
