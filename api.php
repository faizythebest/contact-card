<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php'; 
requireApiLogin();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function respond(array $payload, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function decodeJson(string $json, array $fallback = []): array
{
    $value = json_decode($json, true);
    return is_array($value) ? $value : $fallback;
}

function loadState(PDO $pdo): ?array
{
    $settings = $pdo->query('SELECT * FROM app_settings WHERE id = 1')->fetch();
    if (!$settings) {
        return null;
    }

    $companies = [];
    foreach ($pdo->query('SELECT data_json FROM companies ORDER BY sort_order, id') as $row) {
        $companies[] = decodeJson($row['data_json']);
    }

    $people = [];
    foreach ($pdo->query('SELECT data_json FROM people ORDER BY sort_order, id') as $row) {
        $people[] = decodeJson($row['data_json']);
    }

    $memberStatement = $pdo->prepare(
        'SELECT record_mode, record_id FROM list_members WHERE list_id = ? ORDER BY sort_order'
    );
    $lists = [];
    foreach ($pdo->query('SELECT id, name FROM contact_lists ORDER BY sort_order, id') as $row) {
        $memberStatement->execute([$row['id']]);
        $members = array_map(
            static fn(array $member): array => [
                'mode' => $member['record_mode'],
                'id' => $member['record_id'],
            ],
            $memberStatement->fetchAll()
        );
        $lists[] = ['id' => $row['id'], 'name' => $row['name'], 'members' => $members];
    }

    return [
        'mode' => $settings['mode'],
        'tab' => $settings['active_tab'],
        'selectedId' => $settings['selected_id'],
        'activeListId' => $settings['active_list_id'],
        'nextCommercialSeq' => (int) $settings['next_commercial_seq'],
        'sender' => decodeJson($settings['sender_json'], [
            'name' => '', 'street' => '', 'cityStateZip' => '', 'phone' => '',
        ]),
        'lists' => $lists,
        'companies' => $companies,
        'people' => $people,
    ];
}

function saveState(PDO $pdo, array $state): void
{
    if (!isset($state['companies'], $state['people'])
        || !is_array($state['companies'])
        || !is_array($state['people'])) {
        throw new InvalidArgumentException('The state must include companies and people arrays.');
    }

    $lists = isset($state['lists']) && is_array($state['lists']) ? $state['lists'] : [];
    $sender = isset($state['sender']) && is_array($state['sender']) ? $state['sender'] : [];

    $pdo->beginTransaction();
    try {
        $pdo->exec('DELETE FROM list_members');
        $pdo->exec('DELETE FROM contact_lists');
        $pdo->exec('DELETE FROM companies');
        $pdo->exec('DELETE FROM people');

        $insertCompany = $pdo->prepare('INSERT INTO companies (id, sort_order, data_json) VALUES (?, ?, ?)');
        foreach ($state['companies'] as $index => $record) {
            if (!is_array($record) || empty($record['id'])) {
                continue;
            }
            $insertCompany->execute([
                (string) $record['id'],
                $index,
                json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ]);
        }

        $insertPerson = $pdo->prepare('INSERT INTO people (id, sort_order, data_json) VALUES (?, ?, ?)');
        foreach ($state['people'] as $index => $record) {
            if (!is_array($record) || empty($record['id'])) {
                continue;
            }
            $insertPerson->execute([
                (string) $record['id'],
                $index,
                json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ]);
        }

        $insertList = $pdo->prepare('INSERT INTO contact_lists (id, name, sort_order) VALUES (?, ?, ?)');
        $insertMember = $pdo->prepare(
            'INSERT INTO list_members (list_id, sort_order, record_mode, record_id) VALUES (?, ?, ?, ?)'
        );
        foreach ($lists as $listIndex => $list) {
            if (!is_array($list) || empty($list['id'])) {
                continue;
            }
            $listId = (string) $list['id'];
            $insertList->execute([$listId, (string) ($list['name'] ?? 'Untitled List'), $listIndex]);
            $members = isset($list['members']) && is_array($list['members']) ? $list['members'] : [];
            foreach ($members as $memberIndex => $member) {
                if (!is_array($member) || empty($member['id'])) {
                    continue;
                }
                $insertMember->execute([
                    $listId,
                    $memberIndex,
                    (string) ($member['mode'] ?? 'people'),
                    (string) $member['id'],
                ]);
            }
        }

        $saveSettings = $pdo->prepare(
            'INSERT INTO app_settings
                (id, mode, active_tab, selected_id, active_list_id, next_commercial_seq, sender_json)
             VALUES (1, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                mode = VALUES(mode), active_tab = VALUES(active_tab),
                selected_id = VALUES(selected_id), active_list_id = VALUES(active_list_id),
                next_commercial_seq = VALUES(next_commercial_seq), sender_json = VALUES(sender_json)'
        );
        $saveSettings->execute([
            (string) ($state['mode'] ?? 'commercial'),
            (string) ($state['tab'] ?? 'profile'),
            isset($state['selectedId']) ? (string) $state['selectedId'] : null,
            isset($state['activeListId']) ? (string) $state['activeListId'] : null,
            max(1, (int) ($state['nextCommercialSeq'] ?? 1001)),
            json_encode($sender, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ]);

        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function patchState(PDO $pdo, array $patch): void
{
    $companies = is_array($patch['companies'] ?? null) ? $patch['companies'] : [];
    $people = is_array($patch['people'] ?? null) ? $patch['people'] : [];
    $lists = is_array($patch['lists'] ?? null) ? $patch['lists'] : [];
    $meta = is_array($patch['meta'] ?? null) ? $patch['meta'] : [];

    $pdo->beginTransaction();
    try {
        $upsertCompany = $pdo->prepare(
            'INSERT INTO companies (id, sort_order, data_json) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE sort_order = VALUES(sort_order), data_json = VALUES(data_json)'
        );
        foreach (($companies['upsert'] ?? []) as $item) {
            $record = is_array($item['record'] ?? null) ? $item['record'] : [];
            if (empty($record['id'])) continue;
            $upsertCompany->execute([
                (string) $record['id'],
                max(0, (int) ($item['sortOrder'] ?? 0)),
                json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ]);
        }
        $deleteCompany = $pdo->prepare('DELETE FROM companies WHERE id = ?');
        foreach (($companies['remove'] ?? []) as $id) $deleteCompany->execute([(string) $id]);

        $upsertPerson = $pdo->prepare(
            'INSERT INTO people (id, sort_order, data_json) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE sort_order = VALUES(sort_order), data_json = VALUES(data_json)'
        );
        foreach (($people['upsert'] ?? []) as $item) {
            $record = is_array($item['record'] ?? null) ? $item['record'] : [];
            if (empty($record['id'])) continue;
            $upsertPerson->execute([
                (string) $record['id'],
                max(0, (int) ($item['sortOrder'] ?? 0)),
                json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ]);
        }
        $deletePerson = $pdo->prepare('DELETE FROM people WHERE id = ?');
        foreach (($people['remove'] ?? []) as $id) $deletePerson->execute([(string) $id]);

        $pdo->exec('DELETE FROM list_members');
        $pdo->exec('DELETE FROM contact_lists');
        $insertList = $pdo->prepare('INSERT INTO contact_lists (id, name, sort_order) VALUES (?, ?, ?)');
        $insertMember = $pdo->prepare(
            'INSERT INTO list_members (list_id, sort_order, record_mode, record_id) VALUES (?, ?, ?, ?)'
        );
        foreach ($lists as $listIndex => $list) {
            if (!is_array($list) || empty($list['id'])) continue;
            $listId = (string) $list['id'];
            $insertList->execute([$listId, (string) ($list['name'] ?? 'Untitled List'), $listIndex]);
            foreach (($list['members'] ?? []) as $memberIndex => $member) {
                if (!is_array($member) || empty($member['id'])) continue;
                $insertMember->execute([
                    $listId, $memberIndex, (string) ($member['mode'] ?? 'people'), (string) $member['id'],
                ]);
            }
        }

        $saveSettings = $pdo->prepare(
            'INSERT INTO app_settings
                (id, mode, active_tab, selected_id, active_list_id, next_commercial_seq, sender_json)
             VALUES (1, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                mode = VALUES(mode), active_tab = VALUES(active_tab),
                selected_id = VALUES(selected_id), active_list_id = VALUES(active_list_id),
                next_commercial_seq = VALUES(next_commercial_seq), sender_json = VALUES(sender_json)'
        );
        $saveSettings->execute([
            (string) ($meta['mode'] ?? 'commercial'),
            (string) ($meta['tab'] ?? 'profile'),
            isset($meta['selectedId']) ? (string) $meta['selectedId'] : null,
            isset($meta['activeListId']) ? (string) $meta['activeListId'] : null,
            max(1, (int) ($meta['nextCommercialSeq'] ?? 1001)),
            json_encode(is_array($meta['sender'] ?? null) ? $meta['sender'] : [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ]);

        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

function requireAdminApi(): void
{
    if (!isCurrentUserAdmin()) {
        respond(['ok' => false, 'error' => 'Administrator access is required.'], 403);
    }
}

function requestJson(): array
{
    $payload = json_decode(file_get_contents('php://input') ?: '', true);
    if (!is_array($payload)) {
        throw new InvalidArgumentException('A valid JSON request body is required.');
    }
    return $payload;
}

function listEmployees(PDO $pdo): array
{
    $rows = $pdo->query(
        'SELECT id, email, active, is_admin, created_at, updated_at FROM employees ORDER BY email'
    )->fetchAll();

    return array_map(static fn(array $row): array => [
        'id' => $row['id'],
        'email' => $row['email'],
        'active' => (int) $row['active'] === 1,
        'isAdmin' => (int) $row['is_admin'] === 1,
        'createdAt' => $row['created_at'],
        'updatedAt' => $row['updated_at'],
    ], $rows);
}

function generateTemporaryPassword(): string
{
    return 'Temp-' . bin2hex(random_bytes(6));
}

try {
    $pdo = db();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $action = (string) ($_GET['action'] ?? 'state');

    if ($action === 'session' && $method === 'GET') {
        respond(['ok' => true, 'user' => currentSessionDetails()]);
    }

    if ($action === 'employees') {
        requireAdminApi();

        if ($method === 'GET') {
            respond(['ok' => true, 'employees' => listEmployees($pdo)]);
        }

        if ($method === 'POST') {
            $payload = requestJson();
            $operation = (string) ($payload['operation'] ?? '');

            if ($operation === 'create') {
                $email = strtolower(trim((string) ($payload['email'] ?? '')));
                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    throw new InvalidArgumentException('Enter a valid employee email address.');
                }
                $exists = $pdo->prepare('SELECT COUNT(*) FROM employees WHERE email = ?');
                $exists->execute([$email]);
                if ((int) $exists->fetchColumn() > 0) {
                    respond(['ok' => false, 'error' => 'That email is already in the employee list.'], 409);
                }

                $password = generateTemporaryPassword();
                $insert = $pdo->prepare(
                    'INSERT INTO employees (id, email, password_hash, active, is_admin) VALUES (?, ?, ?, 1, 0)'
                );
                $insert->execute([bin2hex(random_bytes(16)), $email, password_hash($password, PASSWORD_DEFAULT)]);
                respond([
                    'ok' => true,
                    'email' => $email,
                    'temporaryPassword' => $password,
                    'employees' => listEmployees($pdo),
                ], 201);
            }

            if ($operation === 'setActive') {
                $id = trim((string) ($payload['id'] ?? ''));
                $active = !empty($payload['active']) ? 1 : 0;
                $update = $pdo->prepare('UPDATE employees SET active = ? WHERE id = ?');
                $update->execute([$active, $id]);
                if ($update->rowCount() === 0) {
                    respond(['ok' => false, 'error' => 'Employee was not found or already had that status.'], 404);
                }
                respond(['ok' => true, 'employees' => listEmployees($pdo)]);
            }

            if ($operation === 'resetPassword') {
                $id = trim((string) ($payload['id'] ?? ''));
                $password = generateTemporaryPassword();
                $update = $pdo->prepare('UPDATE employees SET password_hash = ? WHERE id = ?');
                $update->execute([password_hash($password, PASSWORD_DEFAULT), $id]);
                if ($update->rowCount() === 0) {
                    respond(['ok' => false, 'error' => 'Employee was not found.'], 404);
                }
                $emailQuery = $pdo->prepare('SELECT email FROM employees WHERE id = ?');
                $emailQuery->execute([$id]);
                respond([
                    'ok' => true,
                    'email' => (string) $emailQuery->fetchColumn(),
                    'temporaryPassword' => $password,
                    'employees' => listEmployees($pdo),
                ]);
            }

            throw new InvalidArgumentException('Unsupported employee operation.');
        }

        respond(['ok' => false, 'error' => 'Method not allowed.'], 405);
    }

    if ($action === 'patch' && $method === 'POST') {
        patchState($pdo, requestJson());
        respond(['ok' => true, 'savedAt' => date(DATE_ATOM)]);
    }

    if ($method === 'GET') {
        $state = loadState($pdo);
        respond(['ok' => true, 'hasData' => $state !== null, 'state' => $state]);
    }

    if ($method === 'PUT' || $method === 'POST') {
        $payload = requestJson();
        saveState($pdo, $payload);
        respond(['ok' => true, 'savedAt' => date(DATE_ATOM)]);
    }

    if ($method === 'PATCH') {
        patchState($pdo, requestJson());
        respond(['ok' => true, 'savedAt' => date(DATE_ATOM)]);
    }

    respond(['ok' => false, 'error' => 'Method not allowed.'], 405);
} catch (InvalidArgumentException $error) {
    respond(['ok' => false, 'error' => $error->getMessage()], 422);
} catch (Throwable $error) {
    error_log($error->__toString());
    respond([
        'ok' => false,
        'error' => 'Database connection or query failed. Check the MySQL credentials and server status.',
        'detail' => $error->getMessage(),
    ], 500);
}

