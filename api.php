<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function respond(int $status, array $payload): void {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function readJsonBody(): array {
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        respond(400, ['ok' => false, 'error' => 'Invalid JSON body']);
    }
    return $data;
}

function validDate(string $d): bool {
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1;
}

function getPdo(): PDO {
    $cfg = require __DIR__ . '/config.php';
    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=%s',
        $cfg['host'],
        $cfg['port'],
        $cfg['dbname'],
        $cfg['charset']
    );
    return new PDO($dsn, $cfg['user'], $cfg['pass'], [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
}

try {
    $pdo = getPdo();
} catch (Throwable $e) {
    respond(500, ['ok' => false, 'error' => 'เชื่อมต่อ MySQL ไม่สำเร็จ: ' . $e->getMessage()]);
}

$action = $_GET['action'] ?? '';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

try {
    switch ($action) {
        case 'days': {
            $stmt = $pdo->query(
                'SELECT appt_date, file_name, uploaded_at, total_count, removed_code, removed_name, both_count, left_count, hosps_json
                 FROM opd_days
                 ORDER BY appt_date DESC'
            );
            $days = [];
            foreach ($stmt->fetchAll() as $r) {
                $hosps = json_decode((string)$r['hosps_json'], true);
                $days[] = [
                    'date'        => (string)$r['appt_date'],
                    'fileName'    => (string)$r['file_name'],
                    'uploadedAt'  => str_replace(' ', 'T', (string)$r['uploaded_at']) . 'Z',
                    'total'       => (int)$r['total_count'],
                    'removedCode' => (int)$r['removed_code'],
                    'removedName' => (int)$r['removed_name'],
                    'both'        => (int)$r['both_count'],
                    'left'        => (int)$r['left_count'],
                    'hosps'       => is_array($hosps) ? $hosps : [],
                ];
            }
            respond(200, ['ok' => true, 'days' => $days]);
        }

        case 'rows': {
            $date = (string)($_GET['date'] ?? '');
            $from = (string)($_GET['from'] ?? '');
            $to   = (string)($_GET['to'] ?? '');

            if ($date !== '') {
                if (!validDate($date)) {
                    respond(400, ['ok' => false, 'error' => 'รูปแบบวันที่ไม่ถูกต้อง']);
                }
                $stmt = $pdo->prepare(
                    'SELECT appt_date, hosp, clinic_name, bucket, appt_count, clinic_code
                     FROM opd_rows
                     WHERE appt_date = ?'
                );
                $stmt->execute([$date]);
            } elseif ($from !== '' && $to !== '') {
                if (!validDate($from) || !validDate($to)) {
                    respond(400, ['ok' => false, 'error' => 'รูปแบบช่วงวันที่ไม่ถูกต้อง']);
                }
                if ($from > $to) {
                    [$from, $to] = [$to, $from];
                }
                $stmt = $pdo->prepare(
                    'SELECT appt_date, hosp, clinic_name, bucket, appt_count, clinic_code
                     FROM opd_rows
                     WHERE appt_date BETWEEN ? AND ?'
                );
                $stmt->execute([$from, $to]);
            } else {
                respond(400, ['ok' => false, 'error' => 'กรุณาระบุ date หรือ from/to']);
            }

            $grouped = [];
            foreach ($stmt->fetchAll() as $r) {
                $d = (string)$r['appt_date'];
                $h = (string)$r['hosp'];
                $key = $d . "\x01" . $h;
                if (!isset($grouped[$key])) {
                    $grouped[$key] = ['date' => $d, 'hosp' => $h, 'rows' => []];
                }
                $b = (string)$r['bucket'];
                $bVal = ($b === 'นัดเป็นเวลา') ? $b : (is_numeric($b) ? (float)$b + 0 : $b);
                $grouped[$key]['rows'][] = [
                    (string)$r['clinic_name'],
                    $bVal,
                    (int)$r['appt_count'],
                    (string)$r['clinic_code'],
                ];
            }
            respond(200, ['ok' => true, 'docs' => array_values($grouped)]);
        }

        case 'save_day': {
            if ($method !== 'POST') {
                respond(405, ['ok' => false, 'error' => 'Method not allowed']);
            }
            $body = readJsonBody();
            $date = (string)($body['date'] ?? '');
            if (!validDate($date)) {
                respond(400, ['ok' => false, 'error' => 'วันที่ไม่ถูกต้อง']);
            }

            $fileName    = (string)($body['fileName'] ?? '');
            $total       = (int)($body['total'] ?? 0);
            $removedCode = (int)($body['removedCode'] ?? 0);
            $removedName = (int)($body['removedName'] ?? 0);
            $both        = (int)($body['both'] ?? 0);
            $left        = (int)($body['left'] ?? 0);
            $byHosp      = is_array($body['byHosp'] ?? null) ? $body['byHosp'] : [];
            $hosps       = array_keys($byHosp);
            $uploadedAt  = gmdate('Y-m-d H:i:s');

            $pdo->beginTransaction();
            try {
                // อัปเดตหรือเพิ่มสรุปรายวัน
                $upDay = $pdo->prepare(
                    'INSERT INTO opd_days (appt_date, file_name, uploaded_at, total_count, removed_code, removed_name, both_count, left_count, hosps_json)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE
                       file_name    = VALUES(file_name),
                       uploaded_at  = VALUES(uploaded_at),
                       total_count  = VALUES(total_count),
                       removed_code = VALUES(removed_code),
                       removed_name = VALUES(removed_name),
                       both_count   = VALUES(both_count),
                       left_count   = VALUES(left_count),
                       hosps_json   = VALUES(hosps_json)'
                );
                $upDay->execute([
                    $date,
                    $fileName,
                    $uploadedAt,
                    $total,
                    $removedCode,
                    $removedName,
                    $both,
                    $left,
                    json_encode($hosps, JSON_UNESCAPED_UNICODE),
                ]);

                // ลบข้อมูลรายแถวเดิมของวันนั้นก่อนแล้วแทรกใหม่แบบ batch
                $delRows = $pdo->prepare('DELETE FROM opd_rows WHERE appt_date = ?');
                $delRows->execute([$date]);

                $flatRows = [];
                foreach ($byHosp as $hosp => $tuples) {
                    if (!is_array($tuples)) {
                        continue;
                    }
                    $hospStr = (string)$hosp;
                    foreach ($tuples as $t) {
                        if (!is_array($t) || count($t) < 3) {
                            continue;
                        }
                        $flatRows[] = [
                            $date,
                            $hospStr,
                            mb_substr((string)$t[0], 0, 255),
                            mb_substr((string)($t[3] ?? ''), 0, 64),
                            mb_substr((string)$t[1], 0, 32),
                            (int)$t[2],
                        ];
                    }
                }

                $chunkSize = 500;
                $totalFlat = count($flatRows);
                for ($i = 0; $i < $totalFlat; $i += $chunkSize) {
                    $chunk = array_slice($flatRows, $i, $chunkSize);
                    $placeholders = implode(',', array_fill(0, count($chunk), '(?,?,?,?,?,?)'));
                    $params = [];
                    foreach ($chunk as $row) {
                        array_push($params, $row[0], $row[1], $row[2], $row[3], $row[4], $row[5]);
                    }
                    $ins = $pdo->prepare(
                        "INSERT INTO opd_rows (appt_date, hosp, clinic_name, clinic_code, bucket, appt_count) VALUES $placeholders"
                    );
                    $ins->execute($params);
                }

                $pdo->commit();
                respond(200, [
                    'ok'         => true,
                    'date'       => $date,
                    'uploadedAt' => str_replace(' ', 'T', $uploadedAt) . 'Z',
                    'inserted'   => $totalFlat,
                ]);
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
        }

        case 'delete_day': {
            if ($method !== 'POST') {
                respond(405, ['ok' => false, 'error' => 'Method not allowed']);
            }
            $body = readJsonBody();
            $date = (string)($body['date'] ?? '');
            if (!validDate($date)) {
                respond(400, ['ok' => false, 'error' => 'วันที่ไม่ถูกต้อง']);
            }
            $pdo->beginTransaction();
            try {
                $pdo->prepare('DELETE FROM opd_rows WHERE appt_date = ?')->execute([$date]);
                $pdo->prepare('DELETE FROM opd_days WHERE appt_date = ?')->execute([$date]);
                $pdo->commit();
                respond(200, ['ok' => true, 'date' => $date]);
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
        }

        case 'get_rules': {
            $stmt = $pdo->prepare('SELECT rules_json, updated_at FROM opd_rules WHERE rule_key = ?');
            $stmt->execute(['default']);
            $row = $stmt->fetch();
            if (!$row) {
                respond(200, ['ok' => true, 'rules' => ['items' => [], 'keywords' => []], 'updatedAt' => null]);
            }
            $rules = json_decode((string)$row['rules_json'], true);
            if (!is_array($rules)) {
                $rules = ['items' => [], 'keywords' => []];
            }
            respond(200, [
                'ok'        => true,
                'rules'     => [
                    'items'    => is_array($rules['items'] ?? null) ? $rules['items'] : [],
                    'keywords' => is_array($rules['keywords'] ?? null) ? $rules['keywords'] : [],
                ],
                'updatedAt' => str_replace(' ', 'T', (string)$row['updated_at']) . 'Z',
            ]);
        }

        case 'save_rules': {
            if ($method !== 'POST') {
                respond(405, ['ok' => false, 'error' => 'Method not allowed']);
            }
            $body = readJsonBody();
            $rules = $body['rules'] ?? null;
            if (!is_array($rules)) {
                respond(400, ['ok' => false, 'error' => 'ข้อมูลเงื่อนไขไม่ถูกต้อง']);
            }
            $clean = [
                'items'    => is_array($rules['items'] ?? null) ? array_values($rules['items']) : [],
                'keywords' => is_array($rules['keywords'] ?? null) ? array_values($rules['keywords']) : [],
            ];
            $updatedAt = gmdate('Y-m-d H:i:s');
            $stmt = $pdo->prepare(
                'INSERT INTO opd_rules (rule_key, rules_json, updated_at)
                 VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE
                   rules_json = VALUES(rules_json),
                   updated_at = VALUES(updated_at)'
            );
            $stmt->execute([
                'default',
                json_encode($clean, JSON_UNESCAPED_UNICODE),
                $updatedAt,
            ]);
            respond(200, [
                'ok'        => true,
                'rules'     => $clean,
                'updatedAt' => str_replace(' ', 'T', $updatedAt) . 'Z',
            ]);
        }

        default:
            respond(404, ['ok' => false, 'error' => 'Unknown action']);
    }
} catch (Throwable $e) {
    respond(500, ['ok' => false, 'error' => $e->getMessage()]);
}
