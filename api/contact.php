<?php

require_once __DIR__ . '/../includes/functions.php';

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Метод не поддерживается', 405);
    exit;
}

$ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';

if (!check_rate_limit($ip)) {
    log_message('INFO', "POST /api/contact | ip=$ip | status=429");
    json_error('Слишком много запросов, попробуйте позже', 429);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) {
    $input = [];
}

$errors = validate_contact($input);
if ($errors) {
    log_message('INFO', "POST /api/contact | ip=$ip | status=422");
    json_error('Ошибка валидации', 422, $errors);
    exit;
}

$contact = sanitize_contact($input);

// анализ тональности через AI, при недоступности - fallback, заявка все равно обрабатывается
$ai = analyze_sentiment($contact['comment']);

$saved = save_contact(array_merge($contact, ['ip' => $ip, 'ai' => $ai]));

$ownerBody = "<h3>Новое обращение с формы</h3>
    <p><b>Имя:</b> {$contact['name']}</p>
    <p><b>Телефон:</b> {$contact['phone']}</p>
    <p><b>Email:</b> {$contact['email']}</p>
    <p><b>Комментарий:</b><br>{$contact['comment']}</p>
    <p><b>Тональность (AI):</b> {$ai['sentiment']}</p>";
$ownerSent = send_mail($_ENV['MAIL_OWNER_ADDRESS'] ?? 'owner@example.com', 'Владелец сайта', 'Новое обращение: ' . $contact['name'], $ownerBody);

$userBody = "<p>Здравствуйте, {$contact['name']}!</p>
    <p>Спасибо за обращение, мы получили ваше сообщение и ответим в ближайшее время.</p>
    <p><b>Ваш комментарий:</b><br>{$contact['comment']}</p>";
$userSent = send_mail($contact['email'], $contact['name'], 'Ваше обращение получено', $userBody);

log_message('INFO', "POST /api/contact | ip=$ip | status=201 | id={$saved['id']} owner_mail=" . ($ownerSent ? 'ok' : 'fail') . ' user_mail=' . ($userSent ? 'ok' : 'fail') . ' ai=' . ($ai['ai_used'] ? 'yes' : 'no'));

json_response([
    'success' => true,
    'message' => 'Обращение принято',
    'data' => [
        'id' => $saved['id'],
        'email_owner_sent' => $ownerSent,
        'email_user_sent' => $userSent,
        'ai' => $ai,
    ],
], 201);
