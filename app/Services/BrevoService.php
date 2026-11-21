<?php

namespace App\Services;

use App\Contracts\EmailSender;
use App\Contracts\SmsSender;
use App\Exceptions\MessagingException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * The only class that knows Brevo (API v3): transactional e-mails (templates or HTML) and SMS.
 * Logs carry the endpoint, the HTTP status and Brevo's error code, never an address, a number,
 * a message body or the API key.
 */
class BrevoService implements EmailSender, SmsSender
{
    /** Brevo accepts an alphanumeric sender of at most 11 characters, or a number of at most 15 digits. */
    public const SMS_SENDER_PATTERN = '/^(?=.*[A-Za-z])[A-Za-z0-9]{1,11}$|^[0-9]{1,15}$/D';

    public function emailConfigured(): bool
    {
        return filled(config('services.brevo.api_key')) && filled(config('services.brevo.sender_email'));
    }

    public function templateId(string $template): ?int
    {
        $id = (int) config('services.brevo.templates.'.$template);

        return $id > 0 ? $id : null;
    }

    public function sendTemplate(string $email, ?string $name, int $templateId, array $params): void
    {
        $this->post('/smtp/email', [
            'sender' => $this->sender(),
            'to' => [$this->address(['email' => $email, 'name' => $name])],
            'templateId' => $templateId,
            'params' => $params === [] ? new \stdClass : $params,
        ]);
    }

    public function sendHtml(array $to, string $subject, ?string $html, ?string $text, array $cc = [], array $bcc = [], ?array $replyTo = null): void
    {
        $payload = array_filter([
            'sender' => $this->sender(),
            'to' => array_map($this->address(...), $to),
            'cc' => array_map($this->address(...), $cc),
            'bcc' => array_map($this->address(...), $bcc),
            'replyTo' => $replyTo ? $this->address($replyTo) : null,
            'subject' => $subject,
            'htmlContent' => $html,
            'textContent' => $text,
        ], fn ($value) => $value !== null && $value !== []);
        $this->post('/smtp/email', $payload);
    }

    public function smsConfigured(): bool
    {
        return filled(config('services.brevo.api_key')) && preg_match(self::SMS_SENDER_PATTERN, (string) config('services.brevo.sms_sender')) === 1;
    }

    public function sendSms(string $phone, string $content, string $tag): void
    {
        if (! $this->smsConfigured()) {
            throw new MessagingException('Brevo SMS is not configured (API key or a valid BREVO_SMS_SENDER is missing).');
        }
        $this->post('/transactionalSMS/sms', [
            'sender' => (string) config('services.brevo.sms_sender'),
            'recipient' => ltrim($phone, '+'),
            'content' => $content,
            'type' => 'transactional',
            'tag' => $tag,
            'unicodeEnabled' => false,
        ]);
    }

    /** @return array{email: string, name?: string} */
    private function sender(): array
    {
        return $this->address(['email' => (string) config('services.brevo.sender_email'), 'name' => config('services.brevo.sender_name')]);
    }

    /**
     * @param  array{email: string, name?: string|null}  $address
     * @return array{email: string, name?: string}
     */
    private function address(array $address): array
    {
        $name = trim((string) ($address['name'] ?? ''));

        return $name === '' ? ['email' => $address['email']] : ['email' => $address['email'], 'name' => $name];
    }

    /** @param array<string, mixed> $payload */
    private function post(string $endpoint, array $payload): Response
    {
        $key = (string) config('services.brevo.api_key');
        if ($key === '') {
            throw new MessagingException('Brevo is not configured (BREVO_API_KEY is missing).');
        }
        try {
            $response = Http::withHeaders(['api-key' => $key])->acceptJson()->asJson()->connectTimeout(5)->timeout(15)
                ->post(rtrim((string) config('services.brevo.base_url'), '/').$endpoint, $payload);
        } catch (ConnectionException) {
            Log::warning('Brevo unreachable', ['endpoint' => $endpoint]);

            throw new MessagingException('Brevo is unreachable ('.$endpoint.').');
        }
        if (! $response->successful()) {
            $code = $response->json('code');
            Log::warning('Brevo request refused', ['endpoint' => $endpoint, 'status' => $response->status(), 'code' => is_string($code) ? $code : null]);

            throw new MessagingException('Brevo refused the request ('.$endpoint.', HTTP '.$response->status().').');
        }

        return $response;
    }
}
