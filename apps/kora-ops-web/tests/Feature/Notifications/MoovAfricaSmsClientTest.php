<?php

use App\Modules\Notifications\Jobs\SendSmsJob;
use App\Modules\Notifications\Models\NotificationLog;
use App\Modules\Notifications\Services\Sms\MoovAfricaSmsClient;
use App\Modules\Notifications\Services\Sms\MoovAfricaSmsException;
use App\Modules\Notifications\Services\Sms\SmsClientRouter;
use App\Modules\Settings\Settings\IntegrationsSettings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function moovTestSettings(bool $enabled = true): IntegrationsSettings
{
    $settings = new IntegrationsSettings;
    $settings->moovEnabled = $enabled;
    $settings->moovUsername = 'test-moov-user';
    $settings->moovPassword = 'not-a-real-password';
    $settings->moovApiKey = 'not-a-real-api-key';
    $settings->moovSenderId = 'KORAEXPRESS';
    $settings->moovBaseUrl = 'https://smsapi.moov.bj:8443';

    return $settings;
}

function moovXmlSuccess(string $referenceNumber = '4533533'): string
{
    return "<EntryPoint><ReferenceNumber>{$referenceNumber}</ReferenceNumber><ErrorCode>0</ErrorCode><ErrorMessage>SUCCES</ErrorMessage><RemoteIP>51.255.196.129</RemoteIP></EntryPoint>";
}

function moovXmlError(int $code, string $message): string
{
    return "<EntryPoint><ReferenceNumber>0</ReferenceNumber><ErrorCode>{$code}</ErrorCode><ErrorMessage>{$message}</ErrorMessage><RemoteIP>51.255.196.129</RemoteIP></EntryPoint>";
}

it('reports as configured only when all required fields are present', function (): void {
    expect(app(MoovAfricaSmsClient::class)->isConfigured())->toBeFalse();

    app()->instance(IntegrationsSettings::class, moovTestSettings(enabled: false));
    expect(app(MoovAfricaSmsClient::class)->isConfigured())->toBeFalse();

    app()->instance(IntegrationsSettings::class, moovTestSettings());
    expect(app(MoovAfricaSmsClient::class)->isConfigured())->toBeTrue();
});

it('sends a GET request with the correct query parameters', function (): void {
    app()->instance(IntegrationsSettings::class, moovTestSettings());
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response(moovXmlSuccess('9876543'), 200)]);

    $result = app(MoovAfricaSmsClient::class)->send('2290164656548', 'Test OTP 123456', 'ref-001');

    expect($result)->toBe([
        'message_id' => '9876543',
        'credits_used' => null,
        'duplicate' => false,
    ]);

    Http::assertSent(function (Request $request): bool {
        parse_str(parse_url($request->url(), PHP_URL_QUERY), $params);

        return str_contains($request->url(), 'smsapi.moov.bj:8443/sendmsg/api')
            && $params['username'] === 'test-moov-user'
            && $params['apikey'] === 'not-a-real-api-key'
            && $params['src'] === 'KORAEXPRESS'
            && $params['dst'] === '2290164656548'
            && $params['text'] === 'Test OTP 123456'
            && $params['refnumber'] === 'ref-001'
            && $params['type'] === 'web';
    });
});

it('uses a generated uuid as refnumber when no externalId is provided', function (): void {
    app()->instance(IntegrationsSettings::class, moovTestSettings());
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response(moovXmlSuccess(), 200)]);

    app(MoovAfricaSmsClient::class)->send('2290164656548', 'Test');

    Http::assertSent(function (Request $request): bool {
        parse_str(parse_url($request->url(), PHP_URL_QUERY), $params);

        return isset($params['refnumber']) && strlen($params['refnumber']) > 0;
    });
});

it('sends the recipient without the plus sign, in the ten-digit Benin format', function (string $recipient, string $expected): void {
    app()->instance(IntegrationsSettings::class, moovTestSettings());
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response(moovXmlSuccess(), 200)]);

    app(MoovAfricaSmsClient::class)->send($recipient, 'Test');

    Http::assertSent(function (Request $request) use ($expected): bool {
        parse_str(parse_url($request->url(), PHP_URL_QUERY), $params);

        return $params['dst'] === $expected;
    });
})->with([
    'international' => ['+2290164656548', '2290164656548'],
    'already without plus' => ['2290164656548', '2290164656548'],
    'spaced' => ['+229 01 64 65 65 48', '2290164656548'],
    'former eight-digit number' => ['+22964656548', '2290164656548'],
    'foreign number' => ['+22890123456', '22890123456'],
]);

it('throws MoovAfricaSmsException on a non-zero error code', function (int $code, string $message): void {
    app()->instance(IntegrationsSettings::class, moovTestSettings());
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response(moovXmlError($code, $message), 200)]);

    expect(fn () => app(MoovAfricaSmsClient::class)->send('2290164656548', 'Test'))
        ->toThrow(MoovAfricaSmsException::class);
})->with([
    'bad account (20)' => [20, 'COMPTE INVALIDE'],
    'bad password (21)' => [21, 'MOT DE PASSE INVALIDE'],
    'ip not authorized (22)' => [22, 'IP NON AUTORISEE'],
    'bad api key (29)' => [29, 'CLE API INVALIDE'],
    'account inactive (30)' => [30, 'COMPTE INACTIF'],
    'forbidden sender (33)' => [33, 'EXPEDITEUR INTERDIT'],
]);

it('marks database unavailable error as retryable', function (): void {
    app()->instance(IntegrationsSettings::class, moovTestSettings());
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response(moovXmlError(25, 'BASE INDISPONIBLE'), 200)]);

    try {
        app(MoovAfricaSmsClient::class)->send('2290164656548', 'Test');
        $this->fail('Exception attendue');
    } catch (MoovAfricaSmsException $exception) {
        expect($exception->shouldRetry())->toBeTrue()
            ->and($exception->errorCode())->toBe(25);
    }
});

it('marks authentication errors as not retryable', function (int $code): void {
    app()->instance(IntegrationsSettings::class, moovTestSettings());
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response(moovXmlError($code, 'ERREUR'), 200)]);

    try {
        app(MoovAfricaSmsClient::class)->send('2290164656548', 'Test');
        $this->fail('Exception attendue');
    } catch (MoovAfricaSmsException $exception) {
        expect($exception->shouldRetry())->toBeFalse();
    }
})->with([20, 21, 22, 29, 30, 33]);

it('throws unavailable and marks as retryable on connection timeout', function (): void {
    app()->instance(IntegrationsSettings::class, moovTestSettings());
    Http::preventStrayRequests();
    Http::fake(['*' => fn () => throw new ConnectionException('timed out')]);

    try {
        app(MoovAfricaSmsClient::class)->send('2290164656548', 'Test');
        $this->fail('Exception attendue');
    } catch (MoovAfricaSmsException $exception) {
        expect($exception->shouldRetry())->toBeTrue()
            ->and($exception->errorCode())->toBeNull();
    }
});

it('throws fromInvalidResponse when XML cannot be parsed', function (): void {
    app()->instance(IntegrationsSettings::class, moovTestSettings());
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response('not xml at all <<<', 200)]);

    expect(fn () => app(MoovAfricaSmsClient::class)->send('2290164656548', 'Test'))
        ->toThrow(MoovAfricaSmsException::class, 'invalide');
});

it('routes to Moov client when moovEnabled is true', function (): void {
    $settings = moovTestSettings();
    app()->instance(IntegrationsSettings::class, $settings);

    Http::preventStrayRequests();
    Http::fake(['*smsapi.moov.bj*' => Http::response(moovXmlSuccess(), 200)]);

    $result = app(SmsClientRouter::class)->send('2290164656548', 'Test via router');

    expect($result['duplicate'])->toBeFalse();
    Http::assertSentCount(1);
});

it('routes to Conexteo by default when moovEnabled is false', function (): void {
    $settings = new IntegrationsSettings;
    $settings->moovEnabled = false;
    $settings->conexteoEnabled = true;
    $settings->conexteoAppId = 'app-id';
    $settings->conexteoApiKey = 'api-key';
    $settings->conexteoSender = 'KoraExpress';
    app()->instance(IntegrationsSettings::class, $settings);

    Http::preventStrayRequests();
    Http::fake(['api.conexteo.com/*' => Http::response(['message_id' => 'c1', 'credits_used' => 1.0])]);

    $result = app(SmsClientRouter::class)->send('+22997000000', 'Test via router');

    expect($result['message_id'])->toBe('c1');
    Http::assertSentCount(1);
});

it('delivers queued SMS through Moov when it is the active provider', function (): void {
    app()->instance(IntegrationsSettings::class, moovTestSettings());
    Http::preventStrayRequests();
    Http::fake(['*smsapi.moov.bj*' => Http::response(moovXmlSuccess(), 200)]);

    SendSmsJob::dispatchSync('+2290164656548', 'Votre trajet est confirmé.', 'key-1', 'reservation_confirmed');

    Http::assertSentCount(1);
    expect(NotificationLog::query()->where('channel', 'sms')->sole()->status)->toBe('sent');
});

it('logs a definitive Moov rejection without retrying the queued SMS', function (): void {
    app()->instance(IntegrationsSettings::class, moovTestSettings());
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response(moovXmlError(33, 'EXPEDITEUR INTERDIT'), 200)]);

    SendSmsJob::dispatchSync('+2290164656548', 'Votre trajet est confirmé.', 'key-1', 'reservation_confirmed');

    expect(NotificationLog::query()->where('channel', 'sms')->sole()->status)->toBe('failed');
});
