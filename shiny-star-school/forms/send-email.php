<?php
/**
 * AJAX contact form handler
 * - Validates CAPTCHA via server-side session token
 * - Honeypot check
 * - Sanitizes inputs
 * - Sends email
 */

session_start();
header('Content-Type: application/json; charset=UTF-8');

// ---- CONFIG ----
$TO_EMAIL      = 'you@example.com';          // <-- CHANGE THIS
$FROM_EMAIL    = 'noreply@yourdomain.com';   // <-- CHANGE THIS (must be your domain)
$SITE_NAME     = 'Your Website';
$CAPTCHA_TTL   = 600;                        // 10 minutes

// ---- Helper: JSON response ----
function respond($success, $message, $extra = []) {
    echo json_encode(array_merge([
        'success' => $success,
        'message' => $message
    ], $extra));
    exit;
}

// ---- Helper: get real IP ----
function get_client_ip() {
    return $_SERVER['REMOTE_ADDR'] ?? 'unknown';
}

// ---- CAPTCHA: create a new signed token ----
if (isset($_GET['action']) && $_GET['action'] === 'captcha') {
    $num1 = random_int(1, 10);
    $num2 = random_int(1, 10);
    $op   = random_int(0, 1) ? '+' : '-';

    if ($op === '+') {
        $answer   = $num1 + $num2;
        $question = "$num1 + $num2";
    } else {
        $bigger   = max($num1, $num2);
        $smaller  = min($num1, $num2);
        $answer   = $bigger - $smaller;
        $question = "$bigger − $smaller";
    }

    $token = bin2hex(random_bytes(16));

    $_SESSION['captcha'] = [
        'token'   => $token,
        'answer'  => $answer,
        'expires' => time() + $CAPTCHA_TTL,
    ];

    respond(true, 'ok', [
        'token'    => $token,
        'question' => $question
    ]);
}

// ---- Only accept POST for submissions ----
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(false, 'Invalid request method.');
}

// ---- 1. Honeypot check ----
if (!empty($_POST['website_url'] ?? '')) {
    // Bot filled the hidden field. Pretend success, send nothing.
    respond(true, 'Message sent.');
}

// ---- 2. Rate limiting (basic, per IP) ----
$ip = get_client_ip();
$rateFile = sys_get_temp_dir() . '/contact_rate_' . md5($ip);
$now = time();
if (file_exists($rateFile)) {
    $last = (int) file_get_contents($rateFile);
    if ($now - $last < 30) { // one submission per 30s per IP
        respond(false, 'Please wait a moment before sending another message.');
    }
}
file_put_contents($rateFile, $now);

// ---- 3. Validate required fields ----
$name    = trim($_POST['name']    ?? '');
$email   = trim($_POST['email']   ?? '');
$message = trim($_POST['message'] ?? '');
$answer  = trim($_POST['captcha_answer'] ?? '');
$token   = trim($_POST['captcha_token']  ?? '');

if ($name === '' || $email === '' || $message === '' || $answer === '' || $token === '') {
    respond(false, 'Please fill in all fields.');
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    respond(false, 'Please enter a valid email address.');
}

if (mb_strlen($name) < 2 || mb_strlen($name) > 100) {
    respond(false, 'Please enter a valid name.');
}

if (mb_strlen($message) < 5 || mb_strlen($message) > 5000) {
    respond(false, 'Message should be between 5 and 5000 characters.');
}

// ---- 4. Validate CAPTCHA against session token ----
if (!isset($_SESSION['captcha']) || !is_array($_SESSION['captcha'])) {
    respond(false, 'CAPTCHA expired. Please refresh and try again.', ['captcha_invalid' => true]);
}

$captcha = $_SESSION['captcha'];

if (time() > $captcha['expires']) {
    unset($_SESSION['captcha']);
    respond(false, 'CAPTCHA expired. Please refresh and try again.', ['captcha_invalid' => true]);
}

if (!hash_equals($captcha['token'], $token)) {
    respond(false, 'CAPTCHA token mismatch. Please refresh and try again.', ['captcha_invalid' => true]);
}

if ((int)$answer !== (int)$captcha['answer']) {
    // Consume token on failure so it can't be brute-forced
    unset($_SESSION['captcha']);
    respond(false, 'CAPTCHA answer is incorrect. Please try again.', ['captcha_invalid' => true]);
}

// Consume token on success (one-time use)
unset($_SESSION['captcha']);

// ---- 5. Sanitize for email headers ----
$name_safe  = str_replace(["\r", "\n"], '', $name);
$email_safe = str_replace(["\r", "\n"], '', $email);

// ---- 6. Build email ----
$subject = "New contact message from $SITE_NAME";

$body = "You received a new message from your contact form.\n\n"
      . "Name:    $name_safe\n"
      . "Email:   $email_safe\n"
      . "IP:      $ip\n"
      . "Time:    " . date('Y-m-d H:i:s') . "\n"
      . "----------------------------------------\n\n"
      . "$message\n";

$headers  = "From: $SITE_NAME <$FROM_EMAIL>\r\n";
$headers .= "Reply-To: $name_safe <$email_safe>\r\n";
$headers .= "X-Mailer: PHP/" . phpversion() . "\r\n";
$headers .= "MIME-Version: 1.0\r\n";
$headers .= "Content-Type: text/plain; charset=UTF-8\r\n";

$sent = @mail($TO_EMAIL, $subject, $body, $headers);

if (!$sent) {
    // Log for debugging but don't expose details to client
    error_log("Contact form: mail() failed for $TO_EMAIL");
    respond(false, 'Could not send your message right now. Please try again later.');
}

// ---- 7. Done ----
respond(true, 'Thanks! Your message has been sent.');