<?php
// Server-side autosave of in-progress form text. Drafts are keyed per user by
// a short key such as "report:new:incident:12", "report:edit:5",
// "reflection:day:3" or "notes". See assets/app.js for the client side.

const AUTOSAVE_MAX_BYTES = 262144;

function validAutosaveKey($key): ?string {
    $key = (string)$key;
    return preg_match('/^[a-z0-9][a-z0-9:_-]{0,119}$/', $key) ? $key : null;
}

function autosaveDraft(PDO $pdo, int $userId, string $key): ?array {
    $stmt = $pdo->prepare('SELECT payload, updated_at FROM autosave_drafts WHERE user_id = ? AND draft_key = ? LIMIT 1');
    $stmt->execute([$userId, $key]);
    $row = $stmt->fetch();
    if (!$row) {
        return null;
    }
    $fields = json_decode((string)$row['payload'], true);
    $timestamp = strtotime((string)$row['updated_at']);
    return is_array($fields) ? ['fields' => $fields, 'updated_at' => (string)$row['updated_at'], 'updated_at_iso' => $timestamp ? date('c', $timestamp) : null] : null;
}

function saveAutosaveDraft(PDO $pdo, int $userId, string $key, array $fields): string {
    $payload = json_encode($fields, JSON_UNESCAPED_UNICODE);
    if ($payload === false || strlen($payload) > AUTOSAVE_MAX_BYTES) {
        throw new RuntimeException('Draft is too large to autosave.');
    }
    $now = date('Y-m-d H:i:s');
    $stmt = $pdo->prepare('INSERT INTO autosave_drafts (user_id, draft_key, payload, updated_at) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE payload = VALUES(payload), updated_at = VALUES(updated_at)');
    $stmt->execute([$userId, $key, $payload, $now]);
    return $now;
}

function clearAutosaveDraft(PDO $pdo, int $userId, string $key): void {
    $pdo->prepare('DELETE FROM autosave_drafts WHERE user_id = ? AND draft_key = ?')->execute([$userId, $key]);
    // Tell the browser (on its next page) to drop its local backup too.
    if (session_status() === PHP_SESSION_ACTIVE || PHP_SAPI === 'cli') {
        $_SESSION['clear_local_drafts'][$key] = $key;
    }
}

/** Keys whose local browser copies should be removed; consumed once. */
function takeClearedDraftKeys(): array {
    $keys = array_values($_SESSION['clear_local_drafts'] ?? []);
    unset($_SESSION['clear_local_drafts']);
    return $keys;
}

/** Attributes that switch on autosave for a <form>, embedding any saved draft. */
function autosaveFormAttributes(PDO $pdo, array $user, string $key): string {
    $draft = autosaveDraft($pdo, (int)$user['id'], $key);
    $attributes = ' data-autosave="' . htmlspecialchars($key, ENT_QUOTES) . '"';
    if ($draft) {
        $attributes .= ' data-autosave-draft="' . htmlspecialchars((string)json_encode($draft, JSON_UNESCAPED_UNICODE), ENT_QUOTES) . '"';
    }
    return $attributes;
}

function autosaveStatusHtml(): string {
    return '<p class="autosave-status" data-autosave-status role="status" aria-live="polite"></p>';
}

/** Private, autosaved notes for in-person work, shown beside the report editor. */
function savedNotesPanelHtml(PDO $pdo, array $user, string $targetTextareaId): string {
    $draft = autosaveDraft($pdo, (int)$user['id'], 'notes');
    $notes = (string)($draft['fields']['notes'] ?? '');
    return '<details class="card saved-notes"' . ($notes !== '' ? ' open' : '') . '>'
        . '<summary>My saved notes <span class="form-note">(private · saved automatically)</span></summary>'
        . '<form class="saved-notes-form" data-autosave="notes" onsubmit="return false">'
        . '<label for="saved-notes">Jot down what you agree in person; it is kept between sessions and only you can see it.</label>'
        . '<textarea id="saved-notes" name="notes" rows="6">' . htmlspecialchars($notes, ENT_QUOTES, 'UTF-8') . '</textarea>'
        . '<p class="autosave-status" data-autosave-status role="status" aria-live="polite"></p>'
        . '<button type="button" data-insert-notes="' . htmlspecialchars($targetTextareaId, ENT_QUOTES, 'UTF-8') . '">Insert notes into report</button>'
        . '</form></details>';
}
