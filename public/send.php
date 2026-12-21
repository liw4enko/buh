<?php
// PHP 8.4. Данные проверки лежат рядом с public_html, вне каталога публикации.
declare(strict_types=1);
ini_set('display_errors', '0');
umask(0077);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
header('X-Content-Type-Options: nosniff');

function result(int $status, array $body): never {
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit;
}
function reject(int $status, string $reason): never {
    if ($status === 429) header('Retry-After: 600');
    result($status, ['ok' => false, 'error' => $reason]);
}
set_exception_handler(static function (Throwable $e): void {
    error_log('Milabuh: form service unavailable, line ' . $e->getLine());
    reject(503, 'unavailable');
});

if (($_SERVER['PATH_INFO'] ?? '') !== '') reject(404, 'path');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    reject(405, 'method');
}
if (($_SERVER['CONTENT_LENGTH'] ?? 0) > 16384 || $_FILES) reject(413, 'size');
if (($_SERVER['HTTP_ORIGIN'] ?? '') !== 'https://milabuh.ru'
    || ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'same-origin') !== 'same-origin') reject(403, 'origin');
foreach ($_POST as $value) {
    if (!is_string($value) || !preg_match('//u', $value)) reject(400, 'fields');
}

const FORM_CODES = ['home','ip','ooo','mp','report','zero','restore','salary','register','ndfl'];
const COOKIE_NAME = '__Host-mbform';
const TTL = 1200;
$prepare = ($_POST['action'] ?? '') === 'prepare';
$form = $_POST['form'] ?? '';
$ip = $_SERVER['REMOTE_ADDR'] ?? '';
if (!in_array($form, FORM_CODES, true) || !filter_var($ip, FILTER_VALIDATE_IP)) reject(403, 'form');

function normalizedContact(string $channel, string $contact): string {
    if ($channel === 'call') return substr(preg_replace('/\D/', '', $contact), -10);
    return $channel . ':' . strtolower(ltrim(basename(rtrim($contact, '/')), '@'));
}

// Модификации под общей блокировкой. Письмо отправляется только после фиксации
// одноразового кода. В состоянии нет открытых контактов или самих кодов.
function saveState(string $path, array $state): void {
    $raw = json_encode($state, JSON_THROW_ON_ERROR);
    if (file_put_contents($path . '.new', $raw) !== strlen($raw)
        || !rename($path . '.new', $path)) throw new RuntimeException();
}
function appendRecord(string $file, array $values, int $limit): bool {
    $line = json_encode($values, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    return (!file_exists($file) || filesize($file) + strlen($line) <= $limit)
        && file_put_contents($file, $line, FILE_APPEND | LOCK_EX) === strlen($line);
}

function guard(string $ip, string $form, bool $prepare): void {
    $dir = dirname(__DIR__) . '/milabuh-guard';
    if ((!is_dir($dir) && !mkdir($dir, 0700) && !is_dir($dir)) || is_link($dir)) throw new RuntimeException();
    $lock = fopen($dir . '/guard.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException();
    $now = time();
    $path = $dir . '/state.json';
    $state = file_exists($path) ? json_decode(file_get_contents($path), true, 32, JSON_THROW_ON_ERROR)
        : ['key' => bin2hex(random_bytes(32)), 'tickets' => [], 'events' => []];
    $fingerprint = static fn(string $value) => hash_hmac('sha256', $value, $state['key']);
    $source = $fingerprint('ip:' . $ip);
    $date = gmdate('Y-m-d', $now);
    if (($state['cleanup'] ?? '') !== $date) {
        foreach (glob($dir . '/*.jsonl') ?: [] as $file) {
            if (preg_match('/^(?:review|log)-(\d{4}-\d{2}-\d{2})\.jsonl$/D', basename($file), $parts)
                && $parts[1] <= gmdate('Y-m-d', $now - 30 * 86400)) unlink($file);
        }
        $state['cleanup'] = $date;
    }
    $state['tickets'] = array_filter($state['tickets'], fn($t) => $t['time'] > $now - TTL);
    $state['events'] = array_values(array_filter($state['events'], fn($e) => $e['time'] > $now - 7 * 86400));
    $log = static function ($reason) use ($dir, $date, $source, $form, $now) {
        appendRecord("$dir/log-$date.jsonl", ['time'=>gmdate('c',$now), 'form'=>$form,
            'source'=>substr($source,0,16), 'result'=>$reason], 524288);
    };
    $browser = $_COOKIE[COOKIE_NAME] ?? '';
    if (!is_string($browser) || !preg_match('/^[a-f0-9]{48}$/D', $browser)) $browser = '';
    if ($prepare) {
        $count = 0;
        foreach ($state['tickets'] as $t) {
            if ($t['source'] === $source && $t['time'] > $now - 600) ++$count;
        }
        if ($count >= 40 || count($state['tickets']) >= 2000) {
            $log('rate');
            reject(429, 'rate');
        }
        if (!$browser) $browser = bin2hex(random_bytes(24));
        setcookie(COOKIE_NAME, $browser, ['expires'=>$now + TTL + 60, 'secure'=>true,
            'httponly'=>true, 'samesite'=>'Lax', 'path'=>'/']);
        $ticket = bin2hex(random_bytes(32));
        $state['tickets'][hash('sha256',$ticket)] = ['time'=>$now, 'source'=>$source,
            'binding'=>$fingerprint($browser . ':' . $form), 'used'=>false];
        saveState($path, $state);
        result(200, ['ticket'=>$ticket, 'ttl'=>TTL]);
    }

    $id = hash('sha256', $_POST['ticket'] ?? '');
    $t = $state['tickets'][$id] ?? null;
    if (($_POST['website'] ?? '') !== '' || ($_POST['company_url'] ?? '') !== '') {
        $log('trap');
        reject(403, 'blocked');
    }
    if (!$t || !$browser || !hash_equals($t['binding'], $fingerprint($browser . ':' . $form))) {
        $log('invalid');
        reject(403, 'renew');
    }
    if ($t['used']) {
        $log('replay');
        reject(409, 'replay');
    }
    $state['tickets'][$id]['used'] = true;
    $lead = validateLead();
    if (isset($lead['errors'])) {
        saveState($path, $state);
        result(422, ['ok'=>false, 'errors'=>$lead['errors']]);
    }
    $contactId = $fingerprint('contact:' . normalizedContact($lead['channel'], $lead['contact']));
    $other = [];
    $recent = $same = 0;
    foreach ($state['events'] as $e) {
        if ($e['source'] === $source) {
            if ($e['contact'] !== $contactId) $other[$e['contact']] = true;
            if ($e['time'] > $now - 600) ++$recent;
        }
        if ($e['contact'] === $contactId && $e['time'] > $now - 600) ++$same;
    }
    $reason = match (true) {
        $recent >= 10 || $same >= 6 => 'rate',
        $recent >= 4 => 'frequency',
        $same >= 2 => 'repeated_contact',
        count($other) >= 2 => 'different_contacts',
        default => 'allow',
    };
    if ($reason !== 'rate') {
        $state['events'][] = ['time'=>$now, 'source'=>$source, 'contact'=>$contactId];
        $state['events'] = array_slice($state['events'], -5000);
    }
    saveState($path, $state);
    if ($reason === 'rate') {
        $log($reason);
        reject(429, 'rate');
    }
    if ($reason !== 'allow') {
        if (!appendRecord("$dir/review-$date.jsonl", ['time'=>gmdate('c',$now), 'form'=>$form,
            'reason'=>$reason] + $lead, 1048576)) reject(503, 'unavailable');
        $log($reason);
        result(202, ['review'=>true]);
    }
    flock($lock, LOCK_UN);
    fclose($lock);
    $sent = sendLead($lead, $ip);
    $log($sent ? 'sent' : 'mail_error');
    if (!$sent) reject(503, 'send');
    result(200, ['ok'=>true]);
}
guard($ip, $form, $prepare);

function clean_line($v) {
    if (!is_string($v)) return '';
    $v = str_replace(["\r", "\n", "%0a", "%0d", "\0"], ' ', $v);
    return trim($v);
}

function validateLead(): array {
    $name    = clean_line($_POST['name'] ?? '');
    $contact = clean_line($_POST['phone'] ?? '');
    $channel = clean_line($_POST['channel'] ?? '');
    $task    = trim((string) ($_POST['task'] ?? ''));
    $task    = mb_substr($task, 0, 1000, 'UTF-8');

    // Серверная валидация (клиентскую дублируем — на бэкенде нельзя доверять фронту).
    $errors = [];
    if (!preg_match('/^[А-Яа-яЁёA-Za-z][А-Яа-яЁёA-Za-z\s.\-]{1,59}$/uD', $name)) {
        $errors['name'] = 'Введите имя (только буквы)';
    }
    $valid = [
        'call' => preg_match('/^\+?[\d ()-]+$/D', $contact)
            && preg_match('/^(?:[78]\d{10}|[1-69]\d{9})$/D', preg_replace('/\D/', '', $contact)),
        'telegram' => preg_match('~^(?:@[a-z][a-z0-9_]{4,31}|(?:https?://)?t\.me/[a-z][a-z0-9_]{4,31}/?)$~iD', $contact),
        'max' => preg_match('~^(?:https?://)?max\.ru/u/[a-z0-9_-]{5,140}/?$~iD', $contact),
    ];
    if (empty($valid[$channel]) || strlen($contact) > 160) {
        $errors['phone'] = 'Проверьте номер или адрес для выбранного способа связи';
    }
    return $errors ? ['errors'=>$errors] : compact('name', 'channel', 'contact', 'task');
}

function sendLead(array $lead, string $ip): bool {
    ['name'=>$name, 'channel'=>$channel, 'contact'=>$contact, 'task'=>$task] = $lead;
    $channels = ['call' => 'Звонок', 'telegram' => 'Telegram', 'max' => 'MAX'];
    $TO      = 'info@milabuh.ru';                   // куда слать заявки
    $FROM    = 'info@milabuh.ru';                   // ящик-отправитель на вашем домене (SPF/DKIM домена)
    $FROMNAME = 'Сайт бухгалтера';
    $SUBJECT = 'Новая заявка с сайта';
    $body  = "Новая заявка с сайта\n\n";
    $body .= "Имя:      {$name}\n";
    $body .= "Связь:    {$channels[$channel]}\n";
    $body .= "Контакт:  {$contact}\n";
    $body .= "Задача:   " . ($task !== '' ? $task : '—') . "\n\n";
    $body .= "IP:       {$ip}\n";
    $body .= "Время:    " . date('d.m.Y H:i') . "\n";

    $subjectEnc = '=?UTF-8?B?' . base64_encode($SUBJECT) . '?=';
    $fromEnc    = '=?UTF-8?B?' . base64_encode($FROMNAME) . '?= <' . $FROM . '>';

    $headers  = "From: {$fromEnc}\r\n";
    $headers .= "Reply-To: {$FROM}\r\n";
    $headers .= "MIME-Version: 1.0\r\n";
    $headers .= "Content-Type: text/plain; charset=UTF-8\r\n";
    $headers .= "Content-Transfer-Encoding: 8bit\r\n";

    $sent = @mail($TO, $subjectEnc, $body, $headers, '-f' . $FROM);
    return $sent;
}
