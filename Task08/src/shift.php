<form class="card editor" method="post" action="?page=shift">
    <input type="hidden" name="csrf" value="<?= h($token) ?>">
    <label>Мастер
        <select name="mechanic_id" required>
            <option value="">Выбери мастера</option>
            <?php foreach ($masters as $item): ?>
                <option value="<?= (int) $item['id'] ?>"<?php if (positiveId($input['mechanic_id'] ?? null) === (int) $item['id']): ?> selected<?php endif; ?>><?= h(masterName($item)) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <div class="fields">
        <label>Начало смены
            <input type="datetime-local" name="starts_at" required value="<?= h(field($input, 'starts_at')) ?>">
        </label>
        <label>Конец смены
            <input type="datetime-local" name="ends_at" required value="<?= h(field($input, 'ends_at')) ?>">
        </label>
    </div>
    <button type="submit"<?php if ($masters === []): ?> disabled<?php endif; ?>>Сохранить смену</button>
</form>
<?php if ($shifts !== []): ?>
    <section class="schedule">
        <h2>Ближайшие смены</h2>
        <div class="card table-wrap">
            <table>
                <thead><tr><th scope="col">Мастер</th><th scope="col">Начало</th><th scope="col">Конец</th></tr></thead>
                <tbody>
                    <?php foreach ($shifts as $item): ?>
                        <tr><td><?= h(masterName($item)) ?></td><td><?= h($item['starts_at']) ?></td><td><?= h($item['ends_at']) ?></td></tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
<?php endif; ?>
