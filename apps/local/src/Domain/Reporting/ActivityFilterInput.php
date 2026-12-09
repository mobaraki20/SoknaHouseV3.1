<?php
declare(strict_types=1);

namespace Sokna\Local\Domain\Reporting;

/** Reject malformed audit filters instead of silently widening an activity query. */
final class ActivityFilterInput
{
    public static function actorId(mixed $value): ?int
    {
        if ($value === null || $value === '') return null;
        if (!is_string($value) && !is_int($value)) {
            throw new ReportingException('invalid_actor_filter', 'شناسه کاربر در فیلتر فعالیت معتبر نیست.', 422);
        }
        $raw = trim((string)$value);
        if ($raw === '') return null;
        if (!preg_match('/^[1-9][0-9]{0,15}$/D', $raw)) {
            throw new ReportingException('invalid_actor_filter', 'شناسه کاربر در فیلتر فعالیت معتبر نیست.', 422);
        }
        return (int)$raw;
    }

    public static function family(mixed $value): string
    {
        if ($value === null || $value === '') return '';
        if (!is_string($value)) {
            throw new ReportingException('invalid_family_filter', 'گروه رخداد در فیلتر فعالیت معتبر نیست.', 422);
        }
        $raw=trim($value);
        if ($raw === '') return '';
        if (strlen($raw)>64 || !preg_match('/^[a-z][a-z0-9_-]*$/D', $raw)) {
            throw new ReportingException('invalid_family_filter', 'گروه رخداد در فیلتر فعالیت معتبر نیست.', 422);
        }
        return $raw;
    }

    public static function pagination(mixed $value, string $field, int $default): int
    {
        $limits = ['limit'=>[1,100], 'offset'=>[0,10000]];
        if (!isset($limits[$field])) throw new \InvalidArgumentException('invalid_pagination_field');
        if ($value === null || $value === '') return $default;
        if (!is_string($value) && !is_int($value)) {
            throw new ReportingException('invalid_activity_pagination', 'صفحه‌بندی فعالیت معتبر نیست.', 422);
        }
        $raw=trim((string)$value);
        if (!preg_match('/^(0|[1-9][0-9]{0,4})$/D',$raw)) {
            throw new ReportingException('invalid_activity_pagination', 'صفحه‌بندی فعالیت معتبر نیست.', 422);
        }
        $number=(int)$raw;
        [$min,$max]=$limits[$field];
        if ($number<$min || $number>$max) {
            throw new ReportingException('invalid_activity_pagination', 'صفحه‌بندی فعالیت معتبر نیست.', 422);
        }
        return $number;
    }
}
