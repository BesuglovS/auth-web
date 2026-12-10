<?php
/**
 * История попыток решения задач (контест-подобная модель).
 *
 * progress.php хранит только последнее состояние модуля. Здесь — каждая
 * проверка ответа отдельной строкой: задача, статус, баллы, ответ ученика,
 * детали (для заданий с тестами/клетками) и время. Клиент — канонический
 * shared/js/attempts-client.js (копия — oge-web/js/attempts-client.js).
 *
 * Правила доступа (аналогично progress.php / track.php):
 *  - браузерный запрос (с Origin): нужен вход по куке auth_session,
 *    Origin должен быть в ALLOWED_ORIGINS;
 *  - серверный запрос (без Origin, curl с сервера): разрешён с ALLOWED_IPS
 *    и может передавать user_id явно (для отчётов курса).
 *
 * GET  ?course=oge[&task=oge1][&status=accepted][&limit=50][&before_id=N]
 *      → {attempts:[...], total:N}
 * POST {course,task,...} или {course,attempts:[...]} → upsert попыток
 *
 * Идемпотентность: client_attempt_id + UNIQUE(user_id, client_attempt_id).
 * Повторная отправка из outbox не создаёт дубль.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/Database.php';
require_once __DIR__ . '/../includes/Auth.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    setCorsHeaders();
    http_response_code(200);
    exit;
}

setCorsHeaders();

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
$ip = $_SERVER['REMOTE_ADDR'] ?? '';
$isServer = ($origin === '');

if ($isServer) {
    if (!in_array($ip, ALLOWED_IPS, true)) {
        http_response_code(403);
        echo json_encode(['error' => 'Forbidden']);
        exit;
    }
} elseif (!in_array($origin, ALLOWED_ORIGINS, true)) {
    http_response_code(403);
    echo json_encode(['error' => 'Forbidden']);
    exit;
}

Database::initialize();
$db = Database::getInstance();

function attemptsJsonError(string $message, int $code): void
{
    http_response_code($code);
    echo json_encode(['error' => $message], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function validCourse(string $course): bool
{
    return preg_match('/^[a-z0-9_-]{1,32}$/', $course) === 1;
}

function validTask(string $task): bool
{
    return preg_match('/^[a-zA-Z0-9_.:-]{1,64}$/', $task) === 1;
}

function validStatus(string $status): bool
{
    return in_array($status, ['accepted', 'wrong_answer', 'partial'], true);
}

/**
 * Нормализовать попытку. Возвращает null при некорректных данных —
 * вызывающий код отвечает 400 и не пишет частичный батч.
 */
function normalizeAttempt(array $item, string $topCourse): ?array
{
    $course = isset($item['course']) && $item['course'] !== ''
        ? (string) $item['course'] : $topCourse;
    if (!validCourse($course)) {
        return null;
    }

    $task = isset($item['task']) ? (string) $item['task'] : '';
    if (!validTask($task)) {
        return null;
    }

    $maxScore = isset($item['max_score']) && is_numeric($item['max_score'])
        ? (int) $item['max_score'] : 1;
    if ($maxScore < 1 || $maxScore > 1000) {
        return null;
    }

    $score = isset($item['score']) && is_numeric($item['score'])
        ? (int) $item['score'] : 0;
    if ($score < 0 || $score > $maxScore) {
        return null;
    }

    $status = isset($item['status']) ? (string) $item['status'] : '';
    if (!validStatus($status)) {
        // Старые/упрощённые клиенты присылают только correct.
        if (isset($item['correct'])) {
            $status = !empty($item['correct']) ? 'accepted' : 'wrong_answer';
        } else {
            $status = $score > 0
                ? ($score >= $maxScore ? 'accepted' : 'partial')
                : 'wrong_answer';
        }
    }
    if ($status === 'accepted') {
        // «Принято» означает все баллы.
        $score = $maxScore;
    } elseif ($status === 'wrong_answer') {
        // Клиент мог прислать только correct=false, но с частичными баллами.
        if ($score >= $maxScore) {
            $status = 'accepted';
        } elseif ($score > 0) {
            $status = 'partial';
        }
    } elseif ($status === 'partial' && $score === 0) {
        $status = 'wrong_answer';
    }
    // Явный partial при score == max_score сохраняем: так бывает в задании 15,
    // когда клетки совпали, но программа не завершилась/выставлены вручную.

    $answer = isset($item['answer']) ? sanitizeString((string) $item['answer']) : '';
    if (strlen($answer) > 2000) {
        return null;
    }

    $details = null;
    if (isset($item['details'])) {
        $rawDetails = $item['details'];
        if (is_array($rawDetails) || is_object($rawDetails)) {
            $details = json_encode($rawDetails, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($details === false || strlen($details) > 8192) {
                return null;
            }
        } elseif (is_string($rawDetails)) {
            $details = $rawDetails;
            if (strlen($details) > 8192) {
                return null;
            }
        }
    }

    $clientAttemptId = isset($item['client_attempt_id'])
        ? (string) $item['client_attempt_id'] : '';
    if ($clientAttemptId !== '') {
        if (preg_match('/^[A-Za-z0-9._:-]{1,64}$/', $clientAttemptId) !== 1) {
            return null;
        }
    } else {
        $clientAttemptId = null;
    }

    return [
        'course' => $course,
        'task' => $task,
        'status' => $status,
        'score' => $score,
        'max_score' => $maxScore,
        'answer' => $answer,
        'details' => $details,
        'client_attempt_id' => $clientAttemptId,
    ];
}

/**
 * Фиксированное окно на user_id: не более 60 запросов за 60 секунд.
 * Один запрос может содержать батч (outbox после офлайна), поэтому
 * лимит считает запросы, а не попытки.
 */
function attemptsRateAllowed(PDO $db, int $userId): bool
{
    $name = 'attempts:' . $userId;
    $window = 60;
    $limit = 60;
    $now = time();

    $db->exec('BEGIN IMMEDIATE');
    $driverTxn = $db->inTransaction();
    try {
        $stmt = $db->prepare("SELECT window_started_at, hits FROM rate_limits WHERE name = ?");
        $stmt->execute([$name]);
        $row = $stmt->fetch();
        $allowed = true;

        if (!$row || ($now - (int) $row['window_started_at']) >= $window) {
            $stmt = $db->prepare(
                "INSERT INTO rate_limits (name, window_started_at, hits) VALUES (?, ?, 1)
                 ON CONFLICT(name) DO UPDATE SET
                   window_started_at = excluded.window_started_at,
                   hits = 1"
            );
            $stmt->execute([$name, $now]);
        } elseif ((int) $row['hits'] >= $limit) {
            $allowed = false;
        } else {
            $db->prepare("UPDATE rate_limits SET hits = hits + 1 WHERE name = ?")
               ->execute([$name]);
        }

        if ($driverTxn) {
            $db->commit();
        } else {
            $db->exec('COMMIT');
        }
        return $allowed;
    } catch (Throwable $e) {
        try {
            if ($driverTxn) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
            } else {
                $db->exec('ROLLBACK');
            }
        } catch (Throwable $ignored) {}
        throw $e;
    }
}

function attemptRow(array $row): array
{
    $details = $row['details'] ?? null;
    if (is_string($details) && $details !== '') {
        $decoded = json_decode($details, true);
        if ($decoded !== null) {
            $details = $decoded;
        }
    }
    return [
        'id' => (int) $row['id'],
        'course' => $row['course'],
        'task' => $row['task'],
        'status' => $row['status'],
        'score' => (int) $row['score'],
        'max_score' => (int) $row['max_score'],
        'answer' => $row['answer'],
        'details' => $details,
        'created_at' => $row['created_at'],
    ];
}

// ─── Читаем тело POST один раз (php://input нельзя надёжно читать дважды) ───
$rawBody = '';
$body = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $rawBody = file_get_contents('php://input') ?: '';
    if (strlen($rawBody) > 262144) {
        attemptsJsonError('Слишком большой запрос', 413);
    }
    $body = json_decode($rawBody, true);
    if (!is_array($body)) {
        attemptsJsonError('Invalid JSON', 400);
    }
}

// ─── Определяем пользователя ───
$userId = null;
if (Auth::isLoggedIn()) {
    $userId = (int) Auth::getUserId();
} elseif ($isServer) {
    $candidate = $_GET['user_id'] ?? ($body['user_id'] ?? null);
    if ($candidate !== null) {
        $userId = (int) $candidate;
    }
}

if ($userId === null || $userId <= 0) {
    http_response_code(401);
    echo json_encode(['authenticated' => false, 'error' => 'Требуется авторизация']);
    exit;
}

// ─── GET: история попыток ───
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $course = isset($_GET['course']) ? (string) $_GET['course'] : '';
    if ($course !== '' && !validCourse($course)) {
        attemptsJsonError('Invalid course', 400);
    }
    $task = isset($_GET['task']) ? (string) $_GET['task'] : '';
    if ($task !== '' && !validTask($task)) {
        attemptsJsonError('Invalid task', 400);
    }
    $status = isset($_GET['status']) ? (string) $_GET['status'] : '';
    if ($status !== '' && !validStatus($status)) {
        attemptsJsonError('Invalid status', 400);
    }
    $limit = isset($_GET['limit']) ? (int) $_GET['limit'] : 50;
    $limit = max(1, min(200, $limit));
    $beforeId = isset($_GET['before_id']) ? (int) $_GET['before_id'] : 0;

    $conds = ['user_id = ?'];
    $params = [$userId];
    if ($course !== '') {
        $conds[] = 'course = ?';
        $params[] = $course;
    }
    if ($task !== '') {
        $conds[] = 'task = ?';
        $params[] = $task;
    }
    if ($status !== '') {
        $conds[] = 'status = ?';
        $params[] = $status;
    }
    if ($beforeId > 0) {
        $conds[] = 'id < ?';
        $params[] = $beforeId;
    }
    $where = implode(' AND ', $conds);

    $countStmt = $db->prepare("SELECT COUNT(*) FROM attempts WHERE $where");
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    $sql = "SELECT id, course, task, status, score, max_score, answer, details, created_at
              FROM attempts WHERE $where ORDER BY id DESC LIMIT ?";
    $stmt = $db->prepare($sql);
    $stmt->execute(array_merge($params, [$limit]));
    $rows = array_map('attemptRow', $stmt->fetchAll());

    echo json_encode([
        'attempts' => $rows,
        'total' => $total,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

// ─── POST: запись попыток ───
$topCourse = isset($body['course']) ? (string) $body['course'] : '';
if ($topCourse !== '' && !validCourse($topCourse)) {
    attemptsJsonError('Invalid course', 400);
}

$rawItems = [];
if (isset($body['attempts'])) {
    if (!is_array($body['attempts']) || count($body['attempts']) === 0 || count($body['attempts']) > 50) {
        attemptsJsonError('attempts must be a non-empty array of up to 50 items', 400);
    }
    $rawItems = $body['attempts'];
} else {
    $rawItems = [$body];
}

$items = [];
foreach ($rawItems as $rawItem) {
    if (!is_array($rawItem)) {
        attemptsJsonError('Each attempt must be an object', 400);
    }
    $item = normalizeAttempt($rawItem, $topCourse);
    if ($item === null) {
        attemptsJsonError('Invalid attempt data', 400);
    }
    $items[] = $item;
}

try {
    if (!attemptsRateAllowed($db, $userId)) {
        http_response_code(429);
        echo json_encode([
            'error' => 'Слишком много запросов. Попробуйте через минуту.',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
} catch (Throwable $e) {
    // Rate-limiter — эшелон защиты; его сбой не должен терять попытки.
    error_log('[attempts] rate-limit failed: ' . $e->getMessage());
}

$insert = $db->prepare(
    "INSERT INTO attempts
        (user_id, course, task, status, score, max_score, answer, details, client_attempt_id)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
     ON CONFLICT(user_id, client_attempt_id) DO NOTHING"
);
$selectExisting = $db->prepare(
    "SELECT id FROM attempts WHERE user_id = ? AND client_attempt_id = ?"
);

$saved = 0;
$duplicates = 0;
$ids = [];
try {
    $db->beginTransaction();
    foreach ($items as $item) {
        $insert->execute([
            $userId,
            $item['course'],
            $item['task'],
            $item['status'],
            $item['score'],
            $item['max_score'],
            $item['answer'],
            $item['details'],
            $item['client_attempt_id'],
        ]);
        if ($insert->rowCount() > 0) {
            $id = (int) $db->lastInsertId();
            $ids[] = $id;
            $saved++;
            continue;
        }
        // Дубль по client_attempt_id — возвращаем id существующей записи.
        $duplicates++;
        if ($item['client_attempt_id'] !== null) {
            $selectExisting->execute([$userId, $item['client_attempt_id']]);
            $existingId = $selectExisting->fetchColumn();
            if ($existingId !== false) {
                $ids[] = (int) $existingId;
            }
        }
    }
    $db->commit();
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    error_log('[attempts] insert failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Не удалось сохранить попытку'], JSON_UNESCAPED_UNICODE);
    exit;
}

echo json_encode([
    'success' => true,
    'saved' => $saved,
    'duplicates' => $duplicates,
    'ids' => $ids,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
