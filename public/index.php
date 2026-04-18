<?php
header('Content-Type: application/json');

// --- КОНФИГУРАЦИЯ И БД ---
$uploadDir = __DIR__ . '/../uploads/';
if (!is_dir($uploadDir)) {
    mkdir($uploadDir, 0755, true);
}

// Создаём директорию для БД, если не существует
$dataDir = dirname(__DIR__) . '/data';
if (!is_dir($dataDir)) {
    mkdir($dataDir, 0755, true);
}

$dbPath = $dataDir . '/app.db';
$db = new PDO('sqlite:' . $dbPath);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec("PRAGMA journal_mode=WAL;");

$db->exec("CREATE TABLE IF NOT EXISTS users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    email TEXT UNIQUE NOT NULL,
    password TEXT NOT NULL,
    first_name TEXT NOT NULL,
    last_name TEXT NOT NULL,
    token TEXT
)");

$db->exec("CREATE TABLE IF NOT EXISTS files (
    file_id TEXT PRIMARY KEY,
    user_id INTEGER NOT NULL,
    name TEXT NOT NULL,
    filename TEXT NOT NULL,
    mime_type TEXT,
    FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
)");

$db->exec("CREATE TABLE IF NOT EXISTS file_access (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    file_id TEXT NOT NULL,
    user_id INTEGER NOT NULL,
    type TEXT NOT NULL DEFAULT 'co-author',
    UNIQUE(file_id, user_id),
    FOREIGN KEY(file_id) REFERENCES files(file_id) ON DELETE CASCADE,
    FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
)");

// --- УТИЛИТЫ ---
function respond($status, $data) {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function getAuthUser($db) {
    $headers = getallheaders();
    $auth = $headers['Authorization'] ?? '';
    if (strpos($auth, 'Bearer ') !== 0) return null;
    $token = trim(substr($auth, 7));
    $stmt = $db->prepare("SELECT id, email, first_name, last_name FROM users WHERE token = ?");
    $stmt->execute([$token]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

function requireAuth($db) {
    $user = getAuthUser($db);
    if (!$user) respond(403, ["message" => "Login failed"]);
    return $user;
}

function respondValidation($errors) {
    respond(422, ["success" => false, "code" => 422, "message" => $errors]);
}

function generateFileId() {
    return substr(bin2hex(random_bytes(5)), 0, 10);
}

// --- РОУТИНГ ---
$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];
$uri = rtrim($uri, '/');
$parts = explode('/', trim($uri, '/'));

// Удаляем базовый путь если есть
if (in_array('api-file', $parts)) {
    $apiIndex = array_search('api-file', $parts);
    $parts = array_slice($parts, $apiIndex + 1);
}

$route = implode('/', $parts);
$input = json_decode(file_get_contents('php://input'), true) ?: [];

// --- ОБРАБОТКА МАРШРУТОВ ---

// 1. Авторизация
if ($method === 'POST' && $route === 'authorization') {
    if (empty($input['email']) || empty($input['password'])) {
        $err = [];
        if (empty($input['email'])) $err['email'] = ["field email can not be blank"];
        if (empty($input['password'])) $err['password'] = ["field password can not be blank"];
        respondValidation($err);
    }
    $stmt = $db->prepare("SELECT id, password FROM users WHERE email = ?");
    $stmt->execute([$input['email']]);
    $user = $stmt->fetch();
    if (!$user || !password_verify($input['password'], $user['password'])) {
        respond(401, ["success" => false, "code" => 401, "message" => "Authorization failed"]);
    }
    $token = bin2hex(random_bytes(32));
    $db->prepare("UPDATE users SET token = ? WHERE id = ?")->execute([$token, $user['id']]);
    respond(200, ["success" => true, "code" => 200, "message" => "Success", "token" => $token]);
}

// 2. Регистрация
if ($method === 'POST' && $route === 'registration') {
    $err = [];
    $email = $input['email'] ?? '';
    $pass = $input['password'] ?? '';
    $fn = $input['first_name'] ?? '';
    $ln = $input['last_name'] ?? '';

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $err['email'] = ["invalid email format"];
    if (!preg_match('/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d).{3,}$/', $pass)) $err['password'] = ["password must contain at least 1 lowercase, 1 uppercase, 1 digit and be 3+ chars"];
    if (strlen(trim($fn)) < 2) $err['first_name'] = ["first_name must be at least 2 characters"];
    if (strlen(trim($ln)) < 2) $err['last_name'] = ["last_name must be at least 2 characters"];
    if (!empty($err)) respondValidation($err);

    $db->prepare("SELECT id FROM users WHERE email = ?")->execute([$email]);
    if ($db->query("SELECT COUNT(*) FROM users WHERE email = '$email'")->fetchColumn() > 0) {
        $err['email'] = ["email already exists"]; respondValidation($err);
    }

    $hash = password_hash($pass, PASSWORD_DEFAULT);
    $token = bin2hex(random_bytes(32));
    $stmt = $db->prepare("INSERT INTO users (email, password, first_name, last_name, token) VALUES (?, ?, ?, ?, ?)");
    $stmt->execute([$email, $hash, trim($fn), trim($ln), $token]);
    respond(201, ["success" => true, "code" => 201, "message" => "Success", "token" => $token]);
}

// --- ЗАЩИЩЕННЫЕ МАРШРУТЫ ---
$user = null;
try { $user = requireAuth($db); } catch(Exception $e) { exit; }

// 3. Логаут
if ($method === 'GET' && $route === 'logout') {
    $db->prepare("UPDATE users SET token = NULL WHERE id = ?")->execute([$user['id']]);
    http_response_code(204); exit;
}

// 4. Загрузка файлов
if ($method === 'POST' && $route === 'files') {
    $allowed = ['doc', 'pdf', 'docx', 'zip', 'jpeg', 'jpg', 'png'];
    $results = [];

    // 1. Нормализация $_FILES (приводим к единому формату для 1 или N файлов)
    $rawFiles = $_FILES['files'] ?? null;
    if (!$rawFiles || empty($rawFiles['name'])) {
        respond(200, []);
        exit;
    }

    $files = [];
    if (is_string($rawFiles['name'])) {
        // Загружен 1 файл
        $files = [
            'name'     => [$rawFiles['name']],
            'type'     => [$rawFiles['type']],
            'tmp_name' => [$rawFiles['tmp_name']],
            'size'     => [$rawFiles['size']],
            'error'    => [$rawFiles['error']]
        ];
    } else {
        // Загружено несколько файлов
        $files = $rawFiles;
    }

    // 2. Обработка каждого файла
    for ($idx = 0; $idx < count($files['name']); $idx++) {
        $name = $files['name'][$idx];
        if (empty($name)) continue; // Пропускаем пустые слоты

        $size = $files['size'][$idx];
        $tmp  = $files['tmp_name'][$idx];
        $ext  = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        // Валидация
        if ($size > 2 * 1024 * 1024) {
            $results[] = ["success" => false, "message" => ["file too large (max 2MB)"], "name" => $name];
            continue;
        }
        if (!in_array($ext, $allowed)) {
            $results[] = ["success" => false, "message" => ["invalid file type"], "name" => $name];
            continue;
        }
        if (!is_uploaded_file($tmp)) {
            $results[] = ["success" => false, "message" => ["upload error"], "name" => $name];
            continue;
        }

        // Генерация ID и переименование при конфликте
        $fileId      = generateFileId();
        $baseName    = pathinfo($name, PATHINFO_FILENAME);
        $displayName = $name;
        $renameCounter = 1; // 🔧 Исправлен конфликт имен с циклом

        while ($db->query("SELECT COUNT(*) FROM files WHERE user_id = {$user['id']} AND name = '$displayName'")->fetchColumn() > 0) {
            $displayName = "{$baseName}({$renameCounter}).{$ext}";
            $renameCounter++;
        }

        // Сохранение на диск
        $savedName = $fileId . '.' . $ext;
        if (!move_uploaded_file($tmp, $uploadDir . $savedName)) {
            $results[] = ["success" => false, "message" => ["server storage error"], "name" => $name];
            continue;
        }

        // Запись в БД
        $db->prepare("INSERT INTO files (file_id, user_id, name, filename, mime_type) VALUES (?, ?, ?, ?, ?)")
            ->execute([$fileId, $user['id'], $displayName, $savedName, $files['type'][$idx] ?? 'application/octet-stream']);

        $results[] = [
            "success" => true,
            "code"    => 200,
            "message" => "Success",
            "name"    => $displayName,
            "url"     => "{{host}}/files/{$fileId}",
            "file_id" => $fileId
        ];
    }

    respond(200, $results);
}

// Парсинг ID из маршрута
preg_match('#^files/([^/]+)(/accesses)?$#', $route, $matches);
$fileId = $matches[1] ?? null;
$isAccessRoute = !empty($matches[2]);

// Вспомогательная проверка владения
function checkFileOwner($db, $fileId, $userId) {
    $stmt = $db->prepare("SELECT f.*, fa.type FROM files f LEFT JOIN file_access fa ON f.file_id = fa.file_id AND fa.user_id = ? WHERE f.file_id = ?");
    $stmt->execute([$userId, $fileId]);
    $file = $stmt->fetch();
    if (!$file) respond(404, ["message" => "Not found", "code" => 404]);
    if ($file['user_id'] != $userId && $file['type'] !== 'author') respond(403, ["message" => "Forbidden for you"]);
    return $file;
}

if ($fileId) {
    $fileStmt = $db->prepare("SELECT * FROM files WHERE file_id = ?");
    $fileStmt->execute([$fileId]);
    $file = $fileStmt->fetch();
    if (!$file) respond(404, ["message" => "Not found", "code" => 404]);

    // 5. Редактирование имени
    if ($method === 'PATCH' && !$isAccessRoute) {
        checkFileOwner($db, $fileId, $user['id']);
        if (empty($input['name'])) respondValidation(['name' => ["name can not be blank"]]);
        if ($db->query("SELECT COUNT(*) FROM files WHERE user_id = {$user['id']} AND name = '{$input['name']}' AND file_id != '$fileId'")->fetchColumn() > 0) {
            respondValidation(['name' => ["name must be unique for user"]]);
        }
        $db->prepare("UPDATE files SET name = ? WHERE file_id = ?")->execute([$input['name'], $fileId]);
        respond(200, ["success" => true, "code" => 200, "message" => "Renamed"]);
    }

    // 6. Удаление файла
    if ($method === 'DELETE' && !$isAccessRoute) {
        checkFileOwner($db, $fileId, $user['id']);
        @unlink($uploadDir . $file['filename']);
        $db->prepare("DELETE FROM files WHERE file_id = ?")->execute([$fileId]);
        respond(200, ["success" => true, "code" => 200, "message" => "File deleted"]);
    }

    // 7. Скачивание файла
    if ($method === 'GET' && !$isAccessRoute) {
        $access = $db->query("SELECT user_id, type FROM file_access WHERE file_id = '$fileId' AND user_id = {$user['id']}")->fetch();
        if ($file['user_id'] != $user['id'] && !$access) respond(403, ["message" => "Forbidden for you"]);
        $filePath = $uploadDir . $file['filename'];
        if (!file_exists($filePath)) respond(404, ["message" => "Not found", "code" => 404]);
        header('Content-Description: File Transfer');
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . basename($file['name']) . '"');
        header('Content-Length: ' . filesize($filePath));
        readfile($filePath);
        exit;
    }

    // 8. Управление доступами
    if ($isAccessRoute) {
        if ($file['user_id'] != $user['id']) respond(403, ["message" => "Forbidden for you"]);

        // Добавление доступа
        if ($method === 'POST') {
            $email = $input['email'] ?? '';
            $target = $db->query("SELECT id, first_name, last_name FROM users WHERE email = '$email'")->fetch();
            if (!$target) respond(404, ["message" => "Not found", "code" => 404]);
            if ($target['id'] == $user['id']) respond(403, ["message" => "Forbidden for you"]);
            $db->prepare("INSERT OR REPLACE INTO file_access (file_id, user_id, type) VALUES (?, ?, 'co-author')")->execute([$fileId, $target['id']]);
        }
        // Удаление доступа
        elseif ($method === 'DELETE') {
            $email = $input['email'] ?? '';
            $target = $db->query("SELECT id FROM users WHERE email = '$email'")->fetch();
            if (!$target) respond(404, ["message" => "Not found", "code" => 404]);
            if ($target['id'] == $user['id']) respond(403, ["message" => "Forbidden for you"]);
            $del = $db->prepare("DELETE FROM file_access WHERE file_id = ? AND user_id = ?");
            $del->execute([$fileId, $target['id']]);
        }
        // Получение списка доступов
        $accessStmt = $db->query("
            SELECT u.first_name || ' ' || u.last_name as fullname, u.email, fa.type 
            FROM file_access fa JOIN users u ON fa.user_id = u.id 
            WHERE fa.file_id = '$fileId'
            UNION ALL
            SELECT u.first_name || ' ' || u.last_name, u.email, 'author' 
            FROM files f JOIN users u ON f.user_id = u.id 
            WHERE f.file_id = '$fileId'
        ");
        $accessList = $accessStmt->fetchAll(PDO::FETCH_ASSOC);
        $accessList = array_map(function($a){ return array_merge($a, ["code" => 200]); }, $accessList);
        respond(200, $accessList);
    }
}

// 9. Мои файлы (Disk)
if ($method === 'GET' && $route === 'files/disk') {
    $stmt = $db->query("
        SELECT f.file_id, f.name, 'http://'.:host.'/files/'||f.file_id as url
        FROM files f WHERE f.user_id = {$user['id']}
    ");
    $stmt->bindValue(':host', $_SERVER['HTTP_HOST'] . '/api-file');
    $myFiles = $stmt->fetchAll();
    foreach ($myFiles as &$file) {
        $acc = $db->query("
            SELECT u.first_name || ' ' || u.last_name as fullname, u.email, fa.type FROM file_access fa 
            JOIN users u ON fa.user_id = u.id WHERE fa.file_id = '{$file['file_id']}'
            UNION ALL SELECT u.first_name || ' ' || u.last_name, u.email, 'author' FROM users u WHERE u.id = {$user['id']}
        ")->fetchAll(PDO::FETCH_ASSOC);
        $file['accesses'] = array_map(fn($a) => array_merge($a, ["code" => 200]), $acc);
        $file['code'] = 200;
    }
    respond(200, $myFiles);
}

// 10. Общие файлы (Shared)
if ($method === 'GET' && $route === 'files/shared') {
    $stmt = $db->query("
        SELECT f.file_id, f.name, 'http://'.:host.'/files/'||f.file_id as url
        FROM file_access fa JOIN files f ON fa.file_id = f.file_id
        WHERE fa.user_id = {$user['id']} AND f.user_id != {$user['id']}
    ");
    $stmt->bindValue(':host', $_SERVER['HTTP_HOST'] . '/api-file');
    $shared = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $shared = array_map(fn($f) => array_merge($f, ["code" => 200]), $shared);
    respond(200, $shared);
}

respond(404, ["message" => "Not found", "code" => 404]);