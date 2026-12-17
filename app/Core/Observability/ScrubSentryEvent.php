<?php

declare(strict_types=1);

namespace App\Core\Observability;

use Sentry\Event;
use Sentry\EventHint;
use Sentry\Stacktrace;

/**
 * Last line of defence before an error report leaves the server.
 *
 * Only the error itself, the stack trace without its arguments, the HTTP method and the URL path are kept.
 * Secrets carried in the path (the password-reset token) are masked. Request bodies (contact form), query
 * strings, cookies, headers, visitor identity, breadcrumbs (which can echo log lines or SQL) and the
 * arguments of each stack frame (which can hold a password or a token) are dropped. Registered as static
 * callables so `config:cache` keeps working.
 */
final class ScrubSentryEvent
{
    public const FILTERED = '[Filtered]';

    public static function beforeSend(Event $event, ?EventHint $hint = null): Event
    {
        $request = $event->getRequest();
        $url = isset($request['url']) && is_string($request['url']) ? strtok($request['url'], '?') : null;

        $event->setRequest(array_filter([
            'method' => $request['method'] ?? null,
            'url' => $url === false || $url === null ? null : self::maskPath($url),
        ], static fn (mixed $value): bool => $value !== null));
        $event->setUser(null);
        $event->setBreadcrumb([]);
        $event->setExtra([]);
        $event->setServerName(null);

        self::dropFrameVars($event->getStacktrace());
        foreach ($event->getExceptions() as $exception) {
            self::dropFrameVars($exception->getStacktrace());
        }

        return $event;
    }

    /** Performance traces carry the same request URL and transaction name: same scrubbing. */
    public static function beforeSendTransaction(Event $transaction, ?EventHint $hint = null): Event
    {
        $transaction = self::beforeSend($transaction, $hint);
        $name = $transaction->getTransaction();
        if ($name !== null) {
            $transaction->setTransaction(self::maskPath($name));
        }

        return $transaction;
    }

    public static function maskPath(string $url): string
    {
        return (string) preg_replace('#(/reset-password/)[^/?\#]+#', '$1'.self::FILTERED, $url);
    }

    private static function dropFrameVars(?Stacktrace $stacktrace): void
    {
        foreach ($stacktrace?->getFrames() ?? [] as $frame) {
            $frame->setVars([]);
        }
    }
}
