<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/storage.php';
require dirname(__DIR__) . '/src/schedule.php';

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

session_start();
$token = $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
$notice = $_SESSION['notice'] ?? null;
unset($_SESSION['notice']);

$pages = [
    'home' => ['СТО · Запись и график', ''],
    'mechanic' => ['Добавить мастера', 'ФИО, процент от выручки и список услуг.'],
    'shift' => ['Добавить смену', 'Выбор мастера, даты и времени работы.'],
    'booking' => ['Записать клиента', 'Подбор мастера и времени по услуге.'],
];
$page = field($_GET, 'page');
if (!isset($pages[$page])) {
    $page = 'home';
}
$error = null;
$ready = $page === 'home';
$services = $masters = $shifts = $slots = [];
$service = $master = null;
$date = $today = '';
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$input = $isPost ? $_POST : [];

try {
    $db = connectDatabase();
    if ($page === 'home') {
        $bookings = upcomingAppointments($db);
    } else {
        if ($isPost) {
            if (!hash_equals($token, field($input, 'csrf'))) {
                http_response_code(403);
                $error = 'Форма устарела. Обнови страницу и отправь её снова.';
            } else {
                try {
                    switch ($page) {
                        case 'mechanic':
                            addMaster($db, $input);
                            $_SESSION['notice'] = 'Мастер и его услуги сохранены.';
                            break;
                        case 'shift':
                            addShift($db, $input);
                            $_SESSION['notice'] = 'Смена добавлена в график.';
                            break;
                        case 'booking':
                            addAppointment($db, $input);
                            $_SESSION['notice'] = 'Клиент записан на ' . field($input, 'slot') . '.';
                            break;
                    }
                    header('Location: ?page=' . $page, true, 303);
                    exit;
                } catch (FormError $exception) {
                    http_response_code(422);
                    $error = $exception->getMessage();
                }
            }
        }

        if ($page === 'mechanic') {
            $services = serviceCatalog($db);
        } elseif ($page === 'shift') {
            $masters = activeMasters($db);
            $shifts = upcomingShifts($db);
        } else {
            $selection = $isPost ? $_POST : $_GET;
            $now = localNow($db);
            $today = substr($now, 0, 10);
            $services = serviceCatalog($db);
            $service = findById($services, positiveId($selection['service_id'] ?? null));
            if ($service !== null) {
                $masters = activeMasters($db, (int) $service['id']);
                $master = findById($masters, positiveId($selection['mechanic_id'] ?? null));
            }
            if ($master !== null) {
                $requestedDate = parseTime(field($selection, 'date'), 'Y-m-d');
                $date = $requestedDate === null ? nextShiftDate($db, (int) $master['id'], $now) : $requestedDate->format('Y-m-d');
                $slots = freeSlots($db, $master, $service, parseTime($date, 'Y-m-d'), $now);
            }
        }
        $ready = true;
    }
} catch (PDOException $exception) {
    error_log($exception->getMessage());
    http_response_code(500);
    $error = 'Не удалось выполнить операцию с базой данных. Попробуй снова.';
} catch (RuntimeException $exception) {
    http_response_code(500);
    $error = $exception->getMessage();
}
?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= h($pages[$page][0]) ?> · Лабораторная 8</title>
    <link rel="stylesheet" href="style.css">
    <script src="booking.js" defer></script>
</head>
<body>
    <header class="top">
        <div class="container bar">
            <a class="brand" href="./">СТО <span>Запись и график</span></a>
            <nav aria-label="Разделы">
                <?php foreach (['mechanic' => 'Мастера', 'shift' => 'График', 'booking' => 'Запись'] as $link => $title): ?>
                    <a href="?page=<?= h($link) ?>"<?php if ($link === $page): ?> aria-current="page"<?php endif; ?>><?= h($title) ?></a>
                <?php endforeach; ?>
            </nav>
        </div>
    </header>
    <main class="container">
        <?php if ($page === 'home'): ?>
            <section class="intro">
                <h1>Журнал автосервиса</h1>
            </section>
            <div class="cards">
                <?php foreach (array_slice($pages, 1, null, true) as $link => [$title, $description]): ?>
                    <a class="card launch" href="?page=<?= h($link) ?>">
                        <h2><?= h($title) ?><span aria-hidden="true">↗</span></h2>
                        <p><?= h($description) ?></p>
                    </a>
                <?php endforeach; ?>
            </div>
            <section class="bookings">
                <h2>Ближайшие записи</h2>
                <?php if ($error !== null): ?>
                    <p class="message error" role="alert"><?= h($error) ?></p>
                <?php elseif (!$bookings): ?>
                    <p class="empty">На ближайшие дни пока нет записей.</p>
                <?php else: ?>
                    <div class="card table-wrap">
                        <table>
                            <thead><tr><th>Дата и время</th><th>Клиент</th><th>Услуги</th><th>Мастер</th></tr></thead>
                            <tbody>
                                <?php foreach ($bookings as $entry): ?>
                                    <tr>
                                        <td><?= h($entry['starts_at']) ?></td>
                                        <td><?= h($entry['full_name']) ?></td>
                                        <td><?= h($entry['services']) ?></td>
                                        <td><?= h(masterName($entry)) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>
        <?php else: ?>
            <section class="intro inner">
                <h1><?= h($pages[$page][0]) ?></h1>
                <p><?= h($pages[$page][1]) ?></p>
            </section>
            <?php if ($notice !== null): ?>
                <p role="status" class="message success"><?= h($notice) ?></p>
            <?php endif; ?>
            <?php if ($error !== null): ?>
                <p role="alert" class="message error"><?= h($error) ?></p>
            <?php endif; ?>
            <?php if ($ready): ?>
                <?php require dirname(__DIR__) . '/src/' . $page . '.php'; ?>
            <?php endif; ?>
        <?php endif; ?>
    </main>
</body>
</html>
