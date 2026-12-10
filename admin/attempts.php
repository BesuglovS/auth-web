<?php
$pageTitle = 'Попытки решения';
$db = Database::getInstance();
$users = Auth::getAllUsers();

// Человекочитаемые названия типов заданий ОГЭ. Для других курсов
// (если они начнут присылать попытки) показываем код как есть.
$taskLabels = [
    'oge1' => '1. Информационный объём',
    'oge2' => '2. Декодирование сообщений',
    'oge3' => '3. Истинность высказывания',
    'oge4' => '4. Анализ модели объектов',
    'oge5' => '5. Анализ алгоритмов',
    'oge6' => '6. Анализ программы',
    'oge7' => '7. Составление URL',
    'oge8' => '8. Множества и круги Эйлера',
    'oge9' => '9. Анализ схем и графов',
    'oge10' => '10. Системы счисления',
    'oge11' => '11. Информационный поиск',
    'oge12' => '12. Файловая система',
    'oge131' => '13.1. Презентация',
    'oge132' => '13.2. Текстовый документ',
    'oge14' => '14. Электронная таблица',
    'oge15' => '15. Программа для исполнителя',
    'oge16' => '16. Программа на Python',
];

$statusLabels = [
    'accepted' => 'Решено',
    'wrong_answer' => 'Неверно',
    'partial' => 'Частично',
];

function attemptTaskLabel(array $labels, string $task): string
{
    return $labels[$task] ?? $task;
}

function attemptShort(?string $value, int $limit = 160): string
{
    $value = (string) $value;
    if ($value === '') return '';
    if (function_exists('mb_strlen') && mb_strlen($value, 'UTF-8') > $limit) {
        return mb_substr($value, 0, $limit, 'UTF-8') . '…';
    }
    return $value;
}

$selectedUserId = isset($_GET['user_id']) && $_GET['user_id'] !== '' ? (int) $_GET['user_id'] : null;
$selectedCourse = isset($_GET['course']) ? (string) $_GET['course'] : 'oge';
if ($selectedCourse !== 'all' && preg_match('/^[a-z0-9_-]{1,32}$/', $selectedCourse) !== 1) {
    $selectedCourse = 'oge';
}
$selectedTask = isset($_GET['task']) ? (string) $_GET['task'] : '';
if ($selectedTask !== '' && preg_match('/^[a-zA-Z0-9_.:-]{1,64}$/', $selectedTask) !== 1) {
    $selectedTask = '';
}
$selectedStatus = isset($_GET['status']) ? (string) $_GET['status'] : '';
if ($selectedStatus !== '' && !isset($statusLabels[$selectedStatus])) {
    $selectedStatus = '';
}

$dateFrom = isset($_GET['from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['from']) ? $_GET['from'] : '';
$dateTo = isset($_GET['to']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['to']) ? $_GET['to'] : '';
if ($dateFrom === '') $dateFrom = date('Y-m-d', strtotime('-30 days'));
if ($dateTo === '') $dateTo = date('Y-m-d');

$tzUtc = new DateTimeZone('UTC');
$fromIso = (new DateTimeImmutable($dateFrom . ' 00:00:00', localTimezone()))
    ->setTimezone($tzUtc)->format('Y-m-d\TH:i:s.000\Z');
$toExclusiveIso = (new DateTimeImmutable($dateTo . ' 00:00:00', localTimezone()))
    ->modify('+1 day')->setTimezone($tzUtc)->format('Y-m-d\TH:i:s.000\Z');

$page = isset($_GET['p']) ? max(1, (int) $_GET['p']) : 1;
$perPage = 100;

$conds = ['a.created_at >= ?', 'a.created_at < ?'];
$params = [$fromIso, $toExclusiveIso];
if ($selectedUserId !== null) {
    $conds[] = 'a.user_id = ?';
    $params[] = $selectedUserId;
}
if ($selectedCourse !== 'all') {
    $conds[] = 'a.course = ?';
    $params[] = $selectedCourse;
}
if ($selectedTask !== '') {
    $conds[] = 'a.task = ?';
    $params[] = $selectedTask;
}
if ($selectedStatus !== '') {
    $conds[] = 'a.status = ?';
    $params[] = $selectedStatus;
}
$where = implode(' AND ', $conds);

// ─── Сводка ───
$stmt = $db->prepare(
    "SELECT COUNT(*) AS total,
            COUNT(DISTINCT a.user_id) AS students,
            COALESCE(SUM(CASE WHEN a.status = 'accepted' THEN 1 ELSE 0 END), 0) AS accepted,
            COALESCE(SUM(CASE WHEN a.status = 'wrong_answer' THEN 1 ELSE 0 END), 0) AS wrong,
            COALESCE(SUM(CASE WHEN a.status = 'partial' THEN 1 ELSE 0 END), 0) AS partial
       FROM attempts a
      WHERE $where"
);
$stmt->execute($params);
$summary = $stmt->fetch();

$totalRows = (int) ($summary['total'] ?? 0);
$pages = max(1, (int) ceil($totalRows / $perPage));
if ($page > $pages) $page = $pages;
$offset = ($page - 1) * $perPage;

// ─── Попытки ───
$stmt = $db->prepare(
    "SELECT a.*, u.login, u.display_name
       FROM attempts a
       INNER JOIN users u ON u.id = a.user_id
      WHERE $where
      ORDER BY a.id DESC
      LIMIT ? OFFSET ?"
);
$stmt->execute(array_merge($params, [$perPage, $offset]));
$attempts = $stmt->fetchAll();

function attemptsFilterUrl(array $extra): string
{
    $params = array_merge([
        'page' => 'admin-attempts',
        'user_id' => $_GET['user_id'] ?? '',
        'course' => $_GET['course'] ?? 'oge',
        'task' => $_GET['task'] ?? '',
        'status' => $_GET['status'] ?? '',
        'from' => $_GET['from'] ?? '',
        'to' => $_GET['to'] ?? '',
        'p' => $_GET['p'] ?? '',
    ], $extra);
    foreach ($params as $k => $v) {
        if ($v === '') unset($params[$k]);
    }
    return BASE_URL . '/index.php?' . http_build_query($params);
}
?>
<div class="auth-card auth-card-extra-wide">
    <h1 class="auth-title">Попытки решения</h1>
    <p class="auth-subtitle">
        История проверок ответов учениками, вошедшими через auth-web. Каждая попытка —
        отдельная запись (как посылка в контестах): задача, статус, баллы, ответ и время.
        Время указано в UTC+4 (Самара).
    </p>

    <form method="get" class="auth-form auth-form-compact">
        <input type="hidden" name="page" value="admin-attempts">
        <div class="form-row">
            <div class="form-group">
                <label for="user_id">Ученик</label>
                <select name="user_id" id="user_id">
                    <option value="">Все ученики</option>
                    <?php foreach ($users as $u): ?>
                    <option value="<?= (int) $u['id'] ?>" <?= $selectedUserId === (int) $u['id'] ? 'selected' : '' ?>>
                        <?= htmlspecialchars($u['display_name']) ?> (<?= htmlspecialchars($u['login']) ?>)
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label for="course">Курс</label>
                <select name="course" id="course">
                    <option value="oge" <?= $selectedCourse === 'oge' ? 'selected' : '' ?>>ОГЭ — информатика</option>
                    <option value="all" <?= $selectedCourse === 'all' ? 'selected' : '' ?>>Все курсы</option>
                </select>
            </div>
            <div class="form-group">
                <label for="task">Задание</label>
                <select name="task" id="task">
                    <option value="">Все задания</option>
                    <?php foreach ($taskLabels as $code => $label): ?>
                    <option value="<?= htmlspecialchars($code) ?>" <?= $selectedTask === $code ? 'selected' : '' ?>>
                        <?= htmlspecialchars($label) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label for="status">Статус</label>
                <select name="status" id="status">
                    <option value="">Все статусы</option>
                    <?php foreach ($statusLabels as $code => $label): ?>
                    <option value="<?= htmlspecialchars($code) ?>" <?= $selectedStatus === $code ? 'selected' : '' ?>>
                        <?= htmlspecialchars($label) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label for="from">С</label>
                <input type="date" id="from" name="from" value="<?= htmlspecialchars($dateFrom) ?>">
            </div>
            <div class="form-group">
                <label for="to">По</label>
                <input type="date" id="to" name="to" value="<?= htmlspecialchars($dateTo) ?>">
            </div>
            <div class="form-actions">
                <button type="submit" class="btn btn-primary">Показать</button>
            </div>
        </div>
    </form>

    <div class="admin-section">
        <h2>Сводка за период</h2>
        <div class="stats-row">
            <div class="stat-card">
                <div class="stat-value"><?= $totalRows ?></div>
                <div class="stat-label">всего попыток</div>
            </div>
            <div class="stat-card">
                <div class="stat-value"><?= (int) ($summary['students'] ?? 0) ?></div>
                <div class="stat-label">учеников</div>
            </div>
            <div class="stat-card">
                <div class="stat-value"><?= (int) ($summary['accepted'] ?? 0) ?></div>
                <div class="stat-label">решено</div>
            </div>
            <div class="stat-card">
                <div class="stat-value"><?= (int) ($summary['wrong'] ?? 0) ?></div>
                <div class="stat-label">неверно</div>
            </div>
            <div class="stat-card">
                <div class="stat-value"><?= (int) ($summary['partial'] ?? 0) ?></div>
                <div class="stat-label">частично</div>
            </div>
        </div>
    </div>

    <div class="admin-section">
        <h2>Попытки (<?= $totalRows ?>)</h2>
        <div class="table-wrapper sessions-scroll">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Время</th>
                        <th>Ученик</th>
                        <th>Задание</th>
                        <th>Статус</th>
                        <th>Баллы</th>
                        <th>Ответ</th>
                        <th>Детали</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($attempts): ?>
                        <?php foreach ($attempts as $a): ?>
                        <?php
                        $status = (string) $a['status'];
                        $statusClass = $status === 'accepted'
                            ? 'attempt-status-accepted'
                            : ($status === 'partial' ? 'attempt-status-partial' : 'attempt-status-wrong');
                        $details = $a['details'] ?? '';
                        $detailsPretty = '';
                        if (is_string($details) && $details !== '') {
                            $decoded = json_decode($details, true);
                            $detailsPretty = $decoded !== null
                                ? json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                                : $details;
                        }
                        ?>
                        <tr>
                            <td><?= htmlspecialchars(displayDateTime($a['created_at'])) ?></td>
                            <td>
                                <?= htmlspecialchars($a['display_name']) ?><br>
                                <small class="muted"><?= htmlspecialchars($a['login']) ?></small>
                            </td>
                            <td>
                                <?= htmlspecialchars(attemptTaskLabel($taskLabels, (string) $a['task'])) ?><br>
                                <small class="muted"><?= htmlspecialchars($a['course']) ?></small>
                            </td>
                            <td><span class="<?= $statusClass ?>"><?= htmlspecialchars($statusLabels[$status] ?? $status) ?></span></td>
                            <td><?= (int) $a['score'] ?> / <?= (int) $a['max_score'] ?></td>
                            <td class="attempt-answer">
                                <?= $a['answer'] !== '' ? htmlspecialchars(attemptShort((string) $a['answer'])) : '<span class="muted">—</span>' ?>
                            </td>
                            <td>
                                <?php if ($detailsPretty !== ''): ?>
                                <details>
                                    <summary>Показать</summary>
                                    <pre class="attempt-details"><?= htmlspecialchars($detailsPretty) ?></pre>
                                </details>
                                <?php else: ?>
                                <span class="muted">—</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="7" class="muted">Попыток за выбранный период нет.</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <?php if ($pages > 1): ?>
        <nav class="pagination" aria-label="Страницы попыток">
            <?php if ($page > 1): ?>
            <a href="<?= htmlspecialchars(attemptsFilterUrl(['p' => $page - 1])) ?>" class="btn">← Назад</a>
            <?php endif; ?>
            <span class="muted">Страница <?= $page ?> из <?= $pages ?></span>
            <?php if ($page < $pages): ?>
            <a href="<?= htmlspecialchars(attemptsFilterUrl(['p' => $page + 1])) ?>" class="btn">Вперёд →</a>
            <?php endif; ?>
        </nav>
        <?php endif; ?>
    </div>
</div>
