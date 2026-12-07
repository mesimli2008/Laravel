<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class BrevoEmailService
{
    public function sendMailable(string $recipientEmail, Mailable $mailable, bool $isHtml = true): ?string
    {
        $apiKey = config('services.brevo.api_key');

        if (! is_string($apiKey) || $apiKey === '') {
            $message = 'BREVO_API_KEY is not configured.';
            Log::error('Brevo email delivery failed', ['message' => $message]);

            return $message;
        }

        $contentKey = $isHtml ? 'htmlContent' : 'textContent';
        $request = Http::connectTimeout(5)
            ->timeout(15)
            ->acceptJson()
            ->withHeaders(['api-key' => $apiKey]);

        if (app()->environment('local')) {
            $request->withoutVerifying();
        }

        try {
            $response = $request->post('https://api.brevo.com/v3/smtp/email', [
                'sender' => [
                    'name' => 'Zendo',
                    'email' => 'mesimlitunar2008@gmail.com',
                ],
                'to' => [
                    ['email' => $recipientEmail],
                ],
                'subject' => $mailable->envelope()->subject,
                $contentKey => $mailable->render(),
            ]);
        } catch (ConnectionException $exception) {
            Log::error('Brevo email delivery failed', ['message' => $exception->getMessage()]);

            return $exception->getMessage();
        }

        if ($response->failed()) {
            $message = $response->json('message');

            if (! is_string($message) || $message === '') {
                $message = $response->body() ?: 'Brevo returned HTTP '.$response->status().'.';
            }

            Log::error('Brevo email delivery failed', [
                'status' => $response->status(),
                'message' => $message,
            ]);

            return $message;
        }

        return null;
    }
}
