<?php

declare(strict_types=1);

require __DIR__ . '/database.php';

function cellWidth(string $text): int
{
    return function_exists('mb_strwidth') ? mb_strwidth($text, 'UTF-8') : preg_match_all('/./us', $text);
}

function printTable(array $headers, array $rows): void
{
    $widths = array_map('cellWidth', $headers);
    foreach ($rows as $row) {
        foreach ($row as $column => $cell) {
            $widths[$column] = max($widths[$column], cellWidth($cell));
        }
    }

    $border = static function (string $left, string $middle, string $right) use ($widths): string {
        $parts = array_map(static fn (int $width): string => str_repeat('─', $width + 2), $widths);

        return $left . implode($middle, $parts) . $right . PHP_EOL;
    };
    $line = static function (array $row) use ($widths): string {
        $parts = [];
        foreach ($row as $column => $cell) {
            $padding = str_repeat(' ', $widths[$column] - cellWidth($cell));
            $parts[] = $column === 4 ? $padding . $cell : $cell . $padding;
        }

        return '│ ' . implode(' │ ', $parts) . ' │' . PHP_EOL;
    };

    echo $border('┌', '┬', '┐'), $line($headers), $border('├', '┼', '┤');
    foreach ($rows as $row) {
        echo $line($row);
    }
    echo $border('└', '┴', '┘');
}

try {
    $database = openDatabase();
    $mechanics = loadMechanics($database);

    echo 'Мастера СТО', PHP_EOL;
    foreach ($mechanics as $id => $name) {
        printf("  %d. %s\n", $id, $name);
    }
    if ($mechanics === []) {
        echo 'В базе пока нет мастеров.', PHP_EOL;
    }

    echo 'Номер мастера (Enter — все работы): ';
    $input = fgets(STDIN);
    if ($input === false) {
        throw new RuntimeException('Не удалось прочитать номер мастера из терминала.');
    }
    echo PHP_EOL;

    $id = validateMechanic($input, $mechanics);
    $jobs = loadCompletedWorks($database, $id);
    if ($jobs === []) {
        echo 'Выполненных работ для выбранного фильтра нет.', PHP_EOL;
    } else {
        printTable(['№ мастера', 'ФИО', 'Дата работы', 'Услуга', 'Стоимость'], array_map('workCells', $jobs));
    }
} catch (PDOException $error) {
    fwrite(STDERR, 'Ошибка SQLite: ' . $error->getMessage() . PHP_EOL);
    exit(1);
} catch (InvalidArgumentException | RuntimeException $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
