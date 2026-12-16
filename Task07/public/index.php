<?php

declare(strict_types=1);

require dirname(__DIR__) . '/database.php';

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$mechanics = [];
$jobs = [];
$selectedId = null;
$error = null;
$ready = false;

try {
    $database = openDatabase();
    $mechanics = loadMechanics($database);
    $ready = true;
    $selectedId = validateMechanic($_GET['mechanic_id'] ?? '', $mechanics);
    $jobs = loadCompletedWorks($database, $selectedId);
} catch (InvalidArgumentException $exception) {
    http_response_code(400);
    $error = $exception->getMessage();
} catch (PDOException $exception) {
    http_response_code(500);
    error_log($exception->getMessage());
    $error = 'Не удалось прочитать данные из базы SQLite.';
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
    <title>Выполненные работы СТО</title>
    <link rel="stylesheet" href="style.css">
</head>
<body>
    <header><div class="container"><strong>СТО</strong> <span>Журнал работ</span></div></header>
    <main class="container">
        <h1>Выполненные работы</h1>
        <?php if ($ready): ?>
            <form method="get">
                <label for="mechanic">Мастер
                    <select id="mechanic" name="mechanic_id">
                        <option value="">Все мастера</option>
                        <?php foreach ($mechanics as $id => $name): ?>
                            <option value="<?= h((string) $id) ?>"<?php if ($id === $selectedId): ?> selected<?php endif; ?>><?= h($id . ' — ' . $name) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <button type="submit">Показать</button>
            </form>
        <?php endif; ?>

        <?php if ($error !== null): ?>
            <p class="notice error" role="alert"><?= h($error) ?></p>
        <?php elseif ($jobs === []): ?>
            <p class="notice">Выполненных работ для выбранного фильтра нет.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table aria-label="Список выполненных работ">
                    <thead>
                        <tr>
                            <th scope="col">№ мастера</th>
                            <th scope="col">ФИО</th>
                            <th scope="col">Дата работы</th>
                            <th scope="col">Услуга</th>
                            <th scope="col" class="amount">Стоимость</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($jobs as $job): ?>
                            <?php [$id, $name, $date, $service, $price] = workCells($job); ?>
                            <tr>
                                <td><?= h($id) ?></td>
                                <td><?= h($name) ?></td>
                                <td class="date"><time datetime="<?= h($date) ?>"><?= h($date) ?></time></td>
                                <td><?= h($service) ?></td>
                                <td class="amount"><?= h($price) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr>
                            <th scope="row" colspan="4">Итого за работы · <?= count($jobs) ?></th>
                            <td class="amount"><?= h(formatPrice(array_sum(array_column($jobs, 'price_kopecks')))) ?></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        <?php endif; ?>
    </main>
</body>
</html>
