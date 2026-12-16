<form class="card editor" method="post" action="?page=mechanic">
    <input type="hidden" name="csrf" value="<?= h($token) ?>">
    <div class="fields name-fields">
        <label>Фамилия
            <input name="last_name" maxlength="100" autocomplete="family-name" required value="<?= h(field($input, 'last_name')) ?>">
        </label>
        <label>Имя
            <input name="first_name" maxlength="100" autocomplete="given-name" required value="<?= h(field($input, 'first_name')) ?>">
        </label>
        <label>Отчество <small>необязательно</small>
            <input name="patronymic" maxlength="100" autocomplete="additional-name" value="<?= h(field($input, 'patronymic')) ?>">
        </label>
    </div>
    <label class="percent">Процент от выручки
        <input type="number" name="commission" min="0" max="100" step="1" required value="<?= h(field($input, 'commission')) ?>">
    </label>
    <fieldset>
        <legend>Услуги мастера</legend>
        <div class="options">
            <?php $checkedServices = is_array($input['services'] ?? null) ? $input['services'] : []; ?>
            <?php foreach ($services as $item): ?>
                <label class="choice">
                    <input type="checkbox" name="services[]" value="<?= (int) $item['id'] ?>"<?php if (in_array((string) $item['id'], $checkedServices, true)): ?> checked<?php endif; ?>>
                    <span><?= h($item['name']) ?></span>
                    <small><?= (int) $item['duration_minutes'] ?> мин</small>
                </label>
            <?php endforeach; ?>
        </div>
        <?php if ($services === []): ?><p>В справочнике пока нет услуг.</p><?php endif; ?>
    </fieldset>
    <button type="submit"<?php if ($services === []): ?> disabled<?php endif; ?>>Сохранить мастера</button>
</form>
