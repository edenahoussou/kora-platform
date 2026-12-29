<?php

declare(strict_types=1);

use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\Tracing\Span;
use Sentry\Tracing\SpanContext;

it('keeps sentry disabled without a dsn so the app runs normally', function (): void {
    config(['sentry.dsn' => null]);

    $this->get('/up')->assertOk();
});

it('never sends default pii to sentry', function (): void {
    expect(config('sentry.send_default_pii'))->toBeFalse();
});

it('masks the query string of outgoing calls in sentry breadcrumbs', function (): void {
    $scrub = config('sentry.before_breadcrumb');
    $breadcrumb = new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_HTTP, 'http', null, [
        'url' => 'https://smsapi.moov.bj:8443/sendmsg/api',
        'http.query' => 'password=not-a-real-password&text=Code+123456',
    ]);

    expect($scrub($breadcrumb)->getMetadata())->toBe([
        'url' => 'https://smsapi.moov.bj:8443/sendmsg/api',
        'http.query' => '[masqué]',
    ]);

    $withoutQuery = new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'log', 'ok');
    expect($scrub($withoutQuery))->toBe($withoutQuery);
});

it('masks the query string of outgoing calls in sentry transactions', function (): void {
    $span = new Span(SpanContext::make()->setData([
        'http.query' => 'apikey=not-a-real-api-key',
        'http.request.method' => 'GET',
    ]));
    $event = Event::createTransaction();
    $event->setSpans([$span]);

    config('sentry.before_send_transaction')($event);

    expect($event->getSpans()[0]->getData())->toBe([
        'http.query' => '[masqué]',
        'http.request.method' => 'GET',
    ]);
});
