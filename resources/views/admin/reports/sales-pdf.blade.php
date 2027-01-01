<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>{{ __('Sales Report') }}</title>
    <style>
        /* dompdf has no Flexbox/Grid support -- plain table-based layout, matching
           SalesReportController::export()'s own CSV content structure. */
        body { font-family: Helvetica, Arial, sans-serif; font-size: 11px; color: #18181b; }
        h1 { font-size: 18px; margin: 0 0 4px; }
        h2 { font-size: 13px; margin: 18px 0 6px; padding-top: 10px; border-top: 1px solid #e4e4e7; }
        p.meta { margin: 0 0 14px; color: #52525b; font-size: 10px; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 4px; }
        th, td { padding: 4px 6px; border-bottom: 1px solid #e4e4e7; text-align: left; }
        th { background: #f4f4f5; font-weight: bold; }
        td.num, th.num { text-align: right; }
        table.summary td:first-child { color: #52525b; width: 55%; }
        table.summary td:last-child { font-weight: bold; text-align: right; }
    </style>
</head>
<body>
    @php($pdfCurrency = auth()->user()?->tenant?->currencyCode() ?? 'NGN')
    <h1>{{ __('Sales Report') }}</h1>
    <p class="meta">
        {{ __(':from to :to, grouped by :group', ['from' => $report['filters']['from'], 'to' => $report['filters']['to'], 'group' => __($report['filters']['group'])]) }}
        @if ($report['filters']['shop_id'])
            &middot; {{ __('Shop') }}: {{ $report['shops']->firstWhere('id', $report['filters']['shop_id'])?->name }}
        @endif
        @if ($report['filters']['package_id'] ?? null)
            &middot; {{ __('Plan') }}: {{ collect($report['packages'])->firstWhere('id', $report['filters']['package_id'])['name'] ?? '' }}
        @endif
        @if ($report['filters']['operator'] ?? null)
            &middot; {{ __('Sold by') }}: {{ collect($report['operators'])->firstWhere('value', $report['filters']['operator'])['label'] ?? '' }}
        @endif
    </p>

    <h2>{{ __('Summary') }}</h2>
    <table class="summary">
        <tr><td>{{ __('Sales Count') }}</td><td>{{ number_format($report['summary']['sales_count']) }}</td></tr>
        <tr><td>{{ __('Gross Sales') }}</td><td>{{ $pdfCurrency }} {{ number_format($report['summary']['revenue'], 2) }}</td></tr>
        <tr><td>{{ __('Previous period (:from to :to)', ['from' => $report['summary']['previous_from'], 'to' => $report['summary']['previous_to']]) }}</td><td>{{ $pdfCurrency }} {{ number_format($report['summary']['previous_revenue'], 2) }}{{ is_null($report['summary']['revenue_change']) ? '' : ' ('.($report['summary']['revenue_change'] >= 0 ? '+' : '').$report['summary']['revenue_change'].'%)' }}</td></tr>
        <tr><td>{{ __('Platform Commission') }}</td><td>{{ $pdfCurrency }} {{ number_format($report['summary']['platform_fee'], 2) }}</td></tr>
        <tr><td>{{ __('Tenant Net') }}</td><td>{{ $pdfCurrency }} {{ number_format($report['summary']['tenant_net'], 2) }}</td></tr>
        <tr><td>{{ $report['filters']['shop_id'] ? __('Expenses (tenant-wide)') : __('Expenses') }}</td><td>{{ $pdfCurrency }} {{ number_format($report['summary']['expenses'], 2) }}</td></tr>
        <tr><td>{{ __('Estimated Profit') }}</td><td>{{ $pdfCurrency }} {{ number_format($report['summary']['estimated_profit'], 2) }}</td></tr>
        <tr><td>{{ __('Profit Margin') }}</td><td>{{ $reports->formatMargin($report['summary']['profit_margin']) }}</td></tr>
        <tr><td>{{ __('Average Sale') }}</td><td>{{ $pdfCurrency }} {{ number_format($report['summary']['average_sale'], 2) }}</td></tr>
    </table>

    <h2>{{ __('Sales by :group', ['group' => __($report['filters']['group'])]) }}</h2>
    <table>
        <thead>
            <tr>
                <th>{{ __('Period') }}</th><th class="num">{{ __('Sales') }}</th><th class="num">{{ __('Average') }}</th><th class="num">{{ __('Gross') }}</th>
                <th class="num">{{ __('Commission') }}</th><th class="num">{{ __('Tenant Net') }}</th><th class="num">{{ __('Expenses') }}</th>
                <th class="num">{{ __('Profit') }}</th><th class="num">{{ __('Margin') }}</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($report['rows'] as $row)
                <tr>
                    <td>{{ $row['period'] }}</td>
                    <td class="num">{{ number_format($row['sales_count']) }}</td>
                    <td class="num">{{ number_format($row['average_sale'], 2) }}</td>
                    <td class="num">{{ number_format($row['revenue'], 2) }}</td>
                    <td class="num">{{ number_format($row['platform_fee'], 2) }}</td>
                    <td class="num">{{ number_format($row['tenant_net'], 2) }}</td>
                    <td class="num">{{ number_format($row['expenses'], 2) }}</td>
                    <td class="num">{{ number_format($row['estimated_profit'], 2) }}</td>
                    <td class="num">{{ $reports->formatMargin($row['profit_margin']) }}</td>
                </tr>
            @empty
                <tr><td colspan="9">{{ __('No sales in this range.') }}</td></tr>
            @endforelse
        </tbody>
    </table>

    <h2>{{ __('Sales by Shop') }}</h2>
    <table>
        <thead>
            <tr><th>{{ __('Shop') }}</th><th class="num">{{ __('Sales') }}</th><th class="num">{{ __('Gross') }}</th><th class="num">{{ __('Share') }}</th><th class="num">{{ __('Commission') }}</th><th class="num">{{ __('Tenant Net') }}</th></tr>
        </thead>
        <tbody>
            @forelse ($report['shopRows'] as $row)
                <tr>
                    <td>{{ $row['shop'] }}</td>
                    <td class="num">{{ number_format($row['sales_count']) }}</td>
                    <td class="num">{{ number_format($row['revenue'], 2) }}</td>
                    <td class="num">{{ $reports->formatMargin($row['share']) }}</td>
                    <td class="num">{{ number_format($row['platform_fee'], 2) }}</td>
                    <td class="num">{{ number_format($row['tenant_net'], 2) }}</td>
                </tr>
            @empty
                <tr><td colspan="6">{{ __('No shop sales in this range.') }}</td></tr>
            @endforelse
        </tbody>
    </table>

    <h2>{{ __('Sales by Package') }}</h2>
    <table>
        <thead>
            <tr><th>{{ __('Package') }}</th><th>{{ __('Shop') }}</th><th class="num">{{ __('Sales') }}</th><th class="num">{{ __('Average') }}</th><th class="num">{{ __('Gross') }}</th><th class="num">{{ __('Share') }}</th><th class="num">{{ __('Tenant Net') }}</th></tr>
        </thead>
        <tbody>
            @forelse ($report['packageRows'] as $row)
                <tr>
                    <td>{{ $row['package'] }}</td>
                    <td>{{ $row['shop'] }}</td>
                    <td class="num">{{ number_format($row['sales_count']) }}</td>
                    <td class="num">{{ number_format($row['average_sale'], 2) }}</td>
                    <td class="num">{{ number_format($row['revenue'], 2) }}</td>
                    <td class="num">{{ $reports->formatMargin($row['share']) }}</td>
                    <td class="num">{{ number_format($row['tenant_net'], 2) }}</td>
                </tr>
            @empty
                <tr><td colspan="7">{{ __('No package sales in this range.') }}</td></tr>
            @endforelse
        </tbody>
    </table>

    <h2>{{ __('Sales by Channel') }}</h2>
    <table>
        <thead>
            <tr><th>{{ __('Channel') }}</th><th class="num">{{ __('Sales') }}</th><th class="num">{{ __('Gross') }}</th></tr>
        </thead>
        <tbody>
            @forelse ($report['channelRows'] as $row)
                <tr><td>{{ $row['label'] }}</td><td class="num">{{ number_format($row['sales_count']) }}</td><td class="num">{{ number_format($row['revenue'], 2) }}</td></tr>
            @empty
                <tr><td colspan="3">{{ __('No sales in this range.') }}</td></tr>
            @endforelse
        </tbody>
    </table>

    <h2>{{ __('Sales by Operator') }}</h2>
    <table>
        <thead>
            <tr><th>{{ __('Sold by') }}</th><th class="num">{{ __('Sales') }}</th><th class="num">{{ __('Gross') }}</th><th class="num">{{ __('Share') }}</th></tr>
        </thead>
        <tbody>
            @forelse ($report['operatorRows'] as $row)
                <tr><td>{{ $row['operator'] }}</td><td class="num">{{ number_format($row['sales_count']) }}</td><td class="num">{{ number_format($row['revenue'], 2) }}</td><td class="num">{{ $reports->formatMargin($row['share']) }}</td></tr>
            @empty
                <tr><td colspan="4">{{ __('No sales in this range.') }}</td></tr>
            @endforelse
        </tbody>
    </table>

    <h2>{{ $report['filters']['shop_id'] ? __('Expenses by Category (tenant-wide -- not shop-specific)') : __('Expenses by Category') }}</h2>
    <table>
        <thead>
            <tr><th>{{ __('Category') }}</th><th class="num">{{ __('Count') }}</th><th class="num">{{ __('Amount') }}</th><th class="num">{{ __('Budget') }}</th><th class="num">{{ __('Variance') }}</th><th class="num">{{ __('Usage') }}</th></tr>
        </thead>
        <tbody>
            @forelse ($report['expenseRows'] as $row)
                <tr>
                    <td>{{ $row['category'] }}</td>
                    <td class="num">{{ number_format($row['count']) }}</td>
                    <td class="num">{{ number_format($row['amount'], 2) }}</td>
                    <td class="num">{{ is_null($row['budget']) ? 'No budget' : number_format($row['budget'], 2) }}</td>
                    <td class="num">{{ is_null($row['variance']) ? 'No budget' : number_format($row['variance'], 2) }}</td>
                    <td class="num">{{ $reports->formatBudgetUsage($row['usage']) }}</td>
                </tr>
            @empty
                <tr><td colspan="6">{{ __('No expenses in this range.') }}</td></tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>
