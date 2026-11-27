<?php
declare(strict_types=1);

require __DIR__ . '/config.php';

const MAX_RECORDS = 500;
const MAX_DATE_RANGE_DAYS = 366;
const MAX_REQUEST_BYTES = 16384;

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$path = is_string($path) ? $path : '/';
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

try {
    if ($method === 'GET' && ($path === '/' || $path === '/dashboard')) {
        $today = date('Y-m-d');
        require __DIR__ . '/templates/dashboard.php';
        exit;
    }

    if ($method === 'GET' && $path === '/healthz') {
        json_response(['status' => 'ok']);
    }

    if ($method === 'POST' && $path === '/api/attendance') {
        create_attendance();
    }

    if ($method === 'GET' && $path === '/api/attendance') {
        list_attendance();
    }

    if ($method === 'POST' && $path === '/api/attendance/dashboard') {
        attendance_dashboard();
    }

    if ($method === 'GET' && $path === '/api/attendance/records') {
        query_attendance();
    }

    if ($method === 'GET' && preg_match('#^/api/attendance/export/([^/]+)$#', $path, $matches)) {
        export_attendance($matches[1]);
    }

    json_response(['error' => 'Not found.'], 404);
} catch (InvalidArgumentException $error) {
    json_response(['error' => $error->getMessage()], 400);
} catch (Throwable $error) {
    error_log((string) $error);
    json_response(['error' => 'The request could not be completed.'], 500);
}

function json_response(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function read_json_object(): array
{
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    if (stripos($contentType, 'application/json') !== 0) {
        throw new InvalidArgumentException('A JSON object is required.');
    }

    $body = file_get_contents('php://input', false, null, 0, MAX_REQUEST_BYTES + 1);
    if (!is_string($body) || strlen($body) > MAX_REQUEST_BYTES) {
        http_response_code(413);
        json_response(['error' => 'Request body is too large.'], 413);
    }

    try {
        $payload = json_decode($body, false, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $error) {
        throw new InvalidArgumentException('A valid JSON object is required.');
    }
    if (!is_object($payload)) {
        throw new InvalidArgumentException('A JSON object is required.');
    }

    return (array) $payload;
}

function create_attendance(): never
{
    $payload = read_json_object();
    $values = [];
    foreach (['uid', 'staff_name', 'device_id', 'action'] as $field) {
        $value = $payload[$field] ?? null;
        if (!is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException("$field must be a non-empty string.");
        }
        $values[$field] = trim($value);
    }

    foreach (['uid' => 32, 'staff_name' => 40, 'device_id' => 80] as $field => $limit) {
        if (character_length($values[$field]) > $limit) {
            throw new InvalidArgumentException("$field must be at most $limit characters.");
        }
    }

    $values['action'] = strtoupper($values['action']);
    if (!in_array($values['action'], ['IN', 'OUT'], true)) {
        throw new InvalidArgumentException('action must be IN or OUT.');
    }

    $timestamp = $payload['timestamp'] ?? null;
    if ($timestamp !== null && !is_string($timestamp)) {
        throw new InvalidArgumentException('timestamp must be an ISO 8601 string.');
    }
    $recordedAt = parse_timestamp($timestamp);

    $connection = attendance_database();
    $statement = $connection->prepare(
        'INSERT INTO attendance (uid, staff_name, device_id, action, `timestamp`)
         VALUES (:uid, :staff_name, :device_id, :action, :timestamp)'
    );
    $statement->execute([
        'uid' => $values['uid'],
        'staff_name' => $values['staff_name'],
        'device_id' => $values['device_id'],
        'action' => $values['action'],
        'timestamp' => $recordedAt->format('Y-m-d H:i:s.u'),
    ]);

    json_response([
        'id' => (int) $connection->lastInsertId(),
        'uid' => $values['uid'],
        'action' => $values['action'],
        'timestamp' => format_timestamp($recordedAt),
    ], 201);
}

function list_attendance(): never
{
    $statement = attendance_database()->query(
        'SELECT id, uid, staff_name, device_id, action, `timestamp`
         FROM attendance ORDER BY `timestamp` DESC, id DESC LIMIT ' . MAX_RECORDS
    );
    $records = array_map('serialize_record', $statement->fetchAll());
    json_response(['records' => $records]);
}

function attendance_dashboard(): never
{
    $payload = read_json_object();
    $filters = parse_filters([
        'start_date' => $payload['p_start_date'] ?? null,
        'end_date' => $payload['p_end_date'] ?? null,
        'start_time' => $payload['p_start_time'] ?? null,
        'end_time' => $payload['p_end_time'] ?? null,
        'time_zone' => $payload['p_timezone'] ?? null,
        'action' => $payload['p_action'] ?? 'ALL',
        'search' => $payload['p_search'] ?? '',
    ], true);

    [$rangeStart, $rangeEnd] = utc_date_range(
        $filters['start_day'],
        $filters['end_day'],
        $filters['time_zone']
    );
    $connection = attendance_database();
    $statement = $connection->prepare(
        'SELECT id, uid, staff_name, device_id, action, `timestamp`
         FROM attendance
         WHERE `timestamp` >= :range_start AND `timestamp` < :range_end
         ORDER BY `timestamp`, id'
    );
    $statement->execute(['range_start' => $rangeStart, 'range_end' => $rangeEnd]);
    $scopedRows = filter_rows($statement->fetchAll(), $filters);

    $latestStatement = $connection->query(
        'SELECT latest_record.uid, latest_record.action
         FROM attendance AS latest_record
         WHERE NOT EXISTS (
           SELECT 1 FROM attendance AS newer_record
           WHERE newer_record.uid = latest_record.uid
             AND (newer_record.`timestamp` > latest_record.`timestamp`
               OR (newer_record.`timestamp` = latest_record.`timestamp` AND newer_record.id > latest_record.id))
         )'
    );
    $recentStatement = $connection->query(
        'SELECT id, uid, staff_name, device_id, action, `timestamp`
         FROM attendance ORDER BY `timestamp` DESC, id DESC LIMIT ' . MAX_RECORDS
    );

    json_response(build_dashboard(
        $scopedRows,
        $latestStatement->fetchAll(),
        $recentStatement->fetchAll(),
        $filters['start_day'],
        $filters['end_day'],
        $filters['time_zone']
    ));
}

function query_attendance(): never
{
    $filters = parse_filters($_GET);
    $rows = select_date_range_rows($filters);
    $records = array_map('serialize_record', filter_rows($rows, $filters));
    json_response(['records' => $records, 'total' => count($records)]);
}

function export_attendance(string $format): never
{
    if (!in_array($format, ['csv', 'xlsx', 'pdf'], true)) {
        json_response(['error' => 'Choose csv, xlsx, or pdf.'], 400);
    }

    $filters = parse_filters($_GET);
    $rows = select_date_range_rows($filters);
    $records = array_map('serialize_record', filter_rows($rows, $filters));
    $headers = ['ID', 'UID', 'Staff name', 'Device ID', 'Action', 'Timestamp'];
    $values = array_map(static fn(array $record): array => [
        $record['id'],
        $record['uid'],
        $record['staff_name'],
        $record['device_id'],
        $record['action'],
        $record['timestamp'],
    ], $records);
    $filename = sprintf(
        'attendance-%s-to-%s.%s',
        $filters['start_day']->format('Y-m-d'),
        $filters['end_day']->format('Y-m-d'),
        $format
    );

    if ($format === 'csv') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        echo "\xEF\xBB\xBF";
        $output = fopen('php://output', 'wb');
        fputcsv($output, $headers);
        foreach ($values as $row) {
            fputcsv($output, array_map('safe_spreadsheet_value', $row));
        }
        fclose($output);
        exit;
    }

    if ($format === 'xlsx') {
        if (!class_exists(ZipArchive::class)) {
            json_response(['error' => 'Excel export requires the PHP zip extension.'], 501);
        }
        $file = create_xlsx($headers, $values);
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . filesize($file));
        readfile($file);
        unlink($file);
        exit;
    }

    $document = create_pdf($headers, $values);
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($document));
    echo $document;
    exit;
}

function parse_timestamp(?string $value): DateTimeImmutable
{
    if ($value === null) {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
    if (strlen($value) > 40) {
        throw new InvalidArgumentException('timestamp must be at most 40 characters.');
    }
    if (!preg_match('/(?:Z|[+-]\d{2}:\d{2})$/i', trim($value))) {
        throw new InvalidArgumentException('timestamp must include a UTC offset.');
    }

    try {
        return (new DateTimeImmutable(trim($value)))->setTimezone(new DateTimeZone('UTC'));
    } catch (Throwable $error) {
        throw new InvalidArgumentException('timestamp must be a valid ISO 8601 timestamp.');
    }
}

function parse_date_value(mixed $value, string $field): DateTimeImmutable
{
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        throw new InvalidArgumentException("$field must use YYYY-MM-DD format.");
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
    $errors = DateTimeImmutable::getLastErrors();
    if ($date === false || ($errors !== false && ($errors['warning_count'] || $errors['error_count']))) {
        throw new InvalidArgumentException("$field must be a valid calendar date.");
    }
    return $date;
}

function parse_time_value(mixed $value, string $field, string $default): string
{
    if ($value === null) {
        return $default;
    }
    if (!is_string($value) || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $value)) {
        throw new InvalidArgumentException("$field must use HH:MM format.");
    }
    return $value;
}

function parse_filters(array $values, bool $required = false): array
{
    $today = date('Y-m-d');
    $startValue = $values['start_date'] ?? ($required ? null : $today);
    $endValue = $values['end_date'] ?? ($required ? null : $today);
    $startDay = parse_date_value($startValue, $required ? 'p_start_date' : 'start_date');
    $endDay = parse_date_value($endValue, $required ? 'p_end_date' : 'end_date');
    if ($endDay < $startDay) {
        throw new InvalidArgumentException(
            $required ? 'p_end_date must be on or after p_start_date.' : 'end_date must be on or after start_date.'
        );
    }
    if ((int) $startDay->diff($endDay)->format('%a') >= MAX_DATE_RANGE_DAYS) {
        throw new InvalidArgumentException('The date range cannot exceed 366 days.');
    }

    $zoneName = $values['time_zone'] ?? ($required ? null : 'UTC');
    $timeZoneField = $required ? 'p_timezone' : 'time_zone';
    if (!is_string($zoneName) || trim($zoneName) === '' || strlen($zoneName) > 80) {
        throw new InvalidArgumentException("$timeZoneField must be a valid time zone name.");
    }
    $zoneName = trim($zoneName);
    if ($zoneName !== 'UTC' && !in_array($zoneName, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
        throw new InvalidArgumentException("$timeZoneField must be a valid time zone name.");
    }
    $timeZone = new DateTimeZone($zoneName);

    $startTime = parse_time_value(
        $values['start_time'] ?? null,
        $required ? 'p_start_time' : 'start_time',
        '00:00'
    );
    $endTime = parse_time_value(
        $values['end_time'] ?? null,
        $required ? 'p_end_time' : 'end_time',
        '23:59'
    );
    if ($startTime > $endTime) {
        throw new InvalidArgumentException(
            $required ? 'p_start_time must be on or before p_end_time.' : 'start_time must be on or before end_time.'
        );
    }

    $action = $values['action'] ?? 'ALL';
    if (!is_string($action) || !in_array($action, ['ALL', 'IN', 'OUT'], true)) {
        throw new InvalidArgumentException(
            $required ? 'p_action must be ALL, IN, or OUT.' : 'action must be ALL, IN, or OUT.'
        );
    }
    $search = $values['search'] ?? '';
    if (!is_string($search) || character_length($search) > 100) {
        throw new InvalidArgumentException(
            $required ? 'p_search must be a string of at most 100 characters.' : 'search must be at most 100 characters.'
        );
    }

    return [
        'start_day' => $startDay,
        'end_day' => $endDay,
        'time_zone' => $timeZone,
        'start_time' => $startTime,
        'end_time' => $endTime,
        'action' => $action,
        'search' => trim($search),
    ];
}

function utc_date_range(
    DateTimeImmutable $startDay,
    DateTimeImmutable $endDay,
    DateTimeZone $timeZone
): array {
    $utc = new DateTimeZone('UTC');
    $start = new DateTimeImmutable($startDay->format('Y-m-d') . ' 00:00:00', $timeZone);
    $end = new DateTimeImmutable($endDay->format('Y-m-d') . ' 00:00:00', $timeZone);
    $end = $end->modify('+1 day');
    return [
        $start->setTimezone($utc)->format('Y-m-d H:i:s.u'),
        $end->setTimezone($utc)->format('Y-m-d H:i:s.u'),
    ];
}

function select_date_range_rows(array $filters): array
{
    [$rangeStart, $rangeEnd] = utc_date_range(
        $filters['start_day'],
        $filters['end_day'],
        $filters['time_zone']
    );
    $statement = attendance_database()->prepare(
        'SELECT id, uid, staff_name, device_id, action, `timestamp`
         FROM attendance
         WHERE `timestamp` >= :range_start AND `timestamp` < :range_end
         ORDER BY `timestamp` DESC, id DESC'
    );
    $statement->execute(['range_start' => $rangeStart, 'range_end' => $rangeEnd]);
    return $statement->fetchAll();
}

function filter_rows(array $rows, array $filters): array
{
    return array_values(array_filter($rows, static function (array $row) use ($filters): bool {
        $timestamp = new DateTimeImmutable($row['timestamp'], new DateTimeZone('UTC'));
        $localTime = $timestamp->setTimezone($filters['time_zone'])->format('H:i');
        if ($localTime < $filters['start_time'] || $localTime > $filters['end_time']) {
            return false;
        }
        if ($filters['action'] !== 'ALL' && $row['action'] !== $filters['action']) {
            return false;
        }
        if ($filters['search'] === '') {
            return true;
        }
        $contains = static fn(string $value): bool => function_exists('mb_stripos')
            ? mb_stripos($value, $filters['search'], 0, 'UTF-8') !== false
            : stripos($value, $filters['search']) !== false;
        return $contains($row['staff_name']) || $contains($row['uid']);
    }));
}

function character_length(string $value): int
{
    $count = preg_match_all('/./us', $value, $matches);
    return $count === false ? strlen($value) : $count;
}

function serialize_record(array $row): array
{
    $timestamp = new DateTimeImmutable($row['timestamp'], new DateTimeZone('UTC'));
    return [
        'id' => (int) $row['id'],
        'uid' => $row['uid'],
        'staff_name' => $row['staff_name'],
        'device_id' => $row['device_id'],
        'action' => $row['action'],
        'timestamp' => format_timestamp($timestamp),
    ];
}

function format_timestamp(DateTimeImmutable $timestamp): string
{
    return $timestamp->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
}

function build_dashboard(
    array $scopedRows,
    array $latestActions,
    array $recentRows,
    DateTimeImmutable $startDay,
    DateTimeImmutable $endDay,
    DateTimeZone $timeZone
): array {
    $daily = [];
    for ($day = $startDay; $day <= $endDay; $day = $day->modify('+1 day')) {
        $key = $day->format('Y-m-d');
        $daily[$key] = ['date' => $key, 'scans' => 0, 'staff_count' => 0, '_uids' => []];
    }

    $staff = [];
    foreach ($scopedRows as $row) {
        $record = serialize_record($row);
        $localDay = (new DateTimeImmutable($row['timestamp'], new DateTimeZone('UTC')))
            ->setTimezone($timeZone)->format('Y-m-d');
        $daily[$localDay]['scans']++;
        $daily[$localDay]['_uids']['uid:' . $row['uid']] = true;

        $uidKey = 'uid:' . $row['uid'];
        if (!isset($staff[$uidKey])) {
            $staff[$uidKey] = [
                'uid' => $row['uid'],
                'staff_name' => $row['staff_name'],
                'days' => [],
                'scans' => 0,
                'first_in' => null,
                'last_out' => null,
                'last_action' => $row['action'],
                'last_scan' => $record['timestamp'],
            ];
        }
        $person = &$staff[$uidKey];
        $person['days'][$localDay] = true;
        $person['scans']++;
        if ($row['action'] === 'IN' && $person['first_in'] === null) {
            $person['first_in'] = $record['timestamp'];
        }
        if ($row['action'] === 'OUT') {
            $person['last_out'] = $record['timestamp'];
        }
        $person['staff_name'] = $row['staff_name'];
        $person['last_action'] = $row['action'];
        $person['last_scan'] = $record['timestamp'];
        unset($person);
    }

    foreach ($daily as &$entry) {
        $entry['staff_count'] = count($entry['_uids']);
        unset($entry['_uids']);
    }
    unset($entry);

    $staffSummaries = [];
    foreach ($staff as $person) {
        $staffSummaries[] = [
            'uid' => $person['uid'],
            'staff_name' => $person['staff_name'],
            'days_present' => count($person['days']),
            'scans' => $person['scans'],
            'first_in' => $person['first_in'],
            'last_out' => $person['last_out'],
            'last_action' => $person['last_action'],
            'last_scan' => $person['last_scan'],
        ];
    }
    usort($staffSummaries, static fn(array $a, array $b): int =>
        [$a['staff_name'], $a['uid']] <=> [$b['staff_name'], $b['uid']]
    );

    $latestByUid = [];
    foreach ($latestActions as $row) {
        $latestByUid['uid:' . $row['uid']] = $row['action'];
    }

    return [
        'summary' => [
            'checked_in_now' => count(array_filter($latestByUid, static fn(string $action): bool => $action === 'IN')),
            'scans_in_range' => count($scopedRows),
            'staff_in_range' => count($staff),
        ],
        'daily' => array_values($daily),
        'staff' => $staffSummaries,
        'records' => array_map('serialize_record', $recentRows),
    ];
}

function safe_spreadsheet_value(mixed $value): mixed
{
    if (is_string($value) && preg_match('/^[=+\-@]/', $value)) {
        return "'" . $value;
    }
    return $value;
}

function create_xlsx(array $headers, array $rows): string
{
    if (!class_exists(ZipArchive::class)) {
        throw new RuntimeException('Excel export requires the PHP zip extension.');
    }

    $file = tempnam(sys_get_temp_dir(), 'attendance-');
    if ($file === false) {
        throw new RuntimeException('Could not create the Excel export file.');
    }
    $zip = new ZipArchive();
    if ($zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        unlink($file);
        throw new RuntimeException('Could not create the Excel workbook.');
    }

    $allRows = array_merge([$headers], $rows);
    $sheetRows = '';
    foreach ($allRows as $rowIndex => $row) {
        $cells = '';
        foreach ($row as $columnIndex => $value) {
            $column = '';
            for ($number = $columnIndex + 1; $number > 0; $number = intdiv($number - 1, 26)) {
                $column = chr(65 + (($number - 1) % 26)) . $column;
            }
            $reference = $column . ($rowIndex + 1);
            if (is_int($value) || is_float($value)) {
                $cells .= '<c r="' . $reference . '"><v>' . $value . '</v></c>';
            } else {
                $text = htmlspecialchars((string) safe_spreadsheet_value($value), ENT_XML1 | ENT_QUOTES, 'UTF-8');
                $cells .= '<c r="' . $reference . '" t="inlineStr"><is><t xml:space="preserve">'
                    . $text . '</t></is></c>';
            }
        }
        $sheetRows .= '<row r="' . ($rowIndex + 1) . '">' . $cells . '</row>';
    }
    $zip->addFromString('[Content_Types].xml',
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        . '</Types>');
    $zip->addFromString('_rels/.rels',
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
        . '</Relationships>');
    $zip->addFromString('xl/workbook.xml',
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
        . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheets><sheet name="Attendance" sheetId="1" r:id="rId1"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels',
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
        . '</Relationships>');
    $zip->addFromString('xl/worksheets/sheet1.xml',
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
        . '<sheetData>' . $sheetRows . '</sheetData>'
        . '<autoFilter ref="A1:F' . count($allRows) . '"/></worksheet>');
    if (!$zip->close()) {
        unlink($file);
        throw new RuntimeException('Could not finish the Excel workbook.');
    }
    return $file;
}

function create_pdf(array $headers, array $rows): string
{
    $pageRows = array_chunk($rows, 38);
    if ($pageRows === []) {
        $pageRows = [[]];
    }
    $objects = [
        1 => '<< /Type /Catalog /Pages 2 0 R >>',
        3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
    ];
    $pageIds = [];
    $nextId = 4;
    $columnX = [28, 72, 160, 300, 432, 490];
    foreach ($pageRows as $pageIndex => $page) {
        $contentId = $nextId++;
        $pageId = $nextId++;
        $pageIds[] = $pageId . ' 0 R';
        $content = "BT\n/F1 9 Tf\n28 580 Td\n(" . pdf_text('Attendance records - page ' . ($pageIndex + 1)) . ") Tj\nET\n";
        $content .= "BT\n/F1 7 Tf\n";
        $y = 558;
        foreach (array_merge([$headers], $page) as $rowIndex => $row) {
            foreach ($row as $columnIndex => $value) {
                $text = pdf_text((string) safe_spreadsheet_value($value));
                $text = substr($text, 0, $columnIndex === 2 || $columnIndex === 3 ? 23 : 21);
                $content .= sprintf("1 0 0 1 %d %d Tm (%s) Tj\n", $columnX[$columnIndex], $y, $text);
            }
            $content .= "0 -13 Td\n";
            $y -= 13;
        }
        $content .= "ET\n";
        $objects[$contentId] = '<< /Length ' . strlen($content) . " >>\nstream\n" . $content . "endstream";
        $objects[$pageId] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 792 612]'
            . ' /Resources << /Font << /F1 3 0 R >> >> /Contents ' . $contentId . ' 0 R >>';
    }
    $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $pageIds) . '] /Count ' . count($pageIds) . ' >>';
    ksort($objects);

    $document = "%PDF-1.4\n";
    $offsets = [0];
    foreach ($objects as $id => $object) {
        $offsets[$id] = strlen($document);
        $document .= $id . " 0 obj\n" . $object . "\nendobj\n";
    }
    $xrefOffset = strlen($document);
    $size = max(array_keys($objects)) + 1;
    $document .= "xref\n0 " . $size . "\n0000000000 65535 f \n";
    for ($id = 1; $id < $size; $id++) {
        $document .= sprintf("%010d 00000 n \n", $offsets[$id] ?? 0);
    }
    $document .= "trailer\n<< /Size " . $size . " /Root 1 0 R >>\nstartxref\n"
        . $xrefOffset . "\n%%EOF\n";
    return $document;
}

function pdf_text(string $value): string
{
    if (function_exists('iconv')) {
        $converted = iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $value);
        if ($converted !== false) {
            $value = $converted;
        }
    } else {
        $value = preg_replace('/[^\x20-\x7E]/', '?', $value) ?? '';
    }
    $value = preg_replace('/[\x00-\x1F\x7F]/', ' ', $value) ?? '';
    return str_replace(["\\", '(', ')', "\r", "\n"], ["\\\\", '\\(', '\\)', '', ''], $value);
}
