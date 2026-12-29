<?php

namespace App\Http\Controllers\Gestion;

use App\Http\Controllers\Controller;
use App\Models\School;
use App\Services\BrevoService;
use App\Services\CodeDeliveryService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Envoi des codes par SMS et par e-mail, et suivi de leur réception. */
class CodeDeliveryController extends Controller
{
    public function __construct(private CodeDeliveryService $deliveries, private BrevoService $brevo) {}

    public function send(Request $request, School $school): JsonResponse
    {
        return $this->answer(fn () => $this->deliveries->send($school, $this->keys($request, $school)));
    }

    public function refresh(Request $request, School $school): JsonResponse
    {
        return $this->answer(fn () => $this->deliveries->refresh($school, $this->keys($request, $school)));
    }

    public function contact(Request $request, School $school): RedirectResponse
    {
        abort_if($school->inDirectory(), 404);
        $data = $request->validate(['key' => ['required', 'string', 'max:60'], 'phone' => ['nullable', 'string', 'max:30'], 'email' => ['nullable', 'email', 'max:120']],
            ['email.email' => 'Cette adresse e-mail est incorrecte.']);
        if (empty($data['phone']) && empty($data['email'])) {
            throw ValidationException::withMessages(['phone' => 'Écrivez un téléphone ou un e-mail.']);
        }
        if (! empty($data['phone']) && CodeDeliveryService::international($data['phone']) === null) {
            throw ValidationException::withMessages(['phone' => 'Ce numéro est incorrect. Exemple : 077 12 34 56.']);
        }
        $this->deliveries->saveContact($school, $data['key'], $data['phone'] ?? null, CodeDeliveryService::email($data['email'] ?? null));

        return redirect()->to(route('gestion.ecole.codes', $school).'#envoi')->with('ok', 'Contact enregistré.');
    }

    public function settings(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'key' => [$this->brevo->ready() ? 'nullable' : 'required', 'string', 'max:255'], 'sender' => ['required', 'string', 'max:11', 'regex:/^[A-Za-z0-9]+$/'], 'mail_from' => ['required', 'email', 'max:120'],
        ], ['key.required' => 'Collez la clé Brevo.', 'sender.regex' => 'Le nom affiché n\'a que des lettres et des chiffres, sans espace.', 'mail_from.email' => 'Cette adresse e-mail est incorrecte.']);
        $this->brevo->configure($data['key'] ?? null, $data['sender'], $data['mail_from']);

        return redirect()->to(route('gestion.reglages').'#envoi')->with('ok', 'Envoi des codes réglé. Faites un essai avant le premier envoi.');
    }

    /** Un message à soi-même, pour vérifier la clé, l'expéditeur et les crédits. */
    public function test(Request $request): RedirectResponse
    {
        $to = trim((string) $request->validate(['to' => ['required', 'string', 'max:120']], ['to.required' => 'Écrivez votre numéro ou votre e-mail.'])['to']);
        $mail = str_contains($to, '@');
        $address = $mail ? CodeDeliveryService::email($to) : CodeDeliveryService::international($to);
        if ($address === null) {
            throw ValidationException::withMessages(['to' => 'Ce numéro ou cet e-mail est incorrect.']);
        }
        try {
            $sent = $this->brevo->send(['essai' => ['channel' => $mail ? 'mail' : 'sms', 'to' => $address, 'name' => '', 'subject' => 'Essai Cartable241', 'text' => 'Cartable241 : l\'envoi des codes fonctionne.']]);
            $problem = $sent['stop'] ?? $sent['results']['essai']['reason'];
        } catch (DomainException $e) {
            $problem = $e->getMessage();
        }

        return redirect()->to(route('gestion.reglages').'#envoi')->with($problem === null ? 'ok' : 'error', $problem ?? 'Message d\'essai envoyé à '.$to.'. Vérifiez qu\'il arrive.');
    }

    /** @return list<string> */
    private function keys(Request $request, School $school): array
    {
        abort_if($school->inDirectory(), 404);

        return $request->validate(['keys' => ['required', 'array', 'max:'.CodeDeliveryService::BATCH], 'keys.*' => ['string', 'max:60']])['keys'];
    }

    private function answer(callable $work): JsonResponse
    {
        try {
            return response()->json(['count' => $work()]);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}
