<?php
declare(strict_types=1);

// The contact form's endpoint: takes the form as JSON, mails it to the company and sends the
// visitor a short confirmation. It holds no passwords or keys; mail goes out through PHP's mail().

const MAIL_FROM_EMAIL = 'info@danau.sk';
const MAIL_FROM_NAME = 'Danau';
const CONTACT_FORM_TO_EMAILS = ['info@danau.sk'];
const DEFAULT_ERROR_MESSAGE = 'Správu sa nepodarilo odoslať. Skúste to, prosím, neskôr.';

// Browsers may post the form only from the site itself (and from the local dev server).
const ALLOWED_ORIGINS = ['https://danau.sk', 'https://www.danau.sk', 'http://localhost:5173'];

// Limits. A request larger than MAX_BODY_BYTES is refused before it is parsed.
const MAX_BODY_BYTES = 32768;
const MAX_LENGTH = ['fullName' => 120, 'organization' => 160, 'email' => 254, 'phone' => 40, 'message' => 5000];

// At most this many requests per address in a window, and this many from everyone together.
const RATE_PER_CLIENT = 8;
const RATE_PER_CLIENT_SECONDS = 600;
const RATE_TOTAL = 60;
const RATE_TOTAL_SECONDS = 3600;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    // "limiter" says whether the request counter can be stored, i.e. whether the limits are enforced
    $handle = open_rate_limit_file();
    if ($handle !== null) {
        fclose($handle);
    }
    send_json(200, ['ok' => true, 'service' => 'danau-contact-php', 'limiter' => $handle !== null]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    send_json(405, ['ok' => false, 'error' => 'Nepodporovaná metóda požiadavky.']);
}

// A page on another site cannot make a visitor's browser post here: the Origin must be ours,
// and the JSON content type makes browsers ask permission first, which is never given.
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '' && !in_array($origin, ALLOWED_ORIGINS, true)) {
    send_json(403, ['ok' => false, 'error' => DEFAULT_ERROR_MESSAGE]);
}

if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) {
    send_json(415, ['ok' => false, 'error' => DEFAULT_ERROR_MESSAGE]);
}

if (!within_rate_limit()) {
    header('Retry-After: ' . RATE_PER_CLIENT_SECONDS);
    send_json(429, ['ok' => false, 'error' => 'Príliš veľa pokusov. Skúste to, prosím, o chvíľu.']);
}

$raw = (string) file_get_contents('php://input', false, null, 0, MAX_BODY_BYTES + 1);

if (strlen($raw) > MAX_BODY_BYTES) {
    send_json(413, ['ok' => false, 'error' => 'Správa je príliš dlhá.']);
}

$payload = json_decode($raw, true);

if (!is_array($payload)) {
    send_json(400, ['ok' => false, 'error' => 'Vyplňte všetky povinné polia.']);
}

$form = parse_contact_payload($payload);

if (isset($form['error'])) {
    send_json(400, ['ok' => false, 'error' => $form['error']]);
}

$submittedAt = format_submission_date();
$internalBody = build_internal_email_text($form, $submittedAt);
$autoReplyBody = build_auto_reply_email_text($submittedAt);

$allSent = true;

foreach (CONTACT_FORM_TO_EMAILS as $recipient) {
    $allSent = send_plain_text_mail(
        $recipient,
        'Nová kontaktná správa od ' . $form['fullName'],
        $internalBody,
        $form['email']
    ) && $allSent;
}

$allSent = send_plain_text_mail(
    $form['email'],
    'Potvrdenie prijatia správy | Danau',
    $autoReplyBody,
    MAIL_FROM_EMAIL
) && $allSent;

if (!$allSent) {
    send_json(500, ['ok' => false, 'error' => DEFAULT_ERROR_MESSAGE]);
}

send_json(200, [
    'ok' => true,
    'message' => 'Správa bola úspešne odoslaná. Potvrdenie sme vám poslali na e-mail.',
]);

function parse_contact_payload(array $payload): array
{
    $fullName = read_single_line($payload['fullName'] ?? '');
    $organization = read_single_line($payload['organization'] ?? '');
    $email = read_single_line($payload['email'] ?? '');
    $phone = read_single_line($payload['phone'] ?? '');
    $message = read_multiline($payload['message'] ?? '');
    $consent = ($payload['consent'] ?? false) === true;

    if ($fullName === '' || $email === '' || $message === '' || !$consent) {
        return ['error' => 'Vyplňte všetky povinné polia.'];
    }

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['error' => 'Zadajte platnú e-mailovú adresu.'];
    }

    $form = [
        'fullName' => $fullName,
        'organization' => $organization,
        'email' => $email,
        'phone' => $phone,
        'message' => $message,
        'consent' => true,
    ];

    foreach (MAX_LENGTH as $field => $max) {
        if (text_length($form[$field]) > $max) {
            return ['error' => $field === 'message' ? 'Správa je príliš dlhá.' : 'Niektoré z polí je príliš dlhé.'];
        }
    }

    return $form;
}

function build_internal_email_text(array $form, string $submittedAt): string
{
    $organization = $form['organization'] !== '' ? $form['organization'] : 'Neuvedené';
    $phone = $form['phone'] !== '' ? $form['phone'] : 'Neuvedené';

    return "Dobrý deň,

cez kontaktný formulár na webstránke Danau bola odoslaná nová správa.

Meno a priezvisko: {$form['fullName']}
Organizácia: {$organization}
E-mail: {$form['email']}
Telefón: {$phone}

Správa:
{$form['message']}

Súhlas so spracovaním osobných údajov: Áno
Dátum a čas odoslania: {$submittedAt}

---
Automatické oznámenie z kontaktného formulára webstránky.";
}

/**
 * The confirmation carries nothing the sender typed. Anyone can put any address in the form, so a
 * confirmation that repeated the name or the message would let strangers send their own text to
 * other people in Danau's name.
 */
function build_auto_reply_email_text(string $submittedAt): string
{
    return "Dobrý deň,

ďakujeme za vašu správu. Evidujeme jej prijatie a ozveme sa vám čo najskôr.

Dátum a čas odoslania: {$submittedAt}

---
Toto je automatické potvrdenie o prijatí správy z webstránky Danau (danau.sk).
Ak ste nám nepísali, tento e-mail môžete ignorovať.";
}

function send_plain_text_mail(string $to, string $subject, string $body, string $replyTo): bool
{
    $safeTo = sanitize_header_value($to);
    $safeReplyTo = sanitize_header_value($replyTo);
    $safeFromName = encode_mailbox_name(MAIL_FROM_NAME);
    $safeSubject = encode_subject($subject);
    $body = normalize_newlines($body);

    if (!filter_var($safeTo, FILTER_VALIDATE_EMAIL)) {
        return false;
    }

    if (!filter_var($safeReplyTo, FILTER_VALIDATE_EMAIL)) {
        $safeReplyTo = MAIL_FROM_EMAIL;
    }

    ini_set('sendmail_from', MAIL_FROM_EMAIL);

    $headers = [
        "From: {$safeFromName} <" . MAIL_FROM_EMAIL . ">",
        "Reply-To: {$safeReplyTo}",
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: 8bit',
    ];

    return mail(
        $safeTo,
        $safeSubject,
        $body,
        implode("\r\n", $headers),
        '-f' . MAIL_FROM_EMAIL
    );
}

/**
 * The file the request counter lives in: beside this script (a dotfile, which the site's
 * .htaccess never serves), or in the server's temp folder when this folder is not writable.
 *
 * @return resource|null
 */
function open_rate_limit_file()
{
    $candidates = [
        __DIR__ . '/.contact-limit.json',
        sys_get_temp_dir() . '/danau-contact-' . substr(hash('sha256', __DIR__), 0, 16) . '.json',
    ];

    foreach ($candidates as $file) {
        $handle = @fopen($file, 'c+');
        if ($handle !== false) {
            return $handle;
        }
    }

    return null;
}

/** The network a request comes from: the address without its last part (/24, or /64 for IPv6). */
function client_network(): string
{
    $address = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $packed = @inet_pton($address);

    if ($packed === false) {
        return $address;
    }

    return bin2hex(substr($packed, 0, strlen($packed) === 4 ? 3 : 8));
}

/**
 * Counts this request and says whether it is still within the limits. Every POST counts, valid or
 * not. Networks are stored only as salted hashes. If the counter cannot be stored, the request is
 * let through: the form must not break over it (the GET answer then says "limiter": false).
 */
function within_rate_limit(): bool
{
    $handle = open_rate_limit_file();

    if ($handle === null || !flock($handle, LOCK_EX)) {
        return true;
    }

    $now = time();
    $client = substr(hash('sha256', __DIR__ . '|' . client_network()), 0, 24);
    $log = json_decode((string) stream_get_contents($handle), true);
    $log = is_array($log) ? $log : [];

    $recent = static fn (mixed $times, int $window): array => array_values(
        array_filter(is_array($times) ? $times : [], static fn ($t): bool => is_int($t) && $t > $now - $window)
    );

    $clients = [];
    foreach (is_array($log['clients'] ?? null) ? $log['clients'] : [] as $key => $times) {
        $kept = $recent($times, RATE_PER_CLIENT_SECONDS);
        if ($kept !== []) {
            $clients[(string) $key] = $kept;
        }
    }
    $total = $recent($log['total'] ?? [], RATE_TOTAL_SECONDS);

    $allowed = count($clients[$client] ?? []) < RATE_PER_CLIENT && count($total) < RATE_TOTAL;

    if ($allowed) {
        $clients[$client][] = $now;
        $total[] = $now;
    }

    ftruncate($handle, 0);
    rewind($handle);
    fwrite($handle, (string) json_encode(['clients' => $clients, 'total' => $total]));
    flock($handle, LOCK_UN);
    fclose($handle);

    return $allowed;
}

function send_json(int $statusCode, array $payload): void
{
    http_response_code($statusCode);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function format_submission_date(): string
{
    $date = new DateTimeImmutable('now', new DateTimeZone('Europe/Bratislava'));
    return $date->format('d.m.Y H:i:s');
}

function read_single_line(mixed $value): string
{
    if (!is_string($value)) {
        return '';
    }

    return trim(preg_replace('/[\r\n]+/', ' ', $value) ?? '');
}

function read_multiline(mixed $value): string
{
    if (!is_string($value)) {
        return '';
    }

    return trim(str_replace(["\r\n", "\r"], "\n", $value));
}

function text_length(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
}

function sanitize_header_value(string $value): string
{
    return trim(str_replace(["\r", "\n"], '', $value));
}

function normalize_newlines(string $value): string
{
    return str_replace("\n", "\r\n", str_replace(["\r\n", "\r"], "\n", $value));
}

function encode_subject(string $subject): string
{
    $safeSubject = sanitize_header_value($subject);

    if (function_exists('mb_encode_mimeheader')) {
        return mb_encode_mimeheader($safeSubject, 'UTF-8', 'B', "\r\n");
    }

    return '=?UTF-8?B?' . base64_encode($safeSubject) . '?=';
}

function encode_mailbox_name(string $name): string
{
    if (function_exists('mb_encode_mimeheader')) {
        return mb_encode_mimeheader($name, 'UTF-8', 'B', "\r\n");
    }

    return '=?UTF-8?B?' . base64_encode($name) . '?=';
}
