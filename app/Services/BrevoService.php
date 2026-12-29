<?php

namespace App\Services;

use App\Models\Setting;
use DomainException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/** SMS et e-mails par Brevo. La clé se règle dans « Réglages » et reste chiffrée dans la base. */
class BrevoService
{
    private const URL = 'https://api.brevo.com/v3';

    public const DEFAULT_SENDER = 'Cartable241';

    private const RECEIVED = ['delivered', 'opened', 'clicks', 'loadedByProxy', 'replies', 'unsubscription', 'unsubscribed', 'spam'];

    private const FAILED = [
        'hardBounces' => 'Numéro ou adresse qui n\'existe pas.', 'softBounces' => 'Téléphone ou boîte mail injoignable.', 'bounces' => 'Non remis.',
        'blocked' => 'Bloqué par l\'opérateur ou la messagerie.', 'rejected' => 'Refusé par l\'opérateur.', 'skipped' => 'Non envoyé par Brevo.',
        'invalid' => 'Adresse incorrecte.', 'error' => 'Non remis.',
    ];

    private function key(): ?string
    {
        $saved = Setting::getValue('brevo_key');
        try {
            return $saved ? Crypt::decryptString($saved) : null;
        } catch (DecryptException) {
            return null;
        }
    }

    public function ready(): bool
    {
        return $this->key() !== null;
    }

    public function sender(): string
    {
        return Setting::getValue('sms_sender') ?: self::DEFAULT_SENDER;
    }

    public function mailFrom(): string
    {
        return Setting::getValue('mail_from') ?: (string) config('mail.from.address');
    }

    /** Une clé vide garde celle déjà enregistrée. */
    public function configure(?string $key, string $sender, string $mailFrom): void
    {
        if ($key) {
            Setting::putValue('brevo_key', Crypt::encryptString(trim($key)));
        }
        Setting::putValue('sms_sender', $sender);
        Setting::putValue('mail_from', $mailFrom);
    }

    /**
     * Un refus qui concerne une seule personne revient dans son résultat ; « stop » dit que plus rien ne peut partir.
     *
     * @param  array<string, array{channel: string, to: string, name: string, subject: string, text: string}>  $messages
     * @return array{results: array<string, array{id: ?string, reason: ?string}>, stop: ?string}
     */
    public function send(array $messages): array
    {
        $answers = $this->pool($messages, fn ($http, array $m) => $m['channel'] === 'sms'
            ? $http->post(self::URL.'/transactionalSMS/send', ['sender' => $this->sender(), 'recipient' => $m['to'], 'content' => Str::ascii($m['text'], 'fr'), 'type' => 'transactional'])
            : $http->post(self::URL.'/smtp/email', [
                'sender' => ['name' => 'Cartable241', 'email' => $this->mailFrom()], 'to' => [['email' => $m['to'], 'name' => Str::limit($m['name'], 60, '') ?: $m['to']]],
                'subject' => $m['subject'], 'htmlContent' => '<html><body style="font-family:sans-serif;font-size:16px;line-height:1.6">'.nl2br(e($m['text'])).'</body></html>',
            ]));

        $results = [];
        $stop = null;
        foreach ($answers as $id => $answer) {
            if ($answer instanceof Response && $answer->successful()) {
                $results[$id] = ['id' => (string) $answer->json('messageId'), 'reason' => null];
            } elseif ($answer instanceof Response && $answer->status() === 400 && $answer->json('code') !== 'not_enough_credits') {
                $results[$id] = ['id' => null, 'reason' => 'Refusé par Brevo : '.Str::limit((string) $answer->json('message'), 140)];
            } else {
                $stop ??= $this->explain($answer);
            }
        }

        return ['results' => $results, 'stop' => $stop];
    }

    /**
     * Où en est chaque message. Un message absent du résultat attend encore sa confirmation.
     *
     * @param  array<string, array{channel: string, to: string, id: string}>  $messages
     * @return array<string, array{received: bool, reason: ?string}>
     */
    public function outcomes(array $messages): array
    {
        $answers = $this->pool($messages, fn ($http, array $m) => $m['channel'] === 'sms'
            ? $http->get(self::URL.'/transactionalSMS/statistics/events', ['phoneNumber' => $m['to'], 'days' => 30, 'limit' => 100])
            : $http->get(self::URL.'/smtp/statistics/events', ['messageId' => $m['id'], 'days' => 30, 'limit' => 100]));

        $out = [];
        foreach ($answers as $id => $answer) {
            if (! $answer instanceof Response || ! $answer->successful()) {
                throw new DomainException($this->explain($answer));
            }
            $events = collect((array) $answer->json('events'))->filter(fn ($e) => (string) ($e['messageId'] ?? '') === $messages[$id]['id'])->pluck('event');
            if ($events->intersect(self::RECEIVED)->isNotEmpty()) {
                $out[$id] = ['received' => true, 'reason' => null];
            } elseif ($failure = $events->first(fn ($e) => isset(self::FAILED[$e]))) {
                $out[$id] = ['received' => false, 'reason' => self::FAILED[$failure]];
            }
        }

        return $out;
    }

    /**
     * @param  array<string, array<string, string>>  $messages
     * @return array<string, Response|Throwable>
     */
    private function pool(array $messages, callable $request): array
    {
        $key = $this->key() ?? throw new DomainException('L\'envoi n\'est pas activé. Ajoutez la clé Brevo dans « Réglages ».');

        return Http::pool(fn (Pool $pool) => array_map(
            fn (string $id) => $request($pool->as($id)->withHeaders(['api-key' => $key])->acceptJson()->timeout(20), $messages[$id]),
            array_map('strval', array_keys($messages)),
        ));
    }

    private function explain(mixed $answer): string
    {
        if (! $answer instanceof Response) {
            return 'Brevo ne répond pas. Vérifiez la connexion, puis réessayez.';
        }

        return match (true) {
            $answer->status() === 402 || $answer->json('code') === 'not_enough_credits' => 'Il n\'y a plus assez de crédits sur le compte Brevo.',
            in_array($answer->status(), [401, 403], true) => 'Brevo refuse la connexion : '.Str::limit((string) $answer->json('message'), 160),
            $answer->status() === 429 => 'Trop d\'envois à la fois. Attendez une minute, puis réessayez.',
            default => 'Brevo n\'a pas pu traiter l\'envoi (erreur '.$answer->status().'). Réessayez.',
        };
    }
}
