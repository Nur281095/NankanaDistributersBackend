<x-filament-panels::page>
    {{ $this->form }}

    @php($summary = $this->getSummary())

    @foreach ([
        'Points' => [
            'Issued' => number_format($summary['issued']),
            'Redeemed' => number_format($summary['redeemed']),
            'Manual adjustments' => number_format($summary['adjusted']),
            'Outstanding at end date' => number_format($summary['outstanding']),
        ],
        'Cost on delivered shop orders' => [
            'Sales (items total)' => 'Rs '.number_format($summary['sales'], 2),
            'Points discount' => 'Rs '.number_format($summary['discount'], 2).' ('.number_format($summary['discount_percent'], 2).'% of sales)',
            'Gift cost' => 'Rs '.number_format($summary['gift_cost'], 2).' ('.number_format($summary['gift_cost_percent'], 2).'% of sales)',
        ],
    ] as $heading => $rows)
        <x-filament::section :heading="$heading">
            <table style="width: 100%">
                @foreach ($rows as $label => $value)
                    <tr>
                        <td style="padding: 0.25rem 0">{{ $label }}</td>
                        <td style="padding: 0.25rem 0; text-align: right; font-weight: 600">{{ $value }}</td>
                    </tr>
                @endforeach
            </table>
        </x-filament::section>
    @endforeach
</x-filament-panels::page>
