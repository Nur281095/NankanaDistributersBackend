<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Order {{ $slip['order_number'] }}</title>
    <style>
        @page {
            size: A4 portrait;
            margin: 236px 24px 168pt 24px;
        }

        * { box-sizing: border-box; }

        body {
            margin: 0;
            color: #111;
            font-family: Helvetica, Arial, sans-serif;
            font-size: 12px;
        }

        .bill-header {
            position: fixed;
            top: -218px;
            left: 0;
            right: 0;
        }

        .bill-footer {
            position: fixed;
            bottom: -154pt;
            left: 0;
            right: 0;
        }

        table { width: 100%; border-collapse: collapse; }

        .mast td { vertical-align: top; }
        .order-id { width: 34%; font-size: 13px; padding-top: 8px; }
        .logo-cell { width: 32%; text-align: center; }
        .logo-cell img { width: 78px; height: 78px; }
        .meta { width: 34%; }
        .meta table td { font-size: 12px; padding: 1px 0; vertical-align: top; }
        .meta .label { width: 78px; white-space: nowrap; }
        .meta .value { text-align: right; }

        .parties { margin-top: 14px; }
        .parties td { width: 50%; vertical-align: top; font-size: 12px; line-height: 1.45; }
        .parties .label { font-weight: bold; }
        .phone-next, .address-next { padding-left: 52px; }

        .notice {
            margin: 8px 0 6px;
            color: #d32f2f;
            font-size: 11px;
        }

        .lines { margin-top: 8px; }
        .lines th {
            background: #2f7eae;
            color: #fff;
            font-size: 11px;
            font-weight: bold;
            text-align: center;
            padding: 6px 4px;
        }
        .lines th.name { text-align: left; padding-left: 8px; }
        .lines td {
            padding: 5px 4px;
            font-size: 11px;
            vertical-align: top;
            text-align: center;
        }
        .lines td.name { text-align: left; padding-left: 8px; }
        .lines td.num { text-align: right; padding-right: 8px; }
        .lines tr.alt td { background: #f3f3f3; }
        .item-unit { color: #555; font-size: 10px; margin-top: 1px; }
        .oos { color: #d32f2f; font-size: 10px; margin-top: 2px; }

        .summary { margin-top: 16px; }
        .summary td { vertical-align: top; }
        .items-count { font-size: 13px; font-weight: bold; width: 46%; }
        .totals { width: 54%; text-align: right; font-size: 13px; line-height: 1.45; }
        .total-bill { color: #00a3c4; font-weight: bold; }
        .discount { color: #e53935; font-weight: bold; }
        .tax { color: #1b9e4b; font-weight: bold; }
        .final { color: #111; font-weight: bold; }

        .urdu-img { width: 547pt; height: 101pt; display: block; }
        .footer-bar td { vertical-align: middle; padding-top: 4px; font-size: 11px; }
        .software { color: #1a9b6c; width: 40%; line-height: 1.35; }
        .mark { width: 20%; text-align: center; }
        .mark img { width: 34px; height: 34px; }
        .page { width: 40%; text-align: right; font-size: 12px; }
        .page-number:before { content: counter(page) "/" counter(pages); }
    </style>
</head>
<body>
    <div class="bill-header">
        <table class="mast">
            <tr>
                <td class="order-id">Order ID: #{{ $slip['order_number'] }}</td>
                <td class="logo-cell">
                    <img src="{{ $forPdf ? public_path('images/bill/logo.jpg') : asset('images/bill/logo.jpg') }}" alt="Al Basit Traders">
                </td>
                <td class="meta">
                    <table>
                        <tr>
                            <td class="label">Date:</td>
                            <td class="value">{{ $slip['placed_at'] }}</td>
                        </tr>
                        @if ($slip['expected_delivery_date'])
                            <tr>
                                <td class="label">Deliver On:</td>
                                <td class="value">{{ $slip['expected_delivery_date'] }}</td>
                            </tr>
                        @endif
                        <tr>
                            <td class="label">Created By:</td>
                            <td class="value">{{ $slip['created_by'] }}</td>
                        </tr>
                    </table>
                </td>
            </tr>
        </table>

        <table class="parties">
            <tr>
                <td>
                    <div><span class="label">Name:</span> {{ $slip['business_name'] }}</div>
                    <div><span class="label">Phone:</span> {{ $slip['business_phones'][0] }}</div>
                    @foreach (array_slice($slip['business_phones'], 1) as $phone)
                        <div class="phone-next">{{ $phone }}</div>
                    @endforeach
                    <div><span class="label">Address:</span> {{ $slip['business_address'][0] }}</div>
                    @foreach (array_slice($slip['business_address'], 1) as $line)
                        <div class="address-next">{{ $line }}</div>
                    @endforeach
                </td>
                <td>
                    <div><span class="label">Name:</span> {{ $slip['customer_name'] }}</div>
                    <div><span class="label">Phone:</span> {{ $slip['customer_phone'] }}</div>
                    <div><span class="label">Address:</span> {{ $slip['customer_address'] }}</div>
                </td>
            </tr>
        </table>
    </div>

    @if ($slip['notice'])
        <div class="notice">{{ $slip['notice'] }}</div>
    @endif

    <table class="lines">
        <thead>
            <tr>
                <th style="width: 6%;">ID</th>
                <th class="name" style="width: 40%;">Product Name</th>
                <th style="width: 9%;">Count</th>
                <th style="width: 8%;">Perk</th>
                <th style="width: 12%;">Price</th>
                <th style="width: 12%;">Discount<br>(Rs)</th>
                <th style="width: 13%;">Total</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($slip['items'] as $index => $item)
                <tr class="{{ $index % 2 === 1 ? 'alt' : '' }}">
                    <td>{{ $index + 1 }}</td>
                    <td class="name">
                        {{ $item['name'] }}
                        @if ($item['unit'])
                            <div class="item-unit">{{ $item['unit'] }}</div>
                        @endif
                        @if ($item['is_out_of_stock'])
                            <div class="oos">Out of stock - not supplied</div>
                        @endif
                    </td>
                    <td>{{ $item['quantity'] }}</td>
                    <td></td>
                    <td class="num">{{ $item['unit_price'] }}</td>
                    <td class="num">{{ $item['discount'] }}</td>
                    <td class="num">{{ $item['line_total'] }}</td>
                </tr>
            @endforeach
            @if ($slip['gift'])
                <tr>
                    <td>{{ count($slip['items']) + 1 }}</td>
                    <td class="name">
                        {{ $slip['gift']['name'] }}
                        <div class="item-unit">Free gift for {{ $slip['gift']['points'] }} points</div>
                    </td>
                    <td>1</td>
                    <td></td>
                    <td class="num">0</td>
                    <td class="num">-</td>
                    <td class="num">0</td>
                </tr>
            @endif
        </tbody>
    </table>

    <table class="summary">
        <tr>
            <td class="items-count">Total Items: {{ $slip['total_items'] }}</td>
            <td class="totals">
                <div class="total-bill">Total Bill: {{ $slip['subtotal'] }} Rs</div>
                <div class="discount">{{ $slip['discount_points'] ? 'Points Discount ('.$slip['discount_points'].' pts)' : 'Discount' }}: {{ $slip['discount_amount'] }} Rs</div>
                @if ($slip['delivery_charges'])
                    <div>Delivery: {{ $slip['delivery_charges'] }} Rs</div>
                @endif
                <div class="tax">Filer Tax: {{ $slip['tax_percent'] }}</div>
                <div class="final">Final Bill: {{ $slip['grand_total'] }} Rs</div>
                @if ($slip['refund_due'])
                    <div class="discount">Refund Due: {{ $slip['refund_due'] }} Rs</div>
                @endif
            </td>
        </tr>
    </table>

    <div class="bill-footer">
        <img class="urdu-img" src="{{ $forPdf ? public_path('images/bill/footer-urdu.png') : asset('images/bill/footer-urdu.png') }}" alt="">
        <table class="footer-bar">
            <tr>
                <td class="software">
                    prepared by Smart POS<br>
                    Software Info: 0323 6315155
                </td>
                <td class="mark">
                    <img src="{{ $forPdf ? public_path('images/bill/footer-mark.png') : asset('images/bill/footer-mark.png') }}" alt="">
                </td>
                <td class="page">
                    @unless ($forPdf)
                        page: <span class="page-number"></span>
                    @endunless
                </td>
            </tr>
        </table>
    </div>

    @if ($forPdf)
        <script type="text/php">
            if (isset($pdf)) {
                $font = $fontMetrics->getFont('helvetica');
                $size = 10;
                $text = 'page: {PAGE_NUM}/{PAGE_COUNT}';
                $width = $fontMetrics->getTextWidth('page: 1/1', $font, $size);
                $pdf->page_text($pdf->get_width() - $width - 28, $pdf->get_height() - 42, $text, $font, $size, [0, 0, 0]);
            }
        </script>
    @endif

    @if ($autoPrint)
        <script>
            window.addEventListener('load', function () {
                window.print();
            });
        </script>
    @endif
</body>
</html>
