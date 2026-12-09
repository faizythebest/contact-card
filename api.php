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

try {
    $pdo = db();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($method === 'GET') {
        $state = loadState($pdo);
        respond(['ok' => true, 'hasData' => $state !== null, 'state' => $state]);
    }

    if ($method === 'PUT' || $method === 'POST') {
        $payload = json_decode(file_get_contents('php://input') ?: '', true);
        if (!is_array($payload)) {
            respond(['ok' => false, 'error' => 'A valid JSON request body is required.'], 400);
        }
        saveState($pdo, $payload);
        respond(['ok' => true, 'savedAt' => date(DATE_ATOM)]);
    }

    respond(['ok' => false, 'error' => 'Method not allowed.'], 405);
} catch (InvalidArgumentException $error) {
    respond(['ok' => false, 'error' => $error->getMessage()], 422);
} catch (Throwable $error) {
    error_log($error->__toString());
    respond([
        'ok' => false,
        'error' => 'Database connection or query failed. Make sure MySQL is running in XAMPP.',
        'detail' => $error->getMessage(),
    ], 500);
}

