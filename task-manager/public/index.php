<?php
declare(strict_types=1);

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
    'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
]);
session_start();

$storagePath = dirname(__DIR__) . '/storage/tasks.json';
$csrfToken = $_SESSION['csrf_token'] ??= bin2hex(random_bytes(32));
$error = '';
$statusCode = 200;
$submittedTitle = '';
$scriptDirectory = str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/')));
$redirectPath = rtrim($scriptDirectory, '/') . '/';
if ($redirectPath === '') {
    $redirectPath = '/';
}

function accessTasks(string $path, ?callable $mutate = null): array
{
    $handle = fopen($path, 'c+');
    if ($handle === false) {
        throw new RuntimeException('Could not open task storage.');
    }

    $lock = $mutate === null ? LOCK_SH : LOCK_EX;
    if (!flock($handle, $lock)) {
        fclose($handle);
        throw new RuntimeException('Could not lock task storage.');
    }

    try {
        rewind($handle);
        $contents = stream_get_contents($handle);
        if ($contents === false) {
            throw new RuntimeException('Could not read task storage.');
        }

        try {
            $tasks = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Task storage contains invalid JSON.', 0, $exception);
        }

        if (!is_array($tasks) || !array_is_list($tasks)) {
            throw new RuntimeException('Task storage has an invalid format.');
        }
        foreach ($tasks as $task) {
            if (
                !is_array($task)
                || !is_string($task['id'] ?? null)
                || !is_string($task['title'] ?? null)
                || !is_bool($task['completed'] ?? null)
                || !is_string($task['created_at'] ?? null)
            ) {
                throw new RuntimeException('Task storage contains an invalid task.');
            }
        }

        if ($mutate !== null) {
            $tasks = $mutate($tasks);
            $json = json_encode($tasks, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
            rewind($handle);
            if (!ftruncate($handle, 0)) {
                throw new RuntimeException('Could not clear task storage.');
            }

            $written = 0;
            $length = strlen($json);
            while ($written < $length) {
                $bytes = fwrite($handle, substr($json, $written));
                if ($bytes === false || $bytes === 0) {
                    throw new RuntimeException('Could not write task storage.');
                }
                $written += $bytes;
            }
            if (!fflush($handle)) {
                throw new RuntimeException('Could not flush task storage.');
            }
        }

        return $tasks;
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

function escape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedTitle = trim((string) ($_POST['title'] ?? ''));
    $postedToken = (string) ($_POST['csrf_token'] ?? '');

    if (!hash_equals($csrfToken, $postedToken)) {
        $statusCode = 403;
        $error = 'ページを再読み込みして、もう一度お試しください。';
    } else {
        $action = (string) ($_POST['action'] ?? '');
        $taskId = (string) ($_POST['task_id'] ?? '');

        try {
            if ($action === 'add') {
                $titleLength = preg_match_all('/./us', $submittedTitle);
                if ($submittedTitle === '' || $titleLength === false || $titleLength > 200) {
                    $statusCode = 422;
                    $error = 'タスク名を1〜200文字で入力してください。';
                } else {
                    accessTasks($storagePath, static function (array $tasks) use ($submittedTitle): array {
                        $tasks[] = [
                            'id' => bin2hex(random_bytes(16)),
                            'title' => $submittedTitle,
                            'completed' => false,
                            'created_at' => date(DATE_ATOM),
                        ];
                        return $tasks;
                    });
                    header('Location: ' . $redirectPath, true, 303);
                    exit;
                }
            } elseif ($action === 'toggle' || $action === 'delete') {
                $found = false;
                accessTasks($storagePath, static function (array $tasks) use ($action, $taskId, &$found): array {
                    foreach ($tasks as $index => $task) {
                        if (($task['id'] ?? null) !== $taskId) {
                            continue;
                        }
                        $found = true;
                        if ($action === 'delete') {
                            array_splice($tasks, $index, 1);
                        } else {
                            $tasks[$index]['completed'] = !($task['completed'] ?? false);
                        }
                        break;
                    }
                    return $tasks;
                });
                if (!$found) {
                    $statusCode = 404;
                    $error = '指定したタスクが見つかりません。';
                } else {
                    header('Location: ' . $redirectPath, true, 303);
                    exit;
                }
            } else {
                $statusCode = 400;
                $error = '不正な操作です。';
            }
        } catch (RuntimeException $exception) {
            error_log($exception->getMessage());
            $statusCode = 500;
            $error = 'タスクを保存できませんでした。サーバーログを確認してください。';
        }
    }
}

try {
    $tasks = accessTasks($storagePath);
} catch (RuntimeException $exception) {
    error_log($exception->getMessage());
    $statusCode = 500;
    $error = 'タスクを読み込めませんでした。サーバーログを確認してください。';
    $tasks = [];
}

http_response_code($statusCode);
$remainingCount = count(array_filter($tasks, static fn (array $task): bool => !($task['completed'] ?? false)));
?>
<!doctype html>
<html lang="ja">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>タスク管理</title>
    <style>
        :root {
            color-scheme: light;
            font-family: system-ui, -apple-system, "Segoe UI", sans-serif;
            color: #1e293b;
            background: #f1f5f9;
        }
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; padding: 48px 20px; }
        main { width: min(100%, 640px); margin: 0 auto; }
        .card {
            padding: 32px;
            background: #fff;
            border: 1px solid #e2e8f0;
            border-radius: 20px;
            box-shadow: 0 16px 40px rgb(15 23 42 / 7%);
        }
        h1 { margin: 0; font-size: 1.8rem; letter-spacing: -.03em; }
        .subtitle { margin: 8px 0 28px; color: #64748b; }
        .add-form { display: flex; gap: 10px; }
        input[type="text"] {
            min-width: 0;
            flex: 1;
            padding: 12px 14px;
            border: 1px solid #cbd5e1;
            border-radius: 10px;
            font: inherit;
        }
        button {
            border: 0;
            border-radius: 10px;
            padding: 10px 14px;
            font: inherit;
            font-weight: 650;
            cursor: pointer;
        }
        .add-button { color: #fff; background: #4f46e5; }
        .add-button:hover { background: #4338ca; }
        .summary { margin: 28px 0 12px; color: #64748b; font-size: .92rem; }
        .task-list { margin: 0; padding: 0; list-style: none; }
        .task {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 14px 0;
            border-top: 1px solid #e2e8f0;
        }
        .task-title { flex: 1; overflow-wrap: anywhere; }
        .task.completed .task-title { color: #94a3b8; text-decoration: line-through; }
        .inline-form { margin: 0; }
        .toggle-button {
            width: 28px;
            height: 28px;
            padding: 0;
            border: 1px solid #cbd5e1;
            border-radius: 50%;
            color: #fff;
            background: #fff;
        }
        .completed .toggle-button { border-color: #4f46e5; background: #4f46e5; }
        .delete-button { color: #64748b; background: transparent; }
        .delete-button:hover { color: #b91c1c; background: #fef2f2; }
        .empty { padding: 24px 0; border-top: 1px solid #e2e8f0; color: #94a3b8; text-align: center; }
        .error { margin: 0 0 16px; padding: 12px 14px; border-radius: 10px; color: #991b1b; background: #fef2f2; }
        @media (max-width: 480px) {
            body { padding: 24px 12px; }
            .card { padding: 22px 18px; }
            .add-form { align-items: stretch; flex-direction: column; }
        }
    </style>
</head>
<body>
<main>
    <section class="card" aria-labelledby="page-title">
        <h1 id="page-title">タスク管理</h1>
        <p class="subtitle">やることを整理して、ひとつずつ進めましょう。</p>

        <?php if ($error !== ''): ?>
            <p class="error" role="alert"><?= escape($error) ?></p>
        <?php endif; ?>

        <form class="add-form" method="post">
            <input type="hidden" name="csrf_token" value="<?= escape($csrfToken) ?>">
            <input type="hidden" name="action" value="add">
            <input type="text" name="title" maxlength="200" placeholder="新しいタスクを入力" value="<?= escape($submittedTitle) ?>" required>
            <button class="add-button" type="submit">追加する</button>
        </form>

        <p class="summary">未完了 <?= $remainingCount ?> 件 / 全 <?= count($tasks) ?> 件</p>
        <?php if ($tasks === []): ?>
            <p class="empty">タスクはまだありません。上から追加できます。</p>
        <?php else: ?>
            <ul class="task-list">
                <?php foreach ($tasks as $task): ?>
                    <?php $completed = (bool) ($task['completed'] ?? false); ?>
                    <li class="task<?= $completed ? ' completed' : '' ?>">
                        <form class="inline-form" method="post">
                            <input type="hidden" name="csrf_token" value="<?= escape($csrfToken) ?>">
                            <input type="hidden" name="action" value="toggle">
                            <input type="hidden" name="task_id" value="<?= escape((string) ($task['id'] ?? '')) ?>">
                            <button class="toggle-button" type="submit" aria-label="<?= $completed ? '未完了に戻す' : '完了にする' ?>"><?= $completed ? '✓' : '' ?></button>
                        </form>
                        <span class="task-title"><?= escape((string) ($task['title'] ?? '')) ?></span>
                        <form class="inline-form" method="post" onsubmit="return confirm('このタスクを削除しますか？');">
                            <input type="hidden" name="csrf_token" value="<?= escape($csrfToken) ?>">
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="task_id" value="<?= escape((string) ($task['id'] ?? '')) ?>">
                            <button class="delete-button" type="submit">削除</button>
                        </form>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
</main>
</body>
</html>
