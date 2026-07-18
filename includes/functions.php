<?php

require_once __DIR__ . '/../vendor/autoload.php';

use PHPMailer\PHPMailer\PHPMailer;

// грузим .env руками, без composer-пакетов
foreach (file(__DIR__ . '/../.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    $line = trim($line);
    if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) {
        continue;
    }
    [$key, $value] = explode('=', $line, 2);
    $_ENV[trim($key)] = trim($value, " \t\"'");
}

define('DATA_DIR', __DIR__ . '/../data');
define('LOG_FILE', __DIR__ . '/../logs/app.log');
define('RATE_LIMIT_MAX', (int)($_ENV['RATE_LIMIT_MAX_REQUESTS'] ?? 5));
define('RATE_LIMIT_WINDOW', (int)($_ENV['RATE_LIMIT_WINDOW_SECONDS'] ?? 60));

function json_response($data, $status = 200)
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
}

function json_error($message, $status = 400, $errors = [])
{
    json_response(['success' => false, 'message' => $message, 'errors' => $errors ?: null], $status);
}

function log_message($level, $message)
{
    file_put_contents(LOG_FILE, '[' . date('Y-m-d H:i:s') . "] $level: $message" . PHP_EOL, FILE_APPEND | LOCK_EX);
}

function validate_contact($data)
{
    $errors = [];
    $name = trim($data['name'] ?? '');
    $phone = trim($data['phone'] ?? '');
    $email = trim($data['email'] ?? '');
    $comment = trim($data['comment'] ?? '');

    if (mb_strlen($name) < 2 || mb_strlen($name) > 100) {
        $errors['name'] = 'Имя должно быть от 2 до 100 символов';
    }
    if (!preg_match('/^\+?[0-9\s\-\(\)]{7,20}$/', $phone)) {
        $errors['phone'] = 'Некорректный формат телефона';
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors['email'] = 'Некорректный email';
    }
    if ($comment === '' || mb_strlen($comment) > 2000) {
        $errors['comment'] = 'Комментарий обязателен, максимум 2000 символов';
    }

    return $errors;
}

function sanitize_contact($data)
{
    return [
        'name' => htmlspecialchars(trim($data['name']), ENT_QUOTES, 'UTF-8'),
        'phone' => htmlspecialchars(trim($data['phone']), ENT_QUOTES, 'UTF-8'),
        'email' => filter_var(trim($data['email']), FILTER_SANITIZE_EMAIL),
        'comment' => htmlspecialchars(trim($data['comment']), ENT_QUOTES, 'UTF-8'),
    ];
}

// простой rate limit: N запросов на IP за окно в X секунд
function check_rate_limit($ip)
{
    $file = DATA_DIR . '/ratelimit.json';
    $data = file_exists($file) ? json_decode(file_get_contents($file), true) : [];
    if (!is_array($data)) {
        $data = [];
    }

    $now = time();
    $entry = $data[$ip] ?? ['count' => 0, 'start' => $now];

    if ($now - $entry['start'] > RATE_LIMIT_WINDOW) {
        $entry = ['count' => 0, 'start' => $now];
    }
    $entry['count']++;
    $data[$ip] = $entry;

    file_put_contents($file, json_encode($data), LOCK_EX);

    return $entry['count'] <= RATE_LIMIT_MAX;
}

// анализ тональности комментария через OpenAI, с fallback если AI недоступен
function analyze_sentiment($comment)
{
    $apiKey = $_ENV['OPENAI_API_KEY'] ?? '';
    if (!$apiKey) {
        log_message('WARNING', 'AI: ключ не задан, работаем без AI');
        return ['ai_used' => false, 'sentiment' => 'unknown'];
    }

    $ch = curl_init('https://api.openai.com/v1/chat/completions');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $apiKey],
        CURLOPT_POSTFIELDS => json_encode([
            'model' => $_ENV['OPENAI_MODEL'] ?? 'gpt-4o-mini',
            'messages' => [
                ['role' => 'system', 'content' => 'Определи тональность сообщения с формы обратной связи. Ответь одним словом: positive, neutral или negative.'],
                ['role' => 'user', 'content' => $comment],
            ],
            'max_tokens' => 5,
        ]),
    ]);
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    if (!$response || $error || $httpCode !== 200) {
        log_message('ERROR', 'AI: запрос к OpenAI не удался - ' . ($error ?: "http $httpCode"));
        return ['ai_used' => false, 'sentiment' => 'unknown'];
    }

    $text = strtolower(trim(json_decode($response, true)['choices'][0]['message']['content'] ?? ''));
    $sentiment = in_array($text, ['positive', 'neutral', 'negative']) ? $text : 'unknown';

    return ['ai_used' => true, 'sentiment' => $sentiment];
}

function send_mail($toEmail, $toName, $subject, $bodyHtml)
{
    $mail = new PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host = $_ENV['MAIL_HOST'] ?? '';
        $mail->SMTPAuth = true;
        $mail->Username = $_ENV['MAIL_USERNAME'] ?? '';
        $mail->Password = $_ENV['MAIL_PASSWORD'] ?? '';
        $mail->SMTPSecure = $_ENV['MAIL_ENCRYPTION'] ?? 'tls';
        $mail->Port = (int)($_ENV['MAIL_PORT'] ?? 587);
        $mail->CharSet = 'UTF-8';
        $mail->setFrom($_ENV['MAIL_FROM_ADDRESS'] ?? 'no-reply@example.com', $_ENV['MAIL_FROM_NAME'] ?? 'Site');
        $mail->addAddress($toEmail, $toName);
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body = $bodyHtml;
        $mail->send();
        return true;
    } catch (\Exception $e) {
        log_message('ERROR', 'Mail: не удалось отправить на ' . $toEmail . ' - ' . $mail->ErrorInfo);
        return false;
    }
}

function save_contact($contact)
{
    $file = DATA_DIR . '/contacts.json';
    $items = file_exists($file) ? json_decode(file_get_contents($file), true) : [];
    if (!is_array($items)) {
        $items = [];
    }

    $contact['id'] = uniqid('contact_', true);
    $contact['created_at'] = date('c');
    $items[] = $contact;

    file_put_contents($file, json_encode($items, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);

    return $contact;
}

set_exception_handler(function ($e) {
    log_message('ERROR', $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) {
        json_error('Внутренняя ошибка сервера', 500);
    }
});
