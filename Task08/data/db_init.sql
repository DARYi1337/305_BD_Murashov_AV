-- СТО. Лабораторная работа 6.
-- Выполнять в новой базе. Время смен и записей — местное, YYYY-MM-DD HH:MM.
-- Цена хранится в копейках, чтобы расчёты не зависели от округления REAL.
PRAGMA foreign_keys = ON;

BEGIN IMMEDIATE;

CREATE TABLE mechanics (
    id INTEGER PRIMARY KEY,
    last_name TEXT NOT NULL CHECK (trim(last_name) <> ''),
    first_name TEXT NOT NULL CHECK (trim(first_name) <> ''),
    patronymic TEXT CHECK (patronymic IS NULL OR trim(patronymic) <> ''),
    hired_on TEXT NOT NULL DEFAULT (date('now', 'localtime'))
        CHECK (date(hired_on, '+0 days') IS hired_on),
    -- Последний рабочий день. NULL означает, что мастер работает.
    dismissed_on TEXT CHECK (dismissed_on IS NULL OR (
        date(dismissed_on, '+0 days') IS dismissed_on AND dismissed_on >= hired_on
    )),
    commission_percent INTEGER NOT NULL CHECK (
        typeof(commission_percent) = 'integer' AND commission_percent BETWEEN 0 AND 100
    )
);

CREATE TABLE customers (
    id INTEGER PRIMARY KEY,
    full_name TEXT NOT NULL CHECK (trim(full_name) <> ''),
    phone TEXT NOT NULL CHECK (trim(phone) <> ''),
    UNIQUE (full_name, phone)
);

CREATE TABLE services (
    id INTEGER PRIMARY KEY,
    name TEXT NOT NULL UNIQUE CHECK (trim(name) <> ''),
    duration_minutes INTEGER NOT NULL CHECK (
        typeof(duration_minutes) = 'integer' AND duration_minutes > 0
    ),
    price_kopecks INTEGER NOT NULL CHECK (typeof(price_kopecks) = 'integer' AND price_kopecks >= 0)
);

CREATE TABLE mechanic_services (
    mechanic_id INTEGER NOT NULL REFERENCES mechanics(id) ON DELETE RESTRICT,
    service_id INTEGER NOT NULL REFERENCES services(id) ON DELETE RESTRICT,
    PRIMARY KEY (mechanic_id, service_id)
);

CREATE TABLE mechanic_shifts (
    id INTEGER PRIMARY KEY,
    mechanic_id INTEGER NOT NULL REFERENCES mechanics(id) ON DELETE RESTRICT,
    starts_at TEXT NOT NULL CHECK (strftime('%Y-%m-%d %H:%M', starts_at, '+0 seconds') IS starts_at),
    ends_at TEXT NOT NULL CHECK (strftime('%Y-%m-%d %H:%M', ends_at, '+0 seconds') IS ends_at),
    CHECK (starts_at < ends_at),
    UNIQUE (mechanic_id, starts_at)
);

CREATE TABLE appointments (
    id INTEGER PRIMARY KEY,
    shift_id INTEGER NOT NULL REFERENCES mechanic_shifts(id) ON DELETE RESTRICT,
    customer_id INTEGER NOT NULL REFERENCES customers(id) ON DELETE RESTRICT,
    starts_at TEXT NOT NULL CHECK (strftime('%Y-%m-%d %H:%M', starts_at, '+0 seconds') IS starts_at),
    ends_at TEXT NOT NULL CHECK (strftime('%Y-%m-%d %H:%M', ends_at, '+0 seconds') IS ends_at),
    status TEXT NOT NULL DEFAULT 'scheduled' CHECK (status IN ('scheduled', 'completed', 'cancelled')),
    CHECK (starts_at < ends_at)
);

CREATE TABLE appointment_services (
    appointment_id INTEGER NOT NULL REFERENCES appointments(id) ON DELETE CASCADE,
    service_id INTEGER NOT NULL REFERENCES services(id) ON DELETE RESTRICT,
    -- Длительность на момент записи может отличаться от текущей в справочнике.
    duration_minutes INTEGER NOT NULL CHECK (
        typeof(duration_minutes) = 'integer' AND duration_minutes > 0
    ),
    PRIMARY KEY (appointment_id, service_id)
);

CREATE TABLE completed_jobs (
    id INTEGER PRIMARY KEY,
    mechanic_id INTEGER NOT NULL,
    service_id INTEGER NOT NULL,
    -- NULL для выполненной работы без предварительной записи.
    appointment_id INTEGER,
    completed_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M', 'now', 'localtime'))
        CHECK (strftime('%Y-%m-%d %H:%M', completed_at, '+0 seconds') IS completed_at),
    -- Фактическая цена и процент на момент выполнения сохраняются для отчётов.
    price_kopecks INTEGER NOT NULL CHECK (typeof(price_kopecks) = 'integer' AND price_kopecks >= 0),
    commission_percent INTEGER NOT NULL CHECK (
        typeof(commission_percent) = 'integer' AND commission_percent BETWEEN 0 AND 100
    ),
    FOREIGN KEY (mechanic_id, service_id)
        REFERENCES mechanic_services(mechanic_id, service_id) ON DELETE RESTRICT,
    FOREIGN KEY (appointment_id, service_id)
        REFERENCES appointment_services(appointment_id, service_id) ON DELETE RESTRICT,
    UNIQUE (appointment_id, service_id)
);

-- График одного мастера не может содержать пересекающихся смен.
CREATE VIEW invalid_shifts AS
SELECT s.id
FROM mechanic_shifts AS s
JOIN mechanics AS m ON m.id = s.mechanic_id
WHERE date(s.starts_at) < m.hired_on
   OR s.ends_at > date(m.dismissed_on, '+1 day') || ' 00:00'
   OR EXISTS (
       SELECT 1 FROM mechanic_shifts AS other
       WHERE other.mechanic_id = s.mechanic_id AND other.id <> s.id
         AND s.starts_at < other.ends_at AND s.ends_at > other.starts_at
   );

CREATE TRIGGER check_shift_insert
AFTER INSERT ON mechanic_shifts
WHEN EXISTS (SELECT 1 FROM invalid_shifts WHERE id = NEW.id)
BEGIN
    SELECT RAISE(ABORT, 'Смена пересекается с другой сменой или выходит за период работы');
END;

CREATE TRIGGER check_shift_update
AFTER UPDATE ON mechanic_shifts
WHEN EXISTS (SELECT 1 FROM invalid_shifts WHERE id = NEW.id)
BEGIN
    SELECT RAISE(ABORT, 'Проверьте границы смены');
END;

CREATE INDEX idx_mechanics_name ON mechanics(last_name, first_name, id);
CREATE INDEX idx_mechanic_services_service ON mechanic_services(service_id, mechanic_id);
CREATE INDEX idx_appointments_shift_time ON appointments(shift_id, starts_at, ends_at);
CREATE INDEX idx_appointments_customer ON appointments(customer_id);
CREATE INDEX idx_appointment_services_service ON appointment_services(service_id);
CREATE INDEX idx_completed_jobs_mechanic_time ON completed_jobs(mechanic_id, completed_at);
CREATE INDEX idx_completed_jobs_time ON completed_jobs(completed_at);

-- Запись занимает полуоткрытый интервал [начало, конец).
-- Две записи могут стыковаться по времени, а отменённые записи слот освобождают.
CREATE VIEW invalid_appointments AS
SELECT a.id AS appointment_id
FROM appointments AS a
JOIN mechanic_shifts AS sh ON sh.id = a.shift_id
JOIN mechanics AS m ON m.id = sh.mechanic_id
WHERE (
    a.status <> 'cancelled'
    AND (
        a.starts_at < sh.starts_at OR a.ends_at > sh.ends_at
        OR date(a.starts_at) < m.hired_on
        OR (m.dismissed_on IS NOT NULL AND a.ends_at > (date(m.dismissed_on, '+1 day') || ' 00:00'))
        OR EXISTS (
            SELECT 1
            FROM appointments AS other
            JOIN mechanic_shifts AS other_shift ON other_shift.id = other.shift_id
            WHERE other_shift.mechanic_id = sh.mechanic_id
              AND other.id <> a.id AND other.status <> 'cancelled'
              AND other.starts_at < a.ends_at AND a.starts_at < other.ends_at
        )
    )
) OR EXISTS (
    SELECT 1
    FROM appointment_services AS line
    WHERE line.appointment_id = a.id AND NOT EXISTS (
        SELECT 1 FROM mechanic_services AS skill
        WHERE skill.mechanic_id = sh.mechanic_id AND skill.service_id = line.service_id
    )
) OR (
    SELECT COALESCE(SUM(line.duration_minutes), 0) * 60
    FROM appointment_services AS line
    WHERE line.appointment_id = a.id
) > CAST(strftime('%s', a.ends_at) AS INTEGER) - CAST(strftime('%s', a.starts_at) AS INTEGER)
OR EXISTS (
    SELECT 1 FROM completed_jobs AS job
    WHERE job.appointment_id = a.id
      AND (a.status = 'cancelled' OR job.mechanic_id <> sh.mechanic_id)
);

CREATE TRIGGER check_new_appointment
AFTER INSERT ON appointments
WHEN EXISTS (SELECT 1 FROM invalid_appointments WHERE appointment_id = NEW.id)
BEGIN
    SELECT RAISE(ABORT, 'Appointment is outside the shift or the mechanic is unavailable');
END;

CREATE TRIGGER check_updated_appointment
AFTER UPDATE OF shift_id, starts_at, ends_at, status ON appointments
WHEN EXISTS (SELECT 1 FROM invalid_appointments WHERE appointment_id = NEW.id)
BEGIN
    SELECT RAISE(ABORT, 'Appointment change conflicts with the schedule, services or completed work');
END;

-- Запись и её услуги добавляются в одной транзакции приложения.
CREATE TRIGGER check_new_appointment_service
AFTER INSERT ON appointment_services
WHEN EXISTS (SELECT 1 FROM invalid_appointments WHERE appointment_id = NEW.appointment_id)
BEGIN
    SELECT RAISE(ABORT, 'The service is unavailable for this mechanic or does not fit the slot');
END;

CREATE TRIGGER check_updated_appointment_service
AFTER UPDATE ON appointment_services
WHEN EXISTS (SELECT 1 FROM invalid_appointments WHERE appointment_id = NEW.appointment_id)
BEGIN
    SELECT RAISE(ABORT, 'The service is unavailable for this mechanic or does not fit the slot');
END;

CREATE TRIGGER protect_booked_shift
BEFORE UPDATE OF mechanic_id, starts_at, ends_at ON mechanic_shifts
WHEN EXISTS (
    SELECT 1 FROM appointments AS a
    WHERE a.shift_id = OLD.id
      AND (NEW.mechanic_id <> OLD.mechanic_id OR (
          a.status <> 'cancelled' AND (a.starts_at < NEW.starts_at OR a.ends_at > NEW.ends_at)
      ))
)
BEGIN
    SELECT RAISE(ABORT, 'Shift change conflicts with an existing appointment');
END;

-- Состав услуг мастера хранится вместе с историей. Связь, которая уже
-- используется в записи, нельзя удалить или переназначить другой паре.
CREATE TRIGGER protect_booked_qualification_delete
AFTER DELETE ON mechanic_services
WHEN EXISTS (
    SELECT 1
    FROM appointment_services AS line
    JOIN appointments AS a ON a.id = line.appointment_id
    JOIN mechanic_shifts AS sh ON sh.id = a.shift_id
    WHERE sh.mechanic_id = OLD.mechanic_id AND line.service_id = OLD.service_id
)
BEGIN
    SELECT RAISE(ABORT, 'A service used in an appointment cannot be removed from the mechanic');
END;

CREATE TRIGGER protect_booked_qualification_update
AFTER UPDATE OF mechanic_id, service_id ON mechanic_services
WHEN (NEW.mechanic_id <> OLD.mechanic_id OR NEW.service_id <> OLD.service_id)
AND EXISTS (
    SELECT 1
    FROM appointment_services AS line
    JOIN appointments AS a ON a.id = line.appointment_id
    JOIN mechanic_shifts AS sh ON sh.id = a.shift_id
    WHERE sh.mechanic_id = OLD.mechanic_id AND line.service_id = OLD.service_id
)
BEGIN
    SELECT RAISE(ABORT, 'A service used in an appointment cannot be reassigned');
END;

CREATE VIEW invalid_completed_jobs AS
SELECT j.id AS job_id
FROM completed_jobs AS j
JOIN mechanics AS m ON m.id = j.mechanic_id
WHERE date(j.completed_at) < m.hired_on
   OR date(j.completed_at) > m.dismissed_on
   OR EXISTS (SELECT 1 FROM invalid_appointments WHERE appointment_id = j.appointment_id);

CREATE TRIGGER check_new_job_appointment
AFTER INSERT ON completed_jobs
WHEN EXISTS (SELECT 1 FROM invalid_completed_jobs WHERE job_id = NEW.id)
BEGIN
    SELECT RAISE(ABORT, 'Completed work conflicts with the appointment or employment dates');
END;

CREATE TRIGGER check_updated_job_appointment
AFTER UPDATE OF mechanic_id, service_id, appointment_id, completed_at ON completed_jobs
WHEN EXISTS (SELECT 1 FROM invalid_completed_jobs WHERE job_id = NEW.id)
BEGIN
    SELECT RAISE(ABORT, 'Completed work conflicts with the appointment or employment dates');
END;

CREATE TRIGGER protect_employment_history
AFTER UPDATE OF hired_on, dismissed_on ON mechanics
WHEN EXISTS (
    SELECT 1 FROM invalid_completed_jobs AS invalid
    JOIN completed_jobs AS job ON job.id = invalid.job_id
    WHERE job.mechanic_id = NEW.id
) OR EXISTS (
    SELECT 1 FROM invalid_shifts AS i JOIN mechanic_shifts AS sh ON sh.id = i.id
    WHERE sh.mechanic_id = NEW.id
) OR EXISTS (
    SELECT 1 FROM invalid_appointments AS invalid
    JOIN appointments AS a ON a.id = invalid.appointment_id
    JOIN mechanic_shifts AS sh ON sh.id = a.shift_id
    WHERE sh.mechanic_id = NEW.id
)
BEGIN
    SELECT RAISE(ABORT, 'Employment date change conflicts with existing appointments or completed work');
END;

-- Изменения справочника не изменяют сумму уже выполненной работы.
-- В представление входят работы всех мастеров, в том числе уволенных.
CREATE VIEW completed_work_details AS
SELECT j.id AS job_id, m.id AS mechanic_id,
       m.last_name, m.first_name, m.patronymic,
       s.id AS service_id, s.name AS service_name,
       j.completed_at, j.price_kopecks, j.commission_percent
FROM completed_jobs AS j
JOIN mechanics AS m ON m.id = j.mechanic_id
JOIN services AS s ON s.id = j.service_id;

-- Для расчёта зарплаты за период суммируем выручку с учётом процента каждой работы.
-- SELECT mechanic_id, SUM(price_kopecks) AS revenue_kopecks,
--        (SUM(price_kopecks * commission_percent) + 50) / 100 AS salary_kopecks
-- FROM completed_work_details
-- WHERE completed_at >= :period_start AND completed_at < :period_end
-- GROUP BY mechanic_id;

CREATE VIEW service_statistics AS
SELECT s.id AS service_id, s.name, COUNT(j.id) AS job_count,
       COALESCE(SUM(j.price_kopecks), 0) AS revenue_kopecks
FROM services AS s LEFT JOIN completed_jobs AS j ON j.service_id = s.id
GROUP BY s.id, s.name;

INSERT INTO mechanics (id, last_name, first_name, patronymic, hired_on, dismissed_on, commission_percent)
VALUES
    (2, 'Петров', 'Иван', 'Олегович', '2022-03-15', NULL, 35),
    (5, 'Зорина', 'Анна', 'Павловна', '2023-08-01', NULL, 40),
    (7, 'Громов', 'Михаил', 'Игоревич', '2021-06-07', '2025-05-31', 30),
    (9, 'Лебедев', 'Артём', 'Сергеевич', '2024-01-15', NULL, 32),
    (12, 'Соколов', 'Максим', 'Андреевич', '2025-09-10', NULL, 38);

INSERT INTO customers (id, full_name, phone) VALUES
    (1, 'Николай Волков', '+70000000001'),
    (2, 'Ольга Егорова', '+70000000002'),
    (3, 'Илья Никитин', '+70000000003'),
    (4, 'Алина Попова', '+70000000004');

INSERT INTO services (id, name, duration_minutes, price_kopecks) VALUES
    (1, 'Замена масла', 30, 120000),
    (2, 'Диагностика электрооборудования', 60, 220000),
    (3, 'Замена тормозных колодок', 90, 350000),
    (4, 'Шиномонтаж', 60, 280000),
    (5, 'Регулировка фар', 30, 90000),
    (6, 'Проверка аккумулятора', 15, 50000);

INSERT INTO mechanic_services (mechanic_id, service_id) VALUES
    (2, 1), (2, 3), (2, 4), (5, 2), (5, 5), (5, 6), (7, 1), (7, 4),
    (9, 1), (9, 3), (9, 6), (12, 2), (12, 4), (12, 5), (12, 6);

INSERT INTO mechanic_shifts (id, mechanic_id, starts_at, ends_at) VALUES
    (1, 7, '2025-05-20 09:00', '2025-05-20 18:00'),
    (2, 5, '2025-10-12 08:00', '2025-10-12 17:00'),
    (3, 2, '2025-10-12 09:00', '2025-10-12 18:00'),
    (4, 9, '2025-10-13 10:00', '2025-10-13 19:00'),
    (5, 5, '2025-10-15 08:00', '2025-10-15 17:00'),
    (6, 2, '2025-10-16 09:00', '2025-10-16 18:00'),
    (7, 12, '2025-10-18 10:00', '2025-10-18 19:00');

-- Индивидуальный график на ближайшие восемь недель.
WITH RECURSIVE days(n) AS (
    VALUES (1) UNION ALL SELECT n + 1 FROM days WHERE n < 56
), hours(mechanic_id, start_time, end_time, day_off) AS (
    VALUES (2, '09:00', '18:00', '0'), (5, '08:00', '16:00', '1'),
           (9, '10:00', '19:00', '2'), (12, '11:00', '20:00', '3')
), dates AS (
    SELECT date('now', 'localtime', '+' || n || ' days') AS work_date FROM days
)
INSERT INTO mechanic_shifts (mechanic_id, starts_at, ends_at)
SELECT mechanic_id, work_date || ' ' || start_time, work_date || ' ' || end_time
FROM dates CROSS JOIN hours
WHERE strftime('%w', work_date) <> day_off
ORDER BY work_date, mechanic_id;

INSERT INTO appointments (id, shift_id, customer_id, starts_at, ends_at, status) VALUES
    (1, 1, 1, '2025-05-20 10:00', '2025-05-20 11:00', 'completed'),
    (2, 2, 2, '2025-10-12 09:00', '2025-10-12 10:15', 'completed'),
    (3, 3, 3, '2025-10-12 11:00', '2025-10-12 11:30', 'completed'),
    (4, 4, 4, '2025-10-13 10:00', '2025-10-13 11:30', 'completed');

-- Две записи на одну смену, одна из них отменена.
WITH first_shift AS (
    SELECT id, date(starts_at) AS day FROM mechanic_shifts
    WHERE mechanic_id = 2 AND starts_at > date('now', 'localtime')
    ORDER BY starts_at LIMIT 1
), examples(id, customer_id, start_time, end_time, status) AS (
    VALUES (5, 1, '10:00', '11:30', 'scheduled'), (6, 2, '10:30', '11:00', 'cancelled')
)
INSERT INTO appointments (id, shift_id, customer_id, starts_at, ends_at, status)
SELECT e.id, s.id, e.customer_id, s.day || ' ' || e.start_time, s.day || ' ' || e.end_time, e.status
FROM first_shift AS s CROSS JOIN examples AS e;

INSERT INTO appointment_services (appointment_id, service_id, duration_minutes) VALUES
    (1, 4, 60), (2, 2, 60), (2, 6, 15), (3, 1, 30), (4, 3, 90), (5, 3, 90), (6, 1, 30);

INSERT INTO completed_jobs (mechanic_id, service_id, appointment_id, completed_at, price_kopecks, commission_percent)
VALUES
    (7, 4, 1, '2025-05-20 11:00', 250000, 30),
    (5, 2, 2, '2025-10-12 10:00', 220000, 40),
    (5, 6, 2, '2025-10-12 10:15', 50000, 40),
    (2, 1, 3, '2025-10-12 11:30', 120000, 35),
    (9, 3, 4, '2025-10-13 11:30', 350000, 32),
    (5, 5, NULL, '2025-10-15 12:00', 90000, 40),
    (2, 4, NULL, '2025-10-16 16:00', 280000, 35),
    (12, 2, NULL, '2025-10-18 14:00', 220000, 38),
    (12, 6, NULL, '2025-10-18 14:15', 50000, 38);

COMMIT;
