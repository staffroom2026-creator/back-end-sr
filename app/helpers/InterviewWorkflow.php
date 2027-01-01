<?php
/** Shared rules for direct and application interviews. Schedule times are WAT. */
final class InterviewWorkflow
{
    public const ZONE = 'Africa/Lagos';

    public static function text(array $data, string $key, int $max): ?string
    {
        $value = $data[$key] ?? '';
        if (!is_scalar($value) || mb_strlen((string)$value) > $max) {
            throw new InvalidArgumentException("Invalid $key");
        }
        $value = trim((string)$value);
        return $value === '' ? null : $value;
    }

    private static function timestamp(string $date, string $time): int
    {
        $input = "$date $time";
        $value = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $input, new DateTimeZone(self::ZONE));
        if (!$value || $value->format('Y-m-d H:i') !== $input) {
            throw new InvalidArgumentException('Use a valid date and time (YYYY-MM-DD, HH:MM Lagos time).');
        }
        return $value->getTimestamp();
    }

    private static function future(array $data, string $key, int $now): array
    {
        $date = self::text($data, $key . '_date', 10) ?? '';
        $time = self::text($data, $key . '_time', 8) ?? '';
        if (preg_match('/^\d{2}:\d{2}:00$/D', $time)) $time = substr($time, 0, 5);
        if (self::timestamp($date, $time) <= $now) {
            throw new InvalidArgumentException('Choose a future time (Africa/Lagos).');
        }
        return [$date, $time];
    }

    public static function schedule(array $data): array
    {
        [$date, $time] = self::future($data, 'interview', time());
        $type = self::text($data, 'interview_type', 10);
        if (!in_array($type, ['physical','virtual'], true)) throw new InvalidArgumentException('Invalid interview format.');
        $link = $type === 'virtual' ? self::text($data, 'meeting_link', 500) : null;
        $venue = $type === 'physical' ? self::text($data, 'venue', 500) : null;
        if ($type === 'virtual' && (!$link || !filter_var($link, FILTER_VALIDATE_URL)
            || strtolower(parse_url($link, PHP_URL_SCHEME) ?? '') !== 'https' || parse_url($link, PHP_URL_USER) !== null)) {
            throw new InvalidArgumentException('Provide a valid HTTPS meeting link.');
        }
        if ($type === 'physical' && !$venue) throw new InvalidArgumentException('Provide the interview venue.');
        $duration = filter_var($data['duration'] ?? 30, FILTER_VALIDATE_INT);
        if (!$duration || $duration < 1 || $duration > 1440) throw new InvalidArgumentException('Invalid interview duration.');
        $email = self::text($data, 'contact_email', 254);
        if ($email && !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Invalid contact email.');
        return [
            'interview_type'=>$type, 'interview_date'=>$date, 'interview_time'=>$time,
            'meeting_link'=>$link, 'venue'=>$venue, 'duration'=>$duration,
            'platform'=>$link ? self::text($data, 'platform', 100) : null,
            'instructions'=>self::text($data, 'instructions', 3000),
            'candidate_message'=>self::text($data, 'candidate_message', 3000),
            'template_name'=>self::text($data, 'template_name', 100),
            'contact_name'=>self::text($data, 'contact_name', 150),
            'contact_phone'=>self::text($data, 'contact_phone', 40), 'contact_email'=>$email
        ];
    }

    /** Input is a server-loaded, locked row. No actor, schedule or status is trusted from the request. */
    public static function transition(array $row, string $role, array $data, ?int $now = null): array
    {
        $now ??= time();
        $action = self::text($data, 'action', 50);
        $allowed = [
            'teacher'=>['accept','decline','request_another_time','withdraw_reschedule_request','keep_current_time','accept_proposed_time'],
            'school'=>['propose_time','approve_reschedule','decline_reschedule','cancel','mark_held','mark_no_show']
        ];
        if (!in_array($action, $allowed[$role] ?? [], true)) throw new InvalidArgumentException('Invalid interview action for this role.');
        $version = filter_var($data['version'] ?? null, FILTER_VALIDATE_INT);
        if (!$version || $version !== (int)$row['version']) throw new DomainException('This interview changed. Refresh before responding.');
        $response = $row['teacher_response'] ?: 'pending';
        if ($row['status'] !== 'scheduled' || $response === 'declined') throw new DomainException('Interview already closed.');
        $start = self::timestamp($row['interview_date'], substr($row['interview_time'],0,5));
        $by = $row['proposed_by'];
        $previous = $row['previous_response'] ?: 'pending';
        $next = [
            'status'=>'scheduled', 'teacher_response'=>$response, 'interview_date'=>$row['interview_date'],
            'interview_time'=>$row['interview_time'], 'proposed_date'=>null, 'proposed_time'=>null,
            'proposed_by'=>null, 'previous_response'=>null, 'response_message'=>self::text($data,'message',1000)
        ];
        switch ($action) {
            case 'mark_held':
            case 'mark_no_show':
                if ($start > $now || $by) throw new DomainException('Only record outcomes for past interviews without pending proposals.');
                $next['status'] = $action === 'mark_held' ? 'completed' : 'no_show';
                break;
            case 'cancel':
                $next['status'] = 'cancelled';
                $next['teacher_response'] = $by ? $previous : $response;
                break;
            case 'accept':
            case 'decline':
                if ($by || $start <= $now || ($action === 'accept' && $response === 'accepted')) throw new DomainException('No pending invitation for this time.');
                $next['teacher_response'] = $action === 'accept' ? 'accepted' : 'declined';
                break;
            case 'request_another_time':
            case 'propose_time':
                if ($by === $role || (!$by && $start <= $now)) throw new DomainException('No open time to reschedule.');
                [$date,$time] = self::future($data,'proposed',$now);
                if (self::timestamp($date,$time) === $start) throw new InvalidArgumentException('Choose a different time.');
                $next['proposed_date'] = $date;
                $next['proposed_time'] = $time;
                $next['proposed_by'] = $role;
                $next['previous_response'] = $by ? $previous : $response;
                $next['teacher_response'] = 'reschedule_requested';
                break;
            case 'approve_reschedule':
            case 'accept_proposed_time':
                if ($by !== ($role === 'teacher' ? 'school' : 'teacher')) throw new DomainException('No such proposal to approve.');
                [$next['interview_date'],$next['interview_time']] = self::future($row,'proposed',$now);
                $next['teacher_response'] = 'accepted';
                break;
            case 'withdraw_reschedule_request':
            case 'decline_reschedule':
            case 'keep_current_time':
                if ($by !== ($action === 'keep_current_time' ? 'school' : 'teacher')) throw new DomainException('No matching proposal.');
                $next['teacher_response'] = $previous;
                break;
        }
        return $next;
    }
}
