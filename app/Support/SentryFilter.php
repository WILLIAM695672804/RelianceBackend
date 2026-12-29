<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\Logs\Log;
use Sentry\UserDataBag;

/** Dernier passage avant l'envoi à Sentry : données personnelles et volume. */
class SentryFilter
{
    /** Envois par heure pour une même erreur : une panne répétée n'épuise pas le quota mensuel. */
    private const MAX_PER_HOUR = 20;

    public static function beforeSend(Event $event, ?EventHint $hint = null): ?Event
    {
        if ($hint?->exception && self::overLimit($hint->exception)) {
            return null;
        }

        foreach ($event->getExceptions() as $exception) {
            $exception->setValue(self::scrub($exception->getValue()));
            foreach ($exception->getStacktrace()?->getFrames() ?? [] as $frame) {
                // Arguments des fonctions : mots de passe, jetons…
                $frame->setVars([]);
            }
        }
        if ($event->getMessage() !== null) {
            $event->setMessage(self::scrub($event->getMessage()));
        }

        return self::anonymize($event);
    }

    public static function beforeSendTransaction(Event $event): ?Event
    {
        foreach ($event->getSpans() as $span) {
            $span->setDescription($span->getDescription() === null ? null : self::scrub($span->getDescription()));
        }

        return self::anonymize($event);
    }

    public static function beforeSendLog(Log $log): ?Log
    {
        $log->setBody(self::scrub($log->getBody()));
        foreach ($log->attributes()->toSimpleArray() as $name => $value) {
            if (in_array($name, ['ip', 'email', 'phone'], true)) {
                $log->setAttribute($name, '[masqué]');
            } elseif (is_string($value)) {
                $log->setAttribute($name, self::scrub($value));
            }
        }

        return $log;
    }

    private static function anonymize(Event $event): Event
    {
        $request = $event->getRequest();
        $event->setRequest(array_filter([
            'method' => $request['method'] ?? null,
            'url' => isset($request['url']) ? strtok($request['url'], '?') : null,
        ]));

        // Identifiant interne seul ; hasUser() n'interroge pas la base, peut-être en panne.
        $event->setUser(auth()->hasUser() ? UserDataBag::createFromUserIdentifier((string) auth()->id()) : null);

        return $event;
    }

    public static function scrub(string $text): string
    {
        // Laravel insère les valeurs dans la requête SQL ; PostgreSQL les répète après DETAIL.
        $text = preg_replace(['/\bSQL: .*/s', '/\bDETAIL: .*/s'], ['SQL: [masqué])', 'DETAIL: [masqué]'], $text);

        return preg_replace(
            ['/[\w.+-]+@[\w-]+\.[\w.-]+/u', '/-?\d{1,3}\.\d{4,}/', '/(?<![\w-])\+?\d(?:[ .-]?\d){7,13}(?![\w-])/'],
            ['[adresse]', '[position]', '[numéro]'],
            $text
        ) ?? '[message illisible]';
    }

    private static function overLimit(\Throwable $e): bool
    {
        try {
            $key = 'sentry:'.sha1(get_class($e).$e->getFile().$e->getLine());
            Cache::add($key, 0, 3600);

            return Cache::increment($key) > self::MAX_PER_HOUR;
        } catch (\Throwable) {
            return false;
        }
    }
}
