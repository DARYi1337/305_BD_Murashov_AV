<form class="card editor" method="get" id="booking-filters">
    <input type="hidden" name="page" value="booking">
    <div class="fields booking-fields">
        <label>Услуга
            <select name="service_id" required>
                <option value="">Выбери услугу</option>
                <?php foreach ($services as $item): ?>
                    <option value="<?= (int) $item['id'] ?>"<?php if ($service !== null && $service['id'] === $item['id']): ?> selected<?php endif; ?>><?= h($item['name']) ?> · <?= (int) $item['duration_minutes'] ?> мин</option>
                <?php endforeach; ?>
            </select>
        </label>
        <?php if ($service !== null): ?>
            <label>Мастер
                <select name="mechanic_id"<?php if ($masters === []): ?> disabled<?php endif; ?>>
                    <option value=""><?= $masters === [] ? 'Нет подходящих мастеров' : 'Выбери мастера' ?></option>
                    <?php foreach ($masters as $item): ?>
                        <option value="<?= (int) $item['id'] ?>"<?php if ($master !== null && $master['id'] === $item['id']): ?> selected<?php endif; ?>><?= h(masterName($item)) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        <?php endif; ?>
        <?php if ($master !== null): ?>
            <label>Дата
                <input type="date" name="date" min="<?= h($today) ?>" value="<?= h($date) ?>">
            </label>
        <?php endif; ?>
    </div>
    <button class="secondary" type="submit">Обновить список</button>
</form>

<?php if ($master !== null && $slots === []): ?>
    <p class="empty">На выбранную дату нет свободного времени. Выбери другую дату или мастера.</p>
<?php elseif ($slots !== []): ?>
    <form class="card editor booking-confirm" method="post" action="?page=booking">
        <h2><?= h($service['name']) ?> · <?= h(masterName($master)) ?></h2>
        <div><?= h($date) ?> · <?= (int) $service['duration_minutes'] ?> мин · <?= number_format((int) $service['price_kopecks'] / 100, 2, ',', ' ') ?> ₽</div>
        <input type="hidden" name="csrf" value="<?= h($token) ?>">
        <input type="hidden" name="service_id" value="<?= (int) $service['id'] ?>">
        <input type="hidden" name="mechanic_id" value="<?= (int) $master['id'] ?>">
        <input type="hidden" name="date" value="<?= h($date) ?>">
        <label>Свободное время
            <select name="slot" required>
                <option value="">Выбери интервал</option>
                <?php foreach ($slots as $slot): ?>
                    <?php $ends = substr($slot['end'], 0, 10) === $date ? substr($slot['end'], 11) : $slot['end']; ?>
                    <option value="<?= h($slot['start']) ?>"<?php if (field($input, 'slot') === $slot['start']): ?> selected<?php endif; ?>><?= h(substr($slot['start'], 11) . ' – ' . $ends) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <div class="fields">
            <label>Имя клиента
                <input name="customer_name" maxlength="100" required value="<?= h(field($input, 'customer_name')) ?>">
            </label>
            <label>Телефон
                <input type="tel" name="phone" maxlength="28" placeholder="+7 900 000-00-00" required value="<?= h(field($input, 'phone')) ?>">
            </label>
        </div>
        <button type="submit">Подтвердить запись</button>
    </form>
<?php endif; ?>
