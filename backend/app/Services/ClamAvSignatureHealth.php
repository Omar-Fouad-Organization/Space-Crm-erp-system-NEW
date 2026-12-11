<?php

namespace App\Services;

/** clamd VERSION timestamps are UTC in the approved service configuration. */
final class ClamAvSignatureHealth
{
    public static function fresh(string $response, int $now): bool
    {
        if (!preg_match('/^ClamAV [0-9]+\.[0-9]+\.[0-9]+[^\/\r\n]*\/[1-9][0-9]*\/(.{1,80})$/D', $response, $match)) {
            return false;
        }
        $stamp = preg_replace('/\s+/', ' ', trim($match[1]));
        $date = \DateTimeImmutable::createFromFormat('!D M j H:i:s Y', $stamp, new \DateTimeZone('UTC'));
        $errors = \DateTimeImmutable::getLastErrors();
        if (!$date || ($errors && ($errors['warning_count'] || $errors['error_count'])) || $date->format('D M j H:i:s Y') !== $stamp) {
            return false;
        }
        $age = $now - $date->getTimestamp();

        return $age >= -300 && $age <= 172800;
    }
}
