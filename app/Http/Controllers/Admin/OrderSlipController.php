<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\Order;
use App\Services\OrderSlipBuilder;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

class OrderSlipController extends Controller
{
    public function __construct(
        private readonly OrderSlipBuilder $orderSlipBuilder,
    ) {}

    public function print(Order $order): View
    {
        $this->authorizeAdmin($order);

        return view('orders.slip', [
            'slip' => $this->orderSlipBuilder->build($order, $this->admin()),
            'autoPrint' => true,
            'forPdf' => false,
        ]);
    }

    public function download(Order $order): Response
    {
        $this->authorizeAdmin($order);
        $this->ensureFontDirectory();
        $slip = $this->orderSlipBuilder->build($order, $this->admin());

        return Pdf::loadView('orders.slip', [
            'slip' => $slip,
            'autoPrint' => false,
            'forPdf' => true,
        ])
            ->setPaper('a4')
            ->setOption('isHtml5ParserEnabled', true)
            ->setOption('isRemoteEnabled', false)
            ->setOption('isPhpEnabled', true)
            ->download($slip['filename']);
    }

    private function authorizeAdmin(Order $order): void
    {
        $admin = $this->admin();

        if (! $admin instanceof Admin || ! Gate::forUser($admin)->allows('view', $order)) {
            abort(Response::HTTP_FORBIDDEN);
        }
    }

    private function ensureFontDirectory(): void
    {
        $directory = storage_path('fonts');

        if (! is_dir($directory)) {
            mkdir($directory, 0755, true);
        }
    }

    private function admin(): ?Admin
    {
        $admin = auth('admin')->user();

        return $admin instanceof Admin ? $admin : null;
    }
}
