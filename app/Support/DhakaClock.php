<?php

namespace App\Support;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class DhakaClock
{
    public const TIMEZONE = '+06:00';
    public const FORMAT = 'Y-m-d\TH:i:sP';

    public static function parse(string $timestamp): DateTimeImmutable
    {
        $dt = DateTimeImmutable::createFromFormat(self::FORMAT, $timestamp, new DateTimeZone(self::TIMEZONE));
        $errors = DateTimeImmutable::getLastErrors();
        $hasErrors = ($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0;
        if ($dt === false || $hasErrors || $dt->format(self::FORMAT) !== $timestamp) {
            throw new InvalidArgumentException('Invalid Dhaka timestamp: ' . $timestamp);
        }
        return $dt;
    }

    public static function toEpochSeconds(string $timestamp): int
    {
        return self::parse($timestamp)->getTimestamp();
    }

    public static function hourBucket(string $timestamp): string
    {
        return self::parse($timestamp)->format('Y-m-d\TH');
    }

    public static function dateString(string $timestamp): string
    {
        return self::parse($timestamp)->format('Y-m-d');
    }

    public static function calendarDateDiffDays(string $laterTimestamp, string $earlierDateYmd): int
    {
        $later = self::parse($laterTimestamp);
        $laterDate = new DateTimeImmutable($later->format('Y-m-d'), new DateTimeZone(self::TIMEZONE));
        $earlier = DateTimeImmutable::createFromFormat('!Y-m-d', $earlierDateYmd, new DateTimeZone(self::TIMEZONE));
        $errors = DateTimeImmutable::getLastErrors();
        $hasErrors = ($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0;
        if ($earlier === false || $hasErrors || $earlier->format('Y-m-d') !== $earlierDateYmd) {
            throw new InvalidArgumentException('Invalid date: ' . $earlierDateYmd);
        }
        $diffSeconds = $laterDate->getTimestamp() - $earlier->getTimestamp();
        return intdiv($diffSeconds, 86400);
    }

    public static function floorMinutes(int $laterEpochSeconds, int $earlierEpochSeconds): int
    {
                $diff = $laterEpochSeconds - $earlierEpochSeconds;
        if ($diff >= 0) {
            return intdiv($diff, 60);
        }
        return -intdiv(abs($diff) + 59, 60);
    }
}
