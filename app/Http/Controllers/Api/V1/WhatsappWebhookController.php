<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\Controller;
use App\Services\PhoneVerificationService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Throwable;

class WhatsappWebhookController extends Controller
{
    public function verify(Request $request): Response
    {
        $expected = (string) config('services.whatsapp.verify_token');

        // PHP turns the dots in hub.mode etc. into underscores.
        abort_unless(
            $expected !== ''
                && $request->query('hub_mode') === 'subscribe'
                && hash_equals($expected, (string) $request->query('hub_verify_token')),
            403,
        );

        return response((string) $request->query('hub_challenge'), 200, ['Content-Type' => 'text/plain']);
    }

    public function receive(Request $request, PhoneVerificationService $service): Response
    {
        $secret = (string) config('services.whatsapp.app_secret');

        abort_unless(
            $secret !== '' && hash_equals(
                'sha256='.hash_hmac('sha256', $request->getContent(), $secret),
                (string) $request->header('X-Hub-Signature-256'),
            ),
            403,
        );

        foreach ((array) $request->json('entry', []) as $entry) {
            foreach ((array) data_get($entry, 'changes', []) as $change) {
                foreach ((array) data_get($change, 'value.messages', []) as $message) {
                    $text = data_get($message, 'text.body');
                    $sender = data_get($message, 'from');

                    if (! is_string($text)) {
                        continue;
                    }

                    try {
                        $service->handleMessage($text, is_string($sender) ? $sender : null);
                    } catch (Throwable $exception) {
                        // Class only: the message and its bindings can hold phone numbers.
                        Log::error('WhatsApp webhook message failed.', ['exception' => $exception::class]);
                    }
                }
            }
        }

        return response('', 200);
    }
}
