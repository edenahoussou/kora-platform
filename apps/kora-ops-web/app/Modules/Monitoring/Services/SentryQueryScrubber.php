<?php

namespace App\Modules\Monitoring\Services;

use Sentry\Breadcrumb;
use Sentry\Event;

/**
 * Retire de Sentry les paramètres d'URL des appels sortants. Certains
 * fournisseurs, comme Moov, imposent d'y placer le mot de passe, la clé API et
 * le texte du SMS, donc le code OTP.
 */
final class SentryQueryScrubber
{
    private const string KEY = 'http.query';

    private const string MASK = '[masqué]';

    public static function breadcrumb(Breadcrumb $breadcrumb): Breadcrumb
    {
        return filled($breadcrumb->getMetadata()[self::KEY] ?? null)
            ? $breadcrumb->withMetadata(self::KEY, self::MASK)
            : $breadcrumb;
    }

    public static function transaction(Event $event): Event
    {
        foreach ($event->getSpans() as $span) {
            if (filled($span->getData(self::KEY))) {
                $span->setData([self::KEY => self::MASK]);
            }
        }

        return $event;
    }
}
