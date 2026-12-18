<?php

namespace App\Exports;

use App\Services\SalesReportService;
use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Concerns\WithTitle;

/**
 * 2026-12-11, direct request: "export in pdf or excel" -- real .xlsx,
 * not CSV-opened-in-Excel (SalesReportController::export()'s existing
 * CSV already satisfied a looser reading of "Excel"). One sheet per
 * section (Summary / Sales by Period / Sales by Shop / Sales by
 * Package / Expenses by Category) rather than the CSV export's single
 * stacked-sections shape -- genuinely more useful in a real spreadsheet
 * app, where each sheet can be sorted/filtered independently.
 *
 * Each sheet is an anonymous class implementing FromArray/WithHeadings/
 * WithTitle/ShouldAutoSize -- kept inline rather than five near-identical
 * dedicated files, since every one of them is the exact same shape with
 * only the heading row and data rows differing.
 */
class SalesReportExport implements Export, WithMultipleSheets
{
    public function __construct(
        private readonly array $report,
        private readonly SalesReportService $reports,
    ) {}

    public function sheets(): array
    {
        return [
            $this->summarySheet(),
            $this->periodSheet(),
            $this->shopSheet(),
            $this->packageSheet(),
            $this->operatorSheet(),
            $this->expenseSheet(),
        ];
    }

    private function summarySheet()
    {
        $summary = $this->report['summary'];

        return new class([['Sales Count', $summary['sales_count']], ['Gross Sales', (float) $summary['revenue']], ['Platform Commission', (float) $summary['platform_fee']], ['Tenant Net', (float) $summary['tenant_net']], ['Expenses', (float) $summary['expenses']], ['Estimated Profit', (float) $summary['estimated_profit']], ['Profit Margin', $this->reports->formatMargin($summary['profit_margin'])], ['Average Sale', (float) $summary['average_sale']]], ['Metric', 'Value']) implements FromArray, ShouldAutoSize, WithHeadings, WithTitle
        {
            public function __construct(private array $rows, private array $headings) {}

            public function array(): array
            {
                return $this->rows;
            }

            public function headings(): array
            {
                return $this->headings;
            }

            public function title(): string
            {
                return 'Summary';
            }
        };
    }

    private function periodSheet()
    {
        $rows = collect($this->report['rows'])->map(fn (array $row) => [
            $row['period'],
            $row['sales_count'],
            (float) $row['average_sale'],
            (float) $row['revenue'],
            (float) $row['platform_fee'],
            (float) $row['tenant_net'],
            (float) $row['expenses'],
            (float) $row['estimated_profit'],
            $this->reports->formatMargin($row['profit_margin']),
        ])->all();

        return new class($rows, ['Period', 'Sales', 'Average Sale', 'Gross Sales', 'Platform Commission', 'Tenant Net', 'Expenses', 'Estimated Profit', 'Profit Margin']) implements FromArray, ShouldAutoSize, WithHeadings, WithTitle
        {
            public function __construct(private array $rows, private array $headings) {}

            public function array(): array
            {
                return $this->rows;
            }

            public function headings(): array
            {
                return $this->headings;
            }

            public function title(): string
            {
                return 'Sales by Period';
            }
        };
    }

    private function shopSheet()
    {
        $rows = collect($this->report['shopRows'])->map(fn (array $row) => [
            $row['shop'],
            $row['sales_count'],
            (float) $row['revenue'],
            $this->reports->formatMargin($row['share']),
            (float) $row['platform_fee'],
            (float) $row['tenant_net'],
        ])->all();

        return new class($rows, ['Shop', 'Sales', 'Gross Sales', 'Share', 'Platform Commission', 'Tenant Net']) implements FromArray, ShouldAutoSize, WithHeadings, WithTitle
        {
            public function __construct(private array $rows, private array $headings) {}

            public function array(): array
            {
                return $this->rows;
            }

            public function headings(): array
            {
                return $this->headings;
            }

            public function title(): string
            {
                return 'Sales by Shop';
            }
        };
    }

    private function packageSheet()
    {
        $rows = collect($this->report['packageRows'])->map(fn (array $row) => [
            $row['package'],
            $row['shop'],
            $row['sales_count'],
            (float) $row['average_sale'],
            (float) $row['revenue'],
            $this->reports->formatMargin($row['share']),
            (float) $row['platform_fee'],
            (float) $row['tenant_net'],
        ])->all();

        return new class($rows, ['Package', 'Shop', 'Sales', 'Average Sale', 'Gross Sales', 'Share', 'Platform Commission', 'Tenant Net']) implements FromArray, ShouldAutoSize, WithHeadings, WithTitle
        {
            public function __construct(private array $rows, private array $headings) {}

            public function array(): array
            {
                return $this->rows;
            }

            public function headings(): array
            {
                return $this->headings;
            }

            public function title(): string
            {
                return 'Sales by Package';
            }
        };
    }

    private function operatorSheet()
    {
        $rows = collect($this->report['operatorRows'] ?? [])->map(fn (array $row) => [
            $row['operator'],
            $row['sales_count'],
            (float) $row['revenue'],
            $this->reports->formatMargin($row['share']),
        ])->all();

        return new class($rows, ['Sold By', 'Sales', 'Gross Sales', 'Share']) implements FromArray, ShouldAutoSize, WithHeadings, WithTitle
        {
            public function __construct(private array $rows, private array $headings) {}

            public function array(): array
            {
                return $this->rows;
            }

            public function headings(): array
            {
                return $this->headings;
            }

            public function title(): string
            {
                return 'Sales by Operator';
            }
        };
    }

    private function expenseSheet()
    {
        $rows = collect($this->report['expenseRows'])->map(fn (array $row) => [
            $row['category'],
            $row['count'],
            (float) $row['amount'],
            is_null($row['budget']) ? null : (float) $row['budget'],
            is_null($row['variance']) ? null : (float) $row['variance'],
            $this->reports->formatBudgetUsage($row['usage']),
        ])->all();

        return new class($rows, ['Category', 'Count', 'Amount', 'Budget', 'Variance', 'Usage']) implements FromArray, ShouldAutoSize, WithHeadings, WithTitle
        {
            public function __construct(private array $rows, private array $headings) {}

            public function array(): array
            {
                return $this->rows;
            }

            public function headings(): array
            {
                return $this->headings;
            }

            public function title(): string
            {
                return 'Expenses by Category';
            }
        };
    }
}
