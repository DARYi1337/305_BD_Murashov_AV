<?php

declare(strict_types=1);

function localNow(PDO $db): string
{
    return (string) query($db, "SELECT strftime('%Y-%m-%d %H:%M', 'now', 'localtime')")->fetchColumn();
}

function parseTime(string $value, string $format): ?DateTimeImmutable
{
    if (str_contains($value, "\0")) {
        return null;
    }
    $parsed = DateTimeImmutable::createFromFormat('!' . $format, $value, new DateTimeZone('UTC'));

    return $parsed !== false && $parsed->format($format) === $value ? $parsed : null;
}

function addShift(PDO $db, array $input): void
{
    $masterId = positiveId($input['mechanic_id'] ?? null);
    $start = parseTime(field($input, 'starts_at'), 'Y-m-d\TH:i');
    $end = parseTime(field($input, 'ends_at'), 'Y-m-d\TH:i');
    if ($start === null || $end === null || $start >= $end) {
        throw new FormError('Проверь время смены. Конец должен быть позже начала.');
    }

    writeTransaction($db, function () use ($db, $masterId, $start, $end): void {
        $master = findById(activeMasters($db), $masterId);
        if ($master === null) {
            throw new FormError('Выбери работающего мастера из списка.');
        }
        $startsAt = $start->format('Y-m-d H:i');
        $endsAt = $end->format('Y-m-d H:i');
        $dismissal = $master['dismissed_on'] === null ? null : parseTime($master['dismissed_on'], 'Y-m-d');
        if ($start->format('Y-m-d') < $master['hired_on'] || ($dismissal !== null && $end > $dismissal->modify('+1 day'))) {
            throw new FormError('Смена должна попадать в период работы мастера.');
        }
        $overlap = query($db, 'SELECT 1 FROM mechanic_shifts WHERE mechanic_id = ? AND starts_at < ? AND ends_at > ? LIMIT 1',
            [$masterId, $endsAt, $startsAt])->fetchColumn();
        if ($overlap !== false) {
            throw new FormError('У мастера уже есть смена в это время.');
        }
        query($db, 'INSERT INTO mechanic_shifts(mechanic_id, starts_at, ends_at) VALUES (?, ?, ?)',
            [$masterId, $startsAt, $endsAt]);
    });
}

function upcomingShifts(PDO $db): array
{
    return query($db, "SELECT s.starts_at, s.ends_at, m.last_name, m.first_name, m.patronymic
                       FROM mechanic_shifts AS s JOIN mechanics AS m ON m.id = s.mechanic_id
                       WHERE s.ends_at > strftime('%Y-%m-%d %H:%M', 'now', 'localtime')
                       ORDER BY s.starts_at, m.last_name LIMIT 8")->fetchAll();
}

function nextShiftDate(PDO $db, int $masterId, string $now): string
{
    $today = substr($now, 0, 10);
    $next = query($db, 'SELECT date(starts_at) FROM mechanic_shifts WHERE mechanic_id = ? AND ends_at > ? ORDER BY starts_at LIMIT 1',
        [$masterId, $now])->fetchColumn();

    return $next === false ? $today : max($today, $next);
}

function freeSlots(PDO $db, array $master, array $service, DateTimeImmutable $date, string $now): array
{
    $dayStart = $date->format('Y-m-d H:i');
    $dayEnd = $date->modify('+1 day')->format('Y-m-d H:i');
    $masterId = (int) $master['id'];
    $shifts = query($db, 'SELECT id, starts_at, ends_at FROM mechanic_shifts
                          WHERE mechanic_id = ? AND starts_at < ? AND ends_at > ? ORDER BY starts_at, id',
        [$masterId, $dayEnd, max($dayStart, $now)])->fetchAll();
    if ($shifts === []) {
        return [];
    }

    $lastEnd = max(array_column($shifts, 'ends_at'));
    $busy = query($db, "SELECT a.starts_at, a.ends_at FROM appointments AS a
                         JOIN mechanic_shifts AS s ON s.id = a.shift_id
                         WHERE s.mechanic_id = ? AND a.status <> 'cancelled'
                           AND a.starts_at < ? AND a.ends_at > ? ORDER BY a.starts_at",
        [$masterId, $lastEnd, max($dayStart, $now)])->fetchAll();

    $lowerBound = max($date->getTimestamp(), parseTime($now, 'Y-m-d H:i')->getTimestamp() + 60);
    $dayEndSeconds = $date->modify('+1 day')->getTimestamp();
    $duration = (int) $service['duration_minutes'] * 60;
    $dismissal = $master['dismissed_on'] === null ? null : parseTime($master['dismissed_on'], 'Y-m-d');
    $slots = [];
    foreach ($shifts as $shift) {
        $shiftStart = parseTime($shift['starts_at'], 'Y-m-d H:i')->getTimestamp();
        $shiftEnd = parseTime($shift['ends_at'], 'Y-m-d H:i')->getTimestamp();
        if ($dismissal !== null) {
            $shiftEnd = min($shiftEnd, $dismissal->modify('+1 day')->getTimestamp());
        }

        // Сетка начинается в начале смены. Запись может закончиться ровно в её конце.
        $step = 15 * 60;
        $offset = max(0, $lowerBound - $shiftStart);
        $first = $shiftStart + intdiv($offset + $step - 1, $step) * $step;
        for ($time = $first; $time < $dayEndSeconds && $time + $duration <= $shiftEnd; $time += $step) {
            $start = gmdate('Y-m-d H:i', $time);
            $end = gmdate('Y-m-d H:i', $time + $duration);
            foreach ($busy as $appointment) {
                if ($appointment['starts_at'] >= $end) {
                    break;
                }
                if ($start < $appointment['ends_at']) {
                    continue 2;
                }
            }
            $slots[$start] ??= ['shift_id' => (int) $shift['id'], 'start' => $start, 'end' => $end];
        }
    }
    ksort($slots);

    return $slots;
}

function addAppointment(PDO $db, array $input): void
{
    $serviceId = positiveId($input['service_id'] ?? null);
    $masterId = positiveId($input['mechanic_id'] ?? null);
    $date = parseTime(field($input, 'date'), 'Y-m-d');
    $chosenStart = field($input, 'slot');
    $name = personName(field($input, 'customer_name'), 'Имя клиента');
    $rawPhone = field($input, 'phone');
    $phone = preg_replace('/[ ()-]/', '', $rawPhone);
    if (preg_match('/^\+?[0-9]{7,15}$/D', $phone) !== 1) {
        throw new FormError('Укажи телефон клиента, от 7 до 15 цифр.');
    }
    if ($serviceId === null || $masterId === null || $date === null || $chosenStart === '') {
        throw new FormError('Выбери услугу, мастера, дату и свободное время.');
    }

    writeTransaction($db, function () use ($db, $serviceId, $masterId, $date, $chosenStart, $name, $phone): void {
        $service = findById(serviceCatalog($db), $serviceId);
        $master = findById(activeMasters($db, $serviceId), $masterId);
        if ($service === null || $master === null) {
            throw new FormError('Этот мастер сейчас не оказывает выбранную услугу.');
        }
        // Под блокировкой записи проверяем слот заново на случай другой брони.
        $slot = freeSlots($db, $master, $service, $date, localNow($db))[$chosenStart] ?? null;
        if ($slot === null) {
            throw new FormError('Это время уже недоступно. Выбери другой интервал.');
        }

        $customerId = query($db, 'SELECT id FROM customers WHERE full_name = ? AND phone = ? ORDER BY id LIMIT 1',
            [$name, $phone])->fetchColumn();
        if ($customerId === false) {
            query($db, 'INSERT INTO customers(full_name, phone) VALUES (?, ?)', [$name, $phone]);
            $customerId = (int) $db->lastInsertId();
        }
        query($db, 'INSERT INTO appointments(shift_id, customer_id, starts_at, ends_at) VALUES (?, ?, ?, ?)',
            [$slot['shift_id'], $customerId, $slot['start'], $slot['end']]);
        $appointmentId = (int) $db->lastInsertId();
        query($db, 'INSERT INTO appointment_services(appointment_id, service_id, duration_minutes) VALUES (?, ?, ?)',
            [$appointmentId, $serviceId, $service['duration_minutes']]);
    });
}
