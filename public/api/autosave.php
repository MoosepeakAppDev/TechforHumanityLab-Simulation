<?php
// GET  ?key=K                 -> {draft: {fields, updated_at} | null}
// POST key=K&fields=<json>    -> {saved_at}
// POST key=K&action=discard   -> {discarded: true}
require __DIR__ . '/../../includes/api.php';

[$pdo, $user] = apiBootstrap();
$key = validAutosaveKey($_REQUEST['key'] ?? '');
if ($key === null) {
    apiJson(['error' => 'bad_key'], 400);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiReleaseSession();
    apiJson(['draft' => autosaveDraft($pdo, (int)$user['id'], $key)]);
}

apiVerifyCsrf();
apiReleaseSession();
if (($_POST['action'] ?? '') === 'discard') {
    clearAutosaveDraft($pdo, (int)$user['id'], $key);
    apiJson(['discarded' => true]);
}

$fields = json_decode((string)($_POST['fields'] ?? ''), true);
if (!is_array($fields)) {
    apiJson(['error' => 'bad_payload'], 400);
}
// Only plain strings or lists of strings are stored.
$clean = [];
foreach ($fields as $name => $value) {
    if (!is_string($name) || strlen($name) > 80 || in_array($name, ['csrf_token', 'message_nonce'], true)) {
        continue;
    }
    if (is_array($value)) {
        $clean[$name] = array_values(array_map('strval', array_filter($value, 'is_scalar')));
    } elseif (is_scalar($value)) {
        $clean[$name] = (string)$value;
    }
}
try {
    $savedAt = saveAutosaveDraft($pdo, (int)$user['id'], $key, $clean);
} catch (RuntimeException $e) {
    apiJson(['error' => 'too_large', 'message' => $e->getMessage()], 413);
}
apiJson(['saved_at' => $savedAt]);
