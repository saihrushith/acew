<?php
declare(strict_types=1);

const INBOX = 'info@aceworkforcesolutions.com';
const FAILED = 'We could not send your details. Please email info@aceworkforcesolutions.com directly.';
const ENQUIRY_LOG = 'ace-enquiries.jsonl';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function respond(int $status, string $message): void {
    http_response_code($status);
    $ok = $status === 200;
    if (strpos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false) {
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(compact('ok', 'message'));
    } else {
        header('Content-Type: text/html; charset=UTF-8');
        echo '<!doctype html><html lang="en-IN"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">',
            '<title>ACE Workforce Solutions</title><link rel="stylesheet" href="styles.css">',
            '<main class="chapter ice"><div class="wrap"><h1>ACE Workforce Solutions</h1><p class="support">',
            htmlspecialchars($message, ENT_QUOTES, 'UTF-8'),
            '</p><p class="actions"><a class="btn btn-primary" href="index.html#employers"><span>Back to the website</span></a></p></div></main></html>';
    }
    exit;
}

// Reads one text field: valid UTF-8, within its length limit, no control characters (a message may have line breaks).
function field(string $key, int $limit): string {
    $value = $_POST[$key] ?? '';
    if (!is_string($value) || strlen($value) > 4 * $limit ||
        !preg_match('//u', $value) || preg_match_all('/./us', $value) > $limit ||
        strpos($value, chr(0)) !== false ||
        ($key !== 'message' && preg_match('/[[:cntrl:]]/', $value))) {
        respond(422, 'Check the length and format of your details.');
    }
    return trim($value);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    respond(405, 'Use the form on our website.');
}
// A filled hidden field means a bot; a cross-site post means another site is sending the form.
if (($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'cross-site' || !empty($_POST['website'])) {
    respond(403, 'Please use the form on our website.');
}
if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 24576) {
    respond(413, 'Please shorten your message.');
}

// Two forms share this handler: the employer hiring requirement and the job seeker profile.
$form = $_POST['form'] ?? 'employer';
if ($form !== 'employer' && $form !== 'candidate') {
    respond(422, 'Please use the form on our website.');
}
$company = $form === 'employer' ? field('company', 100) : '';
$name = field('name', 100);
$email = field('email', 254);
$mobile = field('mobile', 24);
$role = field('role', 100);
$industry = $form === 'employer' ? field('industry', 60) : '';
$vacancies = $form === 'employer' ? field('vacancies', 30) : '';
$location = field('location', 100);
$experience = field('experience', 60);
$salary = $form === 'employer' ? field('salary', 60) : '';
$timeline = $form === 'employer' ? field('timeline', 60) : '';
$message = field('message', 1200);

$digits = preg_replace('/[^0-9]/', '', $mobile);
if (!preg_match('/^\+?[0-9 ()-]+$/D', $mobile) || strlen($digits) < 7 || strlen($digits) > 15) {
    respond(422, 'Please enter a valid mobile number.');
}
if ($name === '' || $role === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || ($form === 'employer' && $company === '')) {
    respond(422, $form === 'employer'
        ? 'Enter your company, name, a valid work email address and the role you are hiring for.'
        : 'Enter your name, a valid email address and the role you are looking for.');
}

// Count only valid requests per visitor. The temporary file holds a timestamp and a count, no form data.
$bucket = hash('sha256', __DIR__ . '|' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
$file = @fopen(sys_get_temp_dir() . '/ace-' . $bucket, 'c+');
if (!$file || !flock($file, LOCK_EX)) {
    respond(503, FAILED);
}
$window = json_decode(stream_get_contents($file), true);
if (!is_array($window) || time() >= ($window['until'] ?? 0)) {
    $window = ['until' => time() + 600, 'count' => 0];
}
if ($window['count'] >= 5) {
    fclose($file);
    header('Retry-After: ' . max(1, $window['until'] - time()));
    respond(429, 'Too many submissions. Try again in ten minutes or email ' . INBOX . '.');
}
$window['count']++;
rewind($file);
ftruncate($file, 0);
fwrite($file, json_encode($window));
fclose($file);

// Private log kept outside the public web folder. Set VHGT_LOG_DIR-style override with ACE_LOG_DIR if needed.
function logDirectory(): string
{
    $documentRoot = $_SERVER['DOCUMENT_ROOT'] ?? '';
    $root = $documentRoot === '' ? false : realpath($documentRoot);
    if ($root === false) {
        throw new RuntimeException('Document root could not be resolved.');
    }
    $configured = getenv('ACE_LOG_DIR');
    $directory = realpath($configured !== false && $configured !== '' ? $configured : dirname($root));
    if ($directory === false || !is_dir($directory)) {
        throw new RuntimeException('Private log directory does not exist.');
    }
    $rootPrefix = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    $directoryPrefix = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    $compare = PHP_OS_FAMILY === 'Windows' ? 'strncasecmp' : 'strncmp';
    if ($compare($directoryPrefix, $rootPrefix, strlen($rootPrefix)) === 0) {
        throw new RuntimeException('Log directory must be outside the document root.');
    }
    return $directory;
}

// Returns true when the record is new, false when the same submission was already saved (a refresh or double click).
function saveEnquiry(string $id, array $fields): bool
{
    $path = logDirectory() . DIRECTORY_SEPARATOR . ENQUIRY_LOG;
    if (is_link($path) || (file_exists($path) && !is_file($path))) {
        throw new RuntimeException('Invalid log file.');
    }
    $previousMask = umask(0077);
    $file = @fopen($path, 'c+b');
    umask($previousMask);
    if ($file === false) {
        throw new RuntimeException('Could not open the enquiry log.');
    }
    try {
        if (!flock($file, LOCK_EX)) {
            throw new RuntimeException('Could not lock the enquiry log.');
        }
        if (fseek($file, 0, SEEK_END) !== 0) {
            throw new RuntimeException('Could not locate the end of the enquiry log.');
        }
        $end = ftell($file);
        if ($end === false) {
            throw new RuntimeException('Could not read the enquiry log size.');
        }
        $start = max(0, $end - 524288);
        if (fseek($file, $start) !== 0) {
            throw new RuntimeException('Could not read recent enquiries.');
        }
        if ($start > 0) {
            fgets($file);
        }
        $recordPrefix = '{"id":"' . $id . '"';
        while (($record = fgets($file)) !== false) {
            if (strncmp($record, $recordPrefix, strlen($recordPrefix)) === 0) {
                return false;
            }
        }
        $record = json_encode(
            ['id' => $id, 'receivedAt' => gmdate('c'), 'answers' => $fields],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        ) . "\n";
        if (!feof($file) || fseek($file, $end) !== 0) {
            throw new RuntimeException('Could not reach the end of the enquiry log.');
        }
        if (fwrite($file, $record) !== strlen($record) || !fflush($file)) {
            ftruncate($file, $end);
            throw new RuntimeException('Could not store the full enquiry.');
        }
        return true;
    } finally {
        fclose($file);
    }
}

$fields = compact('form', 'company', 'name', 'email', 'mobile', 'role', 'industry', 'vacancies', 'location', 'experience', 'salary', 'timeline', 'message');
$id = hash('sha256', json_encode($fields, JSON_THROW_ON_ERROR));
$thanks = $form === 'employer'
    ? 'Thank you! We received your hiring requirement and will be in touch.'
    : 'Thank you! We received your profile and will be in touch about relevant opportunities.';

$stored = true;
$new = true;
try {
    $new = saveEnquiry($id, $fields);
} catch (Throwable $error) {
    $stored = false;
    error_log('ACE private enquiry storage unavailable: ' . $error->getMessage());
}
if (!$new) {
    respond(200, $thanks);
}

$labels = [
    'form' => 'Form', 'company' => 'Company', 'name' => 'Name', 'industry' => 'Industry', 'email' => 'Work email', 'mobile' => 'Mobile number',
    'role' => 'Role', 'vacancies' => 'Number of vacancies', 'location' => 'Location', 'experience' => 'Experience',
    'salary' => 'Salary range', 'timeline' => 'Expected joining timeline', 'message' => 'Additional details',
];
$rows = '';
foreach ($fields as $key => $value) {
    if ($key === 'form') {
        $value = $form === 'employer' ? 'Hiring requirement' : 'Job seeker profile';
    }
    if ($value === '') {
        continue;
    }
    $safe = nl2br(htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
    $rows .= '<tr><th style="padding:12px;text-align:left;background:#E4F1FF">' . $labels[$key]
        . '</th><td style="padding:12px">' . $safe . '</td></tr>';
}
$body = '<!doctype html><html><body style="font-family:Arial,sans-serif;color:#071E38">'
    . '<h2 style="color:#0A4079">ACE Workforce Solutions | ' . ($form === 'employer' ? 'New hiring requirement' : 'New job seeker profile') . '</h2>'
    . '<table border="1" cellspacing="0" style="border-collapse:collapse;border-color:#C9DBEA">'
    . $rows . '</table><p>Reference: ' . $id . '</p></body></html>';
$headers = [
    'From' => 'ACE Workforce Solutions <' . INBOX . '>',
    'Reply-To' => $email,
    'MIME-Version' => '1.0',
    'Content-Type' => 'text/html; charset=UTF-8',
    'Content-Transfer-Encoding' => 'quoted-printable',
];
try {
    $sent = function_exists('mail') && @mail(INBOX, 'ACE Workforce Solutions | ' . ($form === 'employer' ? 'New hiring requirement' : 'New job seeker profile'),
        quoted_printable_encode($body), $headers, '-f' . INBOX);
} catch (Throwable $error) {
    $sent = false;
}
if (!$sent) {
    error_log('ACE mail handoff failed for enquiry ' . $id);
}
// The requirement counts as received if it was saved or emailed; it fails only when both did not work.
if (!$stored && !$sent) {
    respond(503, FAILED);
}
respond(200, $thanks);
