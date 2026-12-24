<?php

namespace App\Modules\Settings\Http\Controllers;

use App\Models\User;
use App\Modules\IdentityAccess\Data\UserStatus;
use App\Modules\Notifications\Services\NotificationLogRecorder;
use App\Modules\Notifications\Services\Sms\MoovAfricaSmsClient;
use App\Modules\Notifications\Services\Sms\MoovAfricaSmsException;
use App\Modules\Settings\Data\SettingsGroup;
use App\Modules\Settings\Http\Requests\SendTestSmsRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Throwable;

use function activity;
use function Illuminate\Support\enum_value;

final class IntegrationTestMoovSmsController
{
    public function __invoke(
        SendTestSmsRequest $request,
        MoovAfricaSmsClient $client,
        NotificationLogRecorder $recorder,
    ): RedirectResponse {
        $actor = $request->user();

        abort_unless($actor instanceof User && enum_value($actor->status) === UserStatus::Active->value, 403);

        Gate::forUser($actor)->authorize(SettingsGroup::Integrations->managePermission());

        if (! $client->isConfigured()) {
            return $this->flash('error', "Moov Africa n'est pas activé ou ses identifiants sont incomplets.");
        }

        $phone = $request->phone();
        $failureMessage = "L'envoi du SMS Moov Africa de test a échoué.";

        try {
            $result = $client->send($phone, 'KORA BUS : ceci est un SMS de test. Aucune action requise.');
            $recorder->recordSms($phone, 'test_sms_moov', 'sent', payload: [
                'message_id' => $result['message_id'],
                'credits_used' => $result['credits_used'],
                'duplicate' => $result['duplicate'],
            ]);
            $status = 'sent';
        } catch (Throwable $exception) {
            $recorder->recordSms($phone, 'test_sms_moov', 'failed', payload: ['error' => $exception->getMessage()]);
            $status = 'failed';

            if ($exception instanceof MoovAfricaSmsException) {
                $failureMessage = $exception->getMessage();
            }
        }

        activity('settings')
            ->causedBy($actor)
            ->event('settings.test_sms_moov')
            ->withProperties(['recipient' => $phone, 'status' => $status])
            ->log('settings.test_sms_moov');

        return $status === 'sent'
            ? $this->flash('success', 'SMS Moov Africa de test envoyé à '.$phone.'.')
            : $this->flash('error', $failureMessage);
    }

    private function flash(string $type, string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => $type, 'message' => $message]);

        return back();
    }
}
