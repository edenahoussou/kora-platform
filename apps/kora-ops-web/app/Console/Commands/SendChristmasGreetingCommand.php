<?php

namespace App\Console\Commands;

use App\Modules\Notifications\Jobs\SendSeasonGreetingSmsJob;
use App\Modules\Notifications\Notifications\PassengerInboxNotification;
use App\Modules\Notifications\Services\FirebaseMessagingClient;
use App\Modules\Notifications\Services\SeasonGreetingAudience;
use App\Modules\Notifications\Services\Sms\SmsClientContract;
use App\Modules\Notifications\Services\Sms\SmsText;
use App\Modules\Settings\Settings\GeneralSettings;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * Christmas wishes to the year's travellers. Without `--send` it only counts.
 *
 * Sending requires `KORA_CHRISTMAS_GREETING_YEAR` to name the current year,
 * so an approval given once never fires again the following Christmas.
 */
class SendChristmasGreetingCommand extends Command
{
    private const TYPE = 'christmas_greeting';

    protected $signature = 'passengers:christmas-greeting {--send : Envoie réellement les messages}';

    protected $description = 'Vœux de Noël aux voyageurs de l’année (app ou SMS). Simulation par défaut.';

    public function handle(
        SeasonGreetingAudience $audience,
        FirebaseMessagingClient $firebase,
        SmsClientContract $sms,
        GeneralSettings $settings,
    ): int {
        $today = CarbonImmutable::now(SeasonGreetingAudience::TIMEZONE);
        $year = $today->year;
        $recipients = $audience->resolve($year);
        $smsPerMinute = (int) config('kora.christmas_greeting_sms_per_minute');
        $smsText = $this->smsText($year, trim((string) $settings->supportCallPhone));

        $blockers = array_keys(array_filter([
            'Firebase n’est pas configuré.' => ! $firebase->isServerConfigured(),
            'Aucun fournisseur SMS n’est activé et complet (Paramètres > Intégrations).' => ! $sms->isConfigured(),
            'Le téléphone du support manque (Paramètres > Général).' => blank($settings->supportCallPhone),
            'Le SMS dépasse un segment de 160 caractères GSM-7.' => $smsText === null,
        ]));

        $this->table(['Canal', 'Destinataires'], [
            ['App (message dans la boîte de réception)', count($recipients['app'])],
            ['  dont notification push', count(array_filter($recipients['app'], $audience->acceptsPush(...)))],
            ['SMS', count($recipients['sms'])],
            ['  dont numéros hors Bénin', count(array_filter($recipients['sms'], fn (string $phone): bool => ! str_starts_with($phone, '+229')))],
            ['Réservations sans contact ou SMS refusé', $recipients['unreachable']],
            ['Réservations écartées (suppression de compte)', $recipients['erased']],
        ]);
        $this->line(sprintf('Rythme : %d SMS par minute, soit environ %d min.', $smsPerMinute, ceil(count($recipients['sms']) / $smsPerMinute)));
        $this->line('SMS : '.($smsText ?? '(indisponible)'));

        foreach ($blockers as $blocker) {
            $this->warn($blocker);
        }

        if (! $this->option('send')) {
            $this->info('Simulation : aucun message envoyé.');

            return self::SUCCESS;
        }

        if ((int) config('kora.christmas_greeting_year') !== $year || $today->format('m-d') !== '12-25') {
            $this->error("Envoi refusé : il faut être le 25 décembre et avoir KORA_CHRISTMAS_GREETING_YEAR={$year}.");

            return self::FAILURE;
        }

        if ($blockers !== [] || $smsText === null) {
            $this->error('Envoi refusé : corrigez les points ci-dessus.');

            return self::FAILURE;
        }

        foreach ($recipients['app'] as $user) {
            $firstName = Str::before(trim($user->name), ' ');

            Notification::sendNow($user, new PassengerInboxNotification(
                dedupeKey: self::TYPE.':'.$year,
                type: self::TYPE,
                title: $firstName === '' ? 'Joyeux Noël !' : "Joyeux Noël, {$firstName} !",
                message: 'Merci d’avoir voyagé avec KORA EXPRESS cette année. Belles fêtes à vous et à vos proches.',
            ));
        }

        foreach ($recipients['sms'] as $index => $phone) {
            // Evenly spread; the job's rate limiter then enforces the cap.
            SendSeasonGreetingSmsJob::dispatch(
                recipient: $phone,
                content: $smsText,
                dedupeKey: self::TYPE.":{$year}:{$phone}",
                type: self::TYPE,
                referenceType: self::TYPE,
                referenceId: $year,
            )->delay(now()->addSeconds(intdiv($index * 60, $smsPerMinute)));
        }

        $this->info(sprintf('%d message(s) dans l’app et %d SMS mis en file.', count($recipients['app']), count($recipients['sms'])));

        return self::SUCCESS;
    }

    /** Null rather than a truncated text: the support number closes the message. */
    private function smsText(int $year, string $supportPhone): ?string
    {
        $text = SmsText::normalize("Joyeux Noël ! Merci d’avoir voyagé avec KORA EXPRESS en {$year}. Retrouvez notre app sur App Store et Play Store. Support : {$supportPhone}");

        return str_ends_with($text, $supportPhone) && SmsText::isGsm7($text) ? $text : null;
    }
}
