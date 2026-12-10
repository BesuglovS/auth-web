<?php
require_once __DIR__ . '/../includes/Parents.php';
require_once __DIR__ . '/../includes/OgeTasks.php';

$pageTitle = 'Управление классами';
$db = Database::getInstance();
$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if (!validateCsrf()) {
        $error = 'Недействительный CSRF-токен. Обновите страницу и повторите.';
    } elseif ($action === 'create') {
        $name = trim($_POST['name'] ?? '');
        $description = trim($_POST['description'] ?? '');
        if ($name === '') {
            $error = 'Введите название класса';
        } else {
            $result = Auth::createGroup($name, $description);
            if ($result['success']) {
                $message = 'Класс создан';
            } else {
                $error = $result['error'];
            }
        }
    } elseif ($action === 'update') {
        $id = (int) ($_POST['id'] ?? 0);
        $name = trim($_POST['name'] ?? '');
        $description = trim($_POST['description'] ?? '');
        if ($name === '') {
            $error = 'Введите название класса';
        } else {
            $result = Auth::updateGroup($id, $name, $description);
            if ($result['success']) {
                $message = 'Класс обновлён';
            } else {
                $error = $result['error'];
            }
        }
    } elseif ($action === 'delete') {
        $id = (int) ($_POST['id'] ?? 0);
        if (Auth::deleteGroup($id)) {
            $message = 'Класс удалён';
        } else {
            $error = 'Не удалось удалить класс';
        }
    } elseif ($action === 'add_user') {
        $groupId = (int) ($_POST['group_id'] ?? 0);
        $userId = (int) ($_POST['user_id'] ?? 0);
        if (Auth::addUserToGroup($userId, $groupId)) {
            $message = 'Ученик добавлен в класс';
        } else {
            $error = 'Ученик не добавлен';
        }
    } elseif ($action === 'remove_user') {
        $groupId = (int) ($_POST['group_id'] ?? 0);
        $userId = (int) ($_POST['user_id'] ?? 0);
        Auth::removeUserFromGroup($userId, $groupId);
        $message = 'Ученик удалён из класса';
    } elseif ($action === 'bulk_add_users') {
        $groupId = (int) ($_POST['group_id'] ?? 0);
        $rawText = trim($_POST['bulk_logins'] ?? '');
        if ($rawText === '') {
            $error = 'Пустой список логинов';
        } else {
            $bulkResult = Auth::bulkAddUsersToGroup($groupId, $rawText);
            $message = 'В класс добавлено учеников: ' . count($bulkResult['success']);
            $bulkErrors = implode('<br>', $bulkResult['failed']);
        }
    } elseif ($action === 'bulk_add_parents') {
        $rawText = trim($_POST['bulk_parents'] ?? '');
        if ($rawText === '') {
            $error = 'Пустой список родителей';
        } else {
            $bulkParents = Parents::bulkCreate($rawText);
            if ($bulkParents['created']) {
                // Импортированные родителя показываем дальше в блоке
                // привязки к ученикам класса (до привязки или отмены).
                $_SESSION['bulk_parents_created'] = $bulkParents['created'];
                $message = 'Родителей импортировано: ' . count($bulkParents['created'])
                    . '. Привяжите их к ученикам в блоке ниже.';
            } else {
                $error = 'Не импортировано ни одного родителя';
            }
            if ($bulkParents['failed']) {
                $bulkParentsErrors = implode('<br>', $bulkParents['failed']);
            }
        }
    } elseif ($action === 'attach_parent') {
        $parentId = (int) ($_POST['parent_id'] ?? 0);
        $studentId = (int) ($_POST['student_id'] ?? 0);
        if (Parents::attachChild($parentId, $studentId)) {
            $message = 'Родитель привязан к ученику';
            // Привязанного импортированного родителя убираем из блока привязки
            if (!empty($_SESSION['bulk_parents_created'])) {
                $_SESSION['bulk_parents_created'] = array_values(array_filter(
                    $_SESSION['bulk_parents_created'],
                    fn (array $row): bool => (int) $row['id'] !== $parentId
                ));
                if (!$_SESSION['bulk_parents_created']) {
                    unset($_SESSION['bulk_parents_created']);
                }
            }
        } else {
            $error = 'Не удалось привязать родителя (возможно, связь уже есть)';
        }
    } elseif ($action === 'dismiss_parents') {
        unset($_SESSION['bulk_parents_created']);
        $message = 'Блок привязки скрыт';
    }
}

$groups = Auth::getAllGroups();
$allUsers = Auth::getAllUsers();

$editGroup = null;
$groupUsers = [];
if (isset($_GET['edit'])) {
    $editGroup = Auth::getGroupById((int) $_GET['edit']);
    if ($editGroup) {
        $groupUsers = Auth::getGroupUsers((int) $editGroup['id']);
    }
}

// ─── Матрица «ученики × задания ОГЭ» ───
$ogeTaskLabels = OgeTasks::labels();
$allOgeTasks = array_keys($ogeTaskLabels);
$selectedOgeTasks = $allOgeTasks;

// Если форма выбора столбцов отправлена (?columns=1) — показываем только
// отмеченные задания; пустой выбор означает «столбцы не выбраны».
// Без параметров (обычный вход) по умолчанию показываем все задания.
if (isset($_GET['columns']) || isset($_GET['tasks'])) {
    $selectedOgeTasks = [];
    if (isset($_GET['tasks'])) {
        $requested = is_array($_GET['tasks']) ? $_GET['tasks'] : [$_GET['tasks']];
        $requested = array_map('strval', $requested);
        $selectedOgeTasks = array_values(array_intersect($allOgeTasks, $requested));
    }
}

$ogeMatrix = [];
$ogeTaskTotals = [];
$ogeUserTotals = [];
if ($editGroup && $groupUsers && $selectedOgeTasks) {
    $groupUserIds = array_map(fn (array $gu): int => (int) $gu['id'], $groupUsers);
    $userPlaceholders = implode(',', array_fill(0, count($groupUserIds), '?'));
    $taskPlaceholders = implode(',', array_fill(0, count($selectedOgeTasks), '?'));

    $stmt = $db->prepare(
        "SELECT user_id, task,
                SUM(CASE WHEN status = 'accepted' THEN 1 ELSE 0 END) AS solved,
                COUNT(*) AS total,
                MAX(CASE WHEN status = 'accepted' THEN created_at END) AS last_solved
           FROM attempts
          WHERE user_id IN ($userPlaceholders)
            AND course = 'oge'
            AND task IN ($taskPlaceholders)
          GROUP BY user_id, task"
    );
    $stmt->execute(array_merge($groupUserIds, $selectedOgeTasks));

    foreach ($stmt->fetchAll() as $row) {
        $uid = (int) $row['user_id'];
        $task = (string) $row['task'];
        $ogeMatrix[$uid][$task] = [
            'solved' => (int) $row['solved'],
            'total' => (int) $row['total'],
            'last_solved' => $row['last_solved'],
        ];
        $ogeTaskTotals[$task] = ($ogeTaskTotals[$task] ?? 0) + (int) $row['solved'];
        $ogeUserTotals[$uid] = ($ogeUserTotals[$uid] ?? 0) + (int) $row['solved'];
    }
}

// ─── Сортировка матрицы ───
// Сортировать можно по имени, по сумме во всех выбранных столбцах и по
// каждой колонке отдельно. По умолчанию — по сумме решённых (desc).
$matrixSort = isset($_GET['sort']) ? (string) $_GET['sort'] : 'total';
$sortableKeys = array_merge(['name', 'total'], $selectedOgeTasks);
if (!in_array($matrixSort, $sortableKeys, true)) {
    $matrixSort = 'total';
}
$matrixDir = isset($_GET['dir']) ? (string) $_GET['dir'] : '';
if ($matrixDir !== 'asc' && $matrixDir !== 'desc') {
    $matrixDir = $matrixSort === 'name' ? 'asc' : 'desc';
}

$matrixUsers = $groupUsers;
if ($matrixUsers) {
    usort($matrixUsers, function (array $a, array $b) use ($matrixSort, $matrixDir, $ogeMatrix, $ogeUserTotals): int {
        $aid = (int) $a['id'];
        $bid = (int) $b['id'];

        if ($matrixSort === 'name') {
            $cmp = strnatcasecmp((string) $a['display_name'], (string) $b['display_name']);
            if ($cmp === 0) {
                $cmp = strnatcasecmp((string) $a['login'], (string) $b['login']);
            }
            return $matrixDir === 'desc' ? -$cmp : $cmp;
        }

        if ($matrixSort === 'total') {
            $av = (int) ($ogeUserTotals[$aid] ?? 0);
            $bv = (int) ($ogeUserTotals[$bid] ?? 0);
        } else {
            $av = (int) ($ogeMatrix[$aid][$matrixSort]['solved'] ?? 0);
            $bv = (int) ($ogeMatrix[$bid][$matrixSort]['solved'] ?? 0);
        }
        $cmp = $av <=> $bv;
        if ($cmp !== 0) {
            return $matrixDir === 'desc' ? -$cmp : $cmp;
        }
        // При равенстве — по имени, чтобы порядок был стабильным.
        $cmp = strnatcasecmp((string) $a['display_name'], (string) $b['display_name']);
        return $cmp !== 0 ? $cmp : strnatcasecmp((string) $a['login'], (string) $b['login']);
    });
}

$matrixQuery = [
    'page' => 'admin-groups',
    'edit' => (int) ($editGroup['id'] ?? 0),
];
if (isset($_GET['columns']) || isset($_GET['tasks'])) {
    $matrixQuery['columns'] = 1;
    if ($selectedOgeTasks) {
        $matrixQuery['tasks'] = $selectedOgeTasks;
    }
}
$matrixUrl = function (array $extra) use ($matrixQuery): string {
    return BASE_URL . '/index.php?' . http_build_query(array_merge($matrixQuery, $extra));
};
$matrixSortUrl = function (string $key) use ($matrixUrl, $matrixSort, $matrixDir): string {
    $nextDir = $matrixSort === $key
        ? ($matrixDir === 'asc' ? 'desc' : 'asc')
        : ($key === 'name' ? 'asc' : 'desc');
    return $matrixUrl(['sort' => $key, 'dir' => $nextDir]);
};
$matrixSortInd = function (string $key) use ($matrixSort, $matrixDir): string {
    if ($matrixSort === $key) {
        return $matrixDir === 'asc' ? '▲' : '▼';
    }
    return '↕';
};
?>
<div class="auth-card auth-card-wide">
    <h1 class="auth-title">Классы</h1>
    <p class="auth-subtitle">Классы — единый источник для всех сервисов. Здесь они хранятся и редактируются.</p>

    <?php if ($message): ?>
        <div class="alert alert-success"><?= htmlspecialchars($message) ?></div>
    <?php endif; ?>
    <?php if ($error): ?>
        <div class="alert alert-error"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <div class="admin-section">
        <h2><?= $editGroup ? 'Редактировать класс' : 'Создать класс' ?></h2>
        <form method="POST" class="auth-form auth-form-compact">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="<?= $editGroup ? 'update' : 'create' ?>">
            <?php if ($editGroup): ?>
                <input type="hidden" name="id" value="<?= $editGroup['id'] ?>">
            <?php endif; ?>
            <div class="form-row">
                <div class="form-group">
                    <label for="name">Название</label>
                    <input type="text" id="name" name="name" required value="<?= htmlspecialchars($editGroup['name'] ?? '') ?>">
                </div>
                <div class="form-group">
                    <label for="description">Описание</label>
                    <input type="text" id="description" name="description" value="<?= htmlspecialchars($editGroup['description'] ?? '') ?>">
                </div>
                <div class="form-actions">
                    <button type="submit" class="btn btn-primary"><?= $editGroup ? 'Сохранить' : 'Создать' ?></button>
                    <?php if ($editGroup): ?>
                        <a href="<?= BASE_URL ?>/index.php?page=admin-groups" class="btn btn-secondary">Отмена</a>
                    <?php endif; ?>
                </div>
            </div>
        </form>
    </div>

    <?php if ($editGroup): ?>
    <div class="admin-section">
        <h2>Ученики в классе «<?= htmlspecialchars($editGroup['name']) ?>» (<?= count($groupUsers) ?>)</h2>
        <div class="table-wrapper">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Логин</th>
                        <th>Имя</th>
                        <th>Действия</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($groupUsers): ?>
                        <?php foreach ($groupUsers as $gu): ?>
                        <tr>
                            <td><?= htmlspecialchars($gu['login']) ?></td>
                            <td><?= htmlspecialchars($gu['display_name']) ?></td>
                            <td>
                              <div class="actions">
                                <form method="POST" class="inline-form" onsubmit="return confirm('Убрать ученика <?= htmlspecialchars($gu['display_name']) ?> из класса?')">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="remove_user">
                                    <input type="hidden" name="group_id" value="<?= $editGroup['id'] ?>">
                                    <input type="hidden" name="user_id" value="<?= $gu['id'] ?>">
                                    <button type="submit" class="btn btn-small btn-danger">Убрать</button>
                                </form>
                              </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr><td colspan="3" style="color: var(--text-muted);">В классе нет учеников</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <h2 id="oge-results" style="margin-top: 24px;">Результаты по заданиям ОГЭ</h2>
        <p class="muted" style="margin-bottom: 12px;">
            В ячейке — количество принятых (accepted) попыток по заданию. Наведите курсор,
            чтобы увидеть все попытки и дату последнего решения. Нажмите на заголовок
            столбца, чтобы отсортировать учеников по количеству решённых в этом столбце;
            «Всего» — по сумме во всех выбранных столбцах.
        </p>

        <form method="get" class="attempts-class-picker" aria-label="Выбор класса">
            <input type="hidden" name="page" value="admin-groups">
            <?php if (isset($_GET['columns']) || isset($_GET['tasks'])): ?>
                <input type="hidden" name="columns" value="1">
                <?php foreach ($selectedOgeTasks as $task): ?>
                    <input type="hidden" name="tasks[]" value="<?= htmlspecialchars($task) ?>">
                <?php endforeach; ?>
            <?php endif; ?>
            <input type="hidden" name="sort" value="<?= htmlspecialchars($matrixSort) ?>">
            <input type="hidden" name="dir" value="<?= htmlspecialchars($matrixDir) ?>">
            <div class="form-group">
                <label for="matrix_group_id">Класс</label>
                <select name="edit" id="matrix_group_id">
                    <?php foreach ($groups as $g): ?>
                        <option value="<?= (int) $g['id'] ?>" <?= (int) $editGroup['id'] === (int) $g['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($g['name']) ?> (<?= (int) $g['user_count'] ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-actions">
                <button type="submit" class="btn btn-small btn-primary">Показать класс</button>
            </div>
        </form>

        <form method="get" class="attempts-columns-form" aria-label="Выбор заданий в таблице">
            <input type="hidden" name="page" value="admin-groups">
            <input type="hidden" name="edit" value="<?= (int) $editGroup['id'] ?>">
            <input type="hidden" name="columns" value="1">
            <input type="hidden" name="sort" value="<?= htmlspecialchars($matrixSort) ?>">
            <input type="hidden" name="dir" value="<?= htmlspecialchars($matrixDir) ?>">
            <fieldset class="attempts-columns-fieldset">
                <legend>Задания в столбцах</legend>
                <div class="attempts-columns">
                    <?php foreach ($ogeTaskLabels as $code => $label): ?>
                    <label class="attempts-column-check">
                        <input type="checkbox" name="tasks[]" value="<?= htmlspecialchars($code) ?>" <?= in_array($code, $selectedOgeTasks, true) ? 'checked' : '' ?>>
                        <span><?= htmlspecialchars($label) ?></span>
                    </label>
                    <?php endforeach; ?>
                </div>
                <div class="attempts-column-actions">
                    <button type="submit" class="btn btn-small btn-primary">Показать выбранные</button>
                    <a class="btn btn-small btn-secondary" href="<?= htmlspecialchars(BASE_URL . '/index.php?page=admin-groups&edit=' . (int) $editGroup['id']) ?>">Все задания</a>
                    <a class="btn btn-small btn-secondary" href="<?= htmlspecialchars(BASE_URL . '/index.php?' . http_build_query(['page' => 'admin-groups', 'edit' => (int) $editGroup['id'], 'columns' => 1])) ?>">Скрыть все</a>
                </div>
            </fieldset>
        </form>

        <?php if (!$groupUsers): ?>
            <p class="muted">В классе нет учеников — таблица появится после добавления.</p>
        <?php elseif (!$selectedOgeTasks): ?>
            <p class="muted">Столбцы не выбраны. Отметьте нужные задания выше.</p>
        <?php else: ?>
        <div class="table-wrapper attempts-matrix-wrapper">
            <table class="data-table attempts-matrix">
                <thead>
                    <tr>
                        <th class="attempts-sticky-col" aria-sort="<?= $matrixSort === 'name' ? ($matrixDir === 'asc' ? 'ascending' : 'descending') : 'none' ?>">
                            <a class="attempts-sort-link" href="<?= htmlspecialchars($matrixSortUrl('name')) ?>">
                                Ученик <span class="attempts-sort-ind<?= $matrixSort === 'name' ? ' is-active' : '' ?>"><?= $matrixSortInd('name') ?></span>
                            </a>
                        </th>
                        <?php foreach ($selectedOgeTasks as $task): ?>
                            <?php [$num, $name] = OgeTasks::shortLabel($task); ?>
                            <th class="attempts-task-col" title="<?= htmlspecialchars($ogeTaskLabels[$task]) ?>" aria-sort="<?= $matrixSort === $task ? ($matrixDir === 'asc' ? 'ascending' : 'descending') : 'none' ?>">
                                <a class="attempts-sort-link" href="<?= htmlspecialchars($matrixSortUrl($task)) ?>" title="Сортировать по количеству решённых">
                                    <span class="attempts-task-num"><?= htmlspecialchars($num) ?></span>
                                    <span class="attempts-task-name"><?= htmlspecialchars($name) ?></span>
                                    <span class="attempts-sort-ind<?= $matrixSort === $task ? ' is-active' : '' ?>"><?= $matrixSortInd($task) ?></span>
                                </a>
                            </th>
                        <?php endforeach; ?>
                        <th class="attempts-total-col" aria-sort="<?= $matrixSort === 'total' ? ($matrixDir === 'asc' ? 'ascending' : 'descending') : 'none' ?>">
                            <a class="attempts-sort-link" href="<?= htmlspecialchars($matrixSortUrl('total')) ?>" title="Сортировать по сумме решённых">
                                Всего <span class="attempts-sort-ind<?= $matrixSort === 'total' ? ' is-active' : '' ?>"><?= $matrixSortInd('total') ?></span>
                            </a>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($matrixUsers as $gu): ?>
                    <?php $uid = (int) $gu['id']; ?>
                    <tr>
                        <th class="attempts-sticky-col">
                            <?= htmlspecialchars($gu['display_name']) ?><br>
                            <small class="muted"><?= htmlspecialchars($gu['login']) ?></small>
                        </th>
                        <?php foreach ($selectedOgeTasks as $task): ?>
                            <?php
                            $cell = $ogeMatrix[$uid][$task] ?? null;
                            $solved = (int) ($cell['solved'] ?? 0);
                            $total = (int) ($cell['total'] ?? 0);
                            $last = $cell['last_solved'] ?? null;
                            $cellTitle = $solved > 0
                                ? 'Решено: ' . $solved . ' из ' . $total . ' попыток'
                                    . ($last ? '; последнее: ' . displayDateTime($last) : '')
                                : ($total > 0 ? 'Попыток: ' . $total . ', принятых нет' : 'Не решал');
                            ?>
                            <td class="attempts-cell<?= $solved > 0 ? ' has-solved' : '' ?>" title="<?= htmlspecialchars($cellTitle) ?>">
                                <?= $solved > 0 ? (int) $solved : '<span class="muted">—</span>' ?>
                            </td>
                        <?php endforeach; ?>
                        <td class="attempts-total-col"><strong><?= (int) ($ogeUserTotals[$uid] ?? 0) ?></strong></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr>
                        <th class="attempts-sticky-col">Итого по заданию</th>
                        <?php foreach ($selectedOgeTasks as $task): ?>
                            <td><?= (int) ($ogeTaskTotals[$task] ?? 0) ?></td>
                        <?php endforeach; ?>
                        <td class="attempts-total-col"><strong><?= (int) array_sum($ogeUserTotals) ?></strong></td>
                    </tr>
                </tfoot>
            </table>
        </div>
        <?php endif; ?>

        <h2 style="margin-top: 24px;">Добавить ученика</h2>
        <form method="POST" class="auth-form auth-form-compact">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="add_user">
            <input type="hidden" name="group_id" value="<?= $editGroup['id'] ?>">
            <div class="form-row">
                <div class="form-group">
                    <label for="user_id">Ученик</label>
                    <select name="user_id" id="user_id">
                        <?php
                        $groupUserIds = array_map(fn($gu) => (int) $gu['id'], $groupUsers);
                        foreach ($allUsers as $u):
                            if (in_array((int) $u['id'], $groupUserIds)) continue;
                        ?>
                            <option value="<?= $u['id'] ?>"><?= htmlspecialchars($u['login']) ?> (<?= htmlspecialchars($u['display_name']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-actions">
                    <button type="submit" class="btn btn-primary">Добавить</button>
                </div>
            </div>
        </form>

        <h2 style="margin-top: 24px;">Добавить учеников списком</h2>
        <p style="color: var(--text-muted); font-size: 13px;">По одному логину на строку</p>
        <?php if (isset($bulkErrors)): ?>
            <div class="alert alert-error" style="margin-top: 8px;">Ошибки:<br><?= $bulkErrors ?></div>
        <?php endif; ?>
        <form method="POST" class="auth-form auth-form-compact">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="bulk_add_users">
            <input type="hidden" name="group_id" value="<?= $editGroup['id'] ?>">
            <div class="form-group">
                <label for="bulk_logins">Логины</label>
                <textarea id="bulk_logins" name="bulk_logins" rows="6" style="font-family: monospace;" placeholder="ivanov&#10;petrov&#10;sidorov"></textarea>
            </div>
            <div class="form-actions">
                <button type="submit" class="btn btn-primary">Добавить списком</button>
            </div>
        </form>

        <h2 style="margin-top: 24px;">Добавить родителей списком</h2>
        <p style="color: var(--text-muted); font-size: 13px;">По строке на родителя: «Фамилия Имя Отчество;логин;пароль» (пароль можно опустить — сгенерируется). После импорта привяжите родителя к ученику в блоке ниже.</p>
        <?php if (isset($bulkParentsErrors)): ?>
            <div class="alert alert-error" style="margin-top: 8px;">Ошибки:<br><?= $bulkParentsErrors ?></div>
        <?php endif; ?>
        <form method="POST" class="auth-form auth-form-compact">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="bulk_add_parents">
            <input type="hidden" name="group_id" value="<?= $editGroup['id'] ?>">
            <div class="form-group">
                <label for="bulk_parents">Родители</label>
                <textarea id="bulk_parents" name="bulk_parents" rows="6" style="font-family: monospace;" placeholder="Иванова Мария Петровна;ivanova_m;parol1&#10;Петрова Ольга Ивановна;petrova"></textarea>
            </div>
            <div class="form-actions">
                <button type="submit" class="btn btn-primary">Импортировать</button>
            </div>
        </form>

        <?php $pendingParents = $_SESSION['bulk_parents_created'] ?? []; ?>
        <?php if ($pendingParents): ?>
        <h2 style="margin-top: 24px;">Привязать импортированных родителей к ученикам</h2>
        <div class="table-wrapper">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Родитель</th>
                        <th>Ученик класса «<?= htmlspecialchars($editGroup['name']) ?>»</th>
                        <th>Действия</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($pendingParents as $pp): ?>
                    <?php
                        $attachedIds = array_map(fn (array $c): int => (int) $c['user_id'], Parents::getChildren((int) $pp['id']));
                        $freeStudents = array_values(array_filter($groupUsers, fn (array $gu): bool => !in_array((int) $gu['id'], $attachedIds, true)));
                    ?>
                    <tr>
                        <td><?= htmlspecialchars($pp['name']) ?></td>
                        <td>
                            <?php if ($freeStudents): ?>
                            <form method="POST" class="inline-form" style="display:flex;gap:8px;">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="attach_parent">
                                <input type="hidden" name="parent_id" value="<?= (int) $pp['id'] ?>">
                                <select name="student_id" required>
                                    <option value="">— выберите ученика —</option>
                                    <?php foreach ($freeStudents as $gs): ?>
                                        <option value="<?= (int) $gs['id'] ?>"><?= htmlspecialchars($gs['login']) ?> (<?= htmlspecialchars($gs['display_name']) ?>)</option>
                                    <?php endforeach; ?>
                                </select>
                                <button type="submit" class="btn btn-small btn-primary">Привязать</button>
                            </form>
                            <?php else: ?>
                            <span style="color: var(--text-muted);">все ученики класса уже привязаны</span>
                            <?php endif; ?>
                        </td>
                        <td></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <form method="POST" style="margin-top: 8px;">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="dismiss_parents">
            <button type="submit" class="btn btn-secondary">Скрыть блок привязки</button>
        </form>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <div class="admin-section">
        <h2>Список классов (<?= count($groups) ?>)</h2>
        <div class="table-wrapper">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Название</th>
                        <th>Описание</th>
                        <th>Учеников</th>
                        <th>Действия</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($groups as $g): ?>
                    <tr>
                        <td><?= $g['id'] ?></td>
                        <td><?= htmlspecialchars($g['name']) ?></td>
                        <td><?= htmlspecialchars($g['description']) ?></td>
                        <td><?= (int) $g['user_count'] ?></td>
                        <td>
                          <div class="actions">
                            <a href="<?= BASE_URL ?>/index.php?page=admin-groups&edit=<?= $g['id'] ?>" class="btn btn-small btn-secondary">Ред.</a>
                            <a href="<?= BASE_URL ?>/index.php?page=admin-groups&edit=<?= $g['id'] ?>#oge-results" class="btn btn-small btn-secondary">Результаты</a>
                            <form method="POST" class="inline-form" onsubmit="return confirm('Удалить класс <?= htmlspecialchars($g['name']) ?>?')">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?= $g['id'] ?>">
                                <button type="submit" class="btn btn-small btn-danger">Удал.</button>
                            </form>
                          </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>