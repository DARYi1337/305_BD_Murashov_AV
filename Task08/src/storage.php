<?php

declare(strict_types=1);

final class FormError extends RuntimeException {}

function connectDatabase(): PDO
{
    if (!class_exists(PDO::class) || !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        throw new RuntimeException('В PHP нужно включить расширение pdo_sqlite.');
    }

    $path = dirname(__DIR__) . '/data/sto.sqlite';
    if (!is_file($path) || !is_writable($path)) {
        throw new RuntimeException('База SQLite недоступна. Проверь файл в каталоге data.');
    }

    $db = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $db->exec('PRAGMA foreign_keys = ON');
    $db->exec('PRAGMA busy_timeout = 4000');

    return $db;
}

function query(PDO $db, string $sql, array $parameters = []): PDOStatement
{
    $statement = $db->prepare($sql);
    $statement->execute($parameters);

    return $statement;
}

function writeTransaction(PDO $db, callable $save): void
{
    $db->exec('BEGIN IMMEDIATE');
    try {
        $save();
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    }
}

function field(array $request, string $name): string
{
    $value = $request[$name] ?? '';

    return is_string($value) ? trim($value, " \t\r\n") : '';
}

function positiveId(mixed $value): ?int
{
    if (!is_string($value)) {
        return null;
    }
    $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

    return $id === false ? null : $id;
}

function personName(string $value, string $label, bool $required = true): string
{
    if (($required && $value === '') || preg_match('/^[^\x00-\x1f\x7f]{0,100}$/uD', $value) !== 1) {
        throw new FormError('Проверь поле «' . $label . '» (до 100 символов).');
    }

    return $value;
}

function masterName(array $master): string
{
    return trim($master['last_name'] . ' ' . $master['first_name'] . ' ' . ($master['patronymic'] ?? ''));
}

function serviceCatalog(PDO $db): array
{
    return query($db, 'SELECT id, name, duration_minutes, price_kopecks FROM services ORDER BY name, id')->fetchAll();
}

function activeMasters(PDO $db, ?int $serviceId = null): array
{
    $sql = "SELECT m.id, m.last_name, m.first_name, m.patronymic, m.hired_on, m.dismissed_on
            FROM mechanics AS m
            WHERE m.hired_on <= date('now', 'localtime')
              AND (m.dismissed_on IS NULL OR m.dismissed_on >= date('now', 'localtime'))";
    $parameters = [];
    if ($serviceId !== null) {
        $sql .= ' AND EXISTS (SELECT 1 FROM mechanic_services AS skill
                              WHERE skill.mechanic_id = m.id AND skill.service_id = ?)';
        $parameters[] = $serviceId;
    }

    return query($db, $sql . ' ORDER BY m.last_name, m.first_name, m.id', $parameters)->fetchAll();
}

function findById(array $rows, ?int $id): ?array
{
    foreach ($rows as $row) {
        if ((int) $row['id'] === $id) {
            return $row;
        }
    }

    return null;
}

function addMaster(PDO $db, array $input): void
{
    $lastName = personName(field($input, 'last_name'), 'Фамилия');
    $firstName = personName(field($input, 'first_name'), 'Имя');
    $patronymic = personName(field($input, 'patronymic'), 'Отчество', false);
    $percentage = filter_var(field($input, 'commission'), FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 0, 'max_range' => 100],
    ]);
    if ($percentage === false) {
        throw new FormError('Укажи целый процент от 0 до 100.');
    }

    $values = $input['services'] ?? null;
    $catalog = serviceCatalog($db);
    if (!is_array($values) || $values === [] || count($values) > count($catalog)) {
        throw new FormError('Выбери одну или несколько услуг.');
    }
    $serviceIds = [];
    foreach ($values as $value) {
        $id = positiveId($value);
        if (findById($catalog, $id) === null) {
            throw new FormError('Список услуг изменился. Выбери услуги из справочника.');
        }
        $serviceIds[$id] = $id;
    }

    writeTransaction($db, function () use ($db, $lastName, $firstName, $patronymic, $percentage, $serviceIds): void {
        query($db, 'INSERT INTO mechanics(last_name, first_name, patronymic, commission_percent) VALUES (?, ?, ?, ?)',
            [$lastName, $firstName, $patronymic === '' ? null : $patronymic, $percentage]);
        $masterId = (int) $db->lastInsertId();
        $skill = $db->prepare('INSERT INTO mechanic_services(mechanic_id, service_id) VALUES (?, ?)');
        foreach ($serviceIds as $serviceId) {
            $skill->execute([$masterId, $serviceId]);
        }
    });
}


function upcomingAppointments(PDO $db): array
{
    $sql = "SELECT a.id, a.starts_at, a.ends_at, c.full_name, m.last_name, m.first_name, m.patronymic,
                   GROUP_CONCAT(s.name, ', ') AS services
            FROM appointments AS a
            JOIN customers AS c ON c.id = a.customer_id
            JOIN mechanic_shifts AS sh ON sh.id = a.shift_id
            JOIN mechanics AS m ON m.id = sh.mechanic_id
            JOIN appointment_services AS line ON line.appointment_id = a.id
            JOIN services AS s ON s.id = line.service_id
            WHERE a.status = 'scheduled' AND a.ends_at > strftime('%Y-%m-%d %H:%M', 'now', 'localtime')
            GROUP BY a.id
            ORDER BY a.starts_at, a.id
            LIMIT 10";

    return query($db, $sql)->fetchAll();
}
