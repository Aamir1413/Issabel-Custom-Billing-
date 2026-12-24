<?php
header('Content-Type: application/json; charset=utf-8');

// 1. API Key Check
$API_KEY   = 'aamir_demo_123'; // apni actual key rakho
$clientKey = $_SERVER['HTTP_X_API_KEY'] ?? '';

if (!hash_equals($API_KEY, $clientKey)) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Unauthorized']);
    exit;
}

// 2. Database Connection
$db_host = '127.0.0.1';
$db_name = 'asteriskcdrdb';
$db_user = 'root';
$db_pass = 'moon123'; // live/local password daalo

try {
    $pdo = new PDO(
        "mysql:host=$db_host;dbname=$db_name;charset=utf8mb4",
        $db_user,
        $db_pass,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'DB Connection Failed: ' . $e->getMessage()]);
    exit;
}

// 3. Query Parameters
$action     = $_GET['action'] ?? 'summary'; // summary | cdr
$rawTrunks  = trim($_GET['trunk'] ?? '');
$directionF = strtolower(trim($_GET['direction'] ?? '')); // '' | inbound | outbound
$from       = $_GET['from'] ?? date('Y-m-01 00:00:00');
$to         = $_GET['to'] ?? date('Y-m-d 23:59:59');
$rateIn     = (float)($_GET['rate_in'] ?? 1.0);
$rateOut    = (float)($_GET['rate_out'] ?? 1.5);
$rounding   = ($_GET['rounding'] ?? 'ceil') === 'exact' ? 'exact' : 'ceil';
$limit      = max(1, min(1000, (int)($_GET['limit'] ?? 200)));
$offset     = max(0, (int)($_GET['offset'] ?? 0));

// Multiple trunks parse (e.g. trunk_demo,IAX2/to82)
$trunks = $rawTrunks === ''
    ? []
    : array_values(array_unique(array_filter(array_map('trim', explode(',', $rawTrunks)))));

// Overlap bachane ke liye lambe trunk names pehle match karo
$matchTrunks = $trunks;
usort($matchTrunks, function ($a, $b) {
    return strlen($b) <=> strlen($a);
});

// 4. SQL Build
$where  = ["disposition = 'ANSWERED'", "calldate BETWEEN :from_dt AND :to_dt"];
$params = [':from_dt' => $from, ':to_dt' => $to];

if (!empty($trunks)) {
    $likes = [];
    foreach ($trunks as $i => $t) {
        $k1 = ":tc{$i}";
        $k2 = ":td{$i}";
        $likes[] = "(channel LIKE {$k1} OR dstchannel LIKE {$k2})";
        $params[$k1] = '%' . $t . '%';
        $params[$k2] = '%' . $t . '%';
    }
    $where[] = '(' . implode(' OR ', $likes) . ')';
}

$sql = "SELECT calldate, src, dst, channel, dstchannel, billsec, uniqueid
        FROM cdr
        WHERE " . implode(' AND ', $where) . "
        ORDER BY calldate DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Helper: empty bucket
$makeBucket = function () {
    return ['calls' => 0, 'seconds' => 0, 'minutes' => 0.0, 'amount' => 0.0];
};

$byTrunk = [];
foreach ($trunks as $t) {
    $byTrunk[$t] = [
        'inbound'  => $makeBucket(),
        'outbound' => $makeBucket(),
        'total'    => ['calls' => 0, 'minutes' => 0.0, 'amount' => 0.0],
    ];
}

$cdrList = [];

foreach ($rows as $row) {
    $sec = (int)$row['billsec'];
    if ($sec <= 0) continue;

    $ch  = (string)$row['channel'];
    $dst = (string)$row['dstchannel'];

    $matchedTrunk = null;
    $dir = null;

    if (!empty($matchTrunks)) {
        foreach ($matchTrunks as $t) {
            if ($dst !== '' && stripos($dst, $t) !== false) {
                $matchedTrunk = $t;
                $dir = 'outbound';
                break;
            }
            if ($ch !== '' && stripos($ch, $t) !== false) {
                $matchedTrunk = $t;
                $dir = 'inbound';
                break;
            }
        }
        if ($matchedTrunk === null) continue;
    } else {
        // All trunks mode: channel/dstchannel se trunk prefix nikaalo
        if (preg_match('/^(SIP|PJSIP|IAX2)\/([A-Za-z0-9_-]+)/i', $dst, $m) && !preg_match('/^\d+$/', $m[2])) {
            $matchedTrunk = $m[2];
            $dir = 'outbound';
        } elseif (preg_match('/^(SIP|PJSIP|IAX2)\/([A-Za-z0-9_-]+)/i', $ch, $m) && !preg_match('/^\d+$/', $m[2])) {
            $matchedTrunk = $m[2];
            $dir = 'inbound';
        } else {
            $matchedTrunk = 'unknown';
            $dir = 'inbound';
        }
    }

    if ($directionF !== '' && $directionF !== $dir) {
        continue;
    }

    if (!isset($byTrunk[$matchedTrunk])) {
        $byTrunk[$matchedTrunk] = [
            'inbound'  => $makeBucket(),
            'outbound' => $makeBucket(),
            'total'    => ['calls' => 0, 'minutes' => 0.0, 'amount' => 0.0],
        ];
    }

    $mins = $rounding === 'exact' ? round($sec / 60, 2) : (float)ceil($sec / 60);

    $byTrunk[$matchedTrunk][$dir]['calls']++;
    $byTrunk[$matchedTrunk][$dir]['seconds'] += $sec;
    $byTrunk[$matchedTrunk][$dir]['minutes'] += $mins;

    $cdrList[] = [
        'calldate'       => $row['calldate'],
        'matched_trunk'  => $matchedTrunk,
        'direction'      => $dir,
        'src'            => $row['src'],
        'dst'            => $row['dst'],
        'billsec'        => $sec,
        'billed_minutes' => $mins,
        'uniqueid'       => $row['uniqueid'],
    ];
}

// 5. Trunk Subtotals & Grand Total
$grandCalls   = 0;
$grandMinutes = 0.0;
$grandAmount  = 0.0;

foreach ($byTrunk as $t => &$data) {
    $data['inbound']['minutes']  = round($data['inbound']['minutes'], 2);
    $data['outbound']['minutes'] = round($data['outbound']['minutes'], 2);

    $data['inbound']['amount']  = round($data['inbound']['minutes'] * $rateIn, 2);
    $data['outbound']['amount'] = round($data['outbound']['minutes'] * $rateOut, 2);

    $tCalls   = $data['inbound']['calls'] + $data['outbound']['calls'];
    $tMinutes = round($data['inbound']['minutes'] + $data['outbound']['minutes'], 2);
    $tAmount  = round($data['inbound']['amount'] + $data['outbound']['amount'], 2);

    $data['total'] = [
        'calls'   => $tCalls,
        'minutes' => $tMinutes,
        'amount'  => $tAmount,
    ];

    $grandCalls   += $tCalls;
    $grandMinutes += $tMinutes;
    $grandAmount  += $tAmount;
}
unset($data);

// 6. Response
if ($action === 'cdr') {
    $totalRows = count($cdrList);
    $pagedRows = array_slice($cdrList, $offset, $limit);
    echo json_encode([
        'ok'         => true,
        'trunks'     => $trunks ?: ['ALL'],
        'total_rows' => $totalRows,
        'limit'      => $limit,
        'offset'     => $offset,
        'data'       => $pagedRows,
    ]);
    exit;
}

echo json_encode([
    'ok'       => true,
    'trunks'   => $trunks ?: ['ALL'],
    'period'   => ['from' => $from, 'to' => $to],
    'rounding' => $rounding,
    'rates'    => ['inbound_per_min' => $rateIn, 'outbound_per_min' => $rateOut],
    'by_trunk' => $byTrunk,
    'grand_total' => [
        'calls'   => $grandCalls,
        'minutes' => round($grandMinutes, 2),
        'amount'  => round($grandAmount, 2),
    ],
]);

