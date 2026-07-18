<?php

require_once __DIR__ . '/../includes/functions.php';

header('Access-Control-Allow-Origin: *');

json_response([
    'success' => true,
    'message' => 'Сервис работает',
    'data' => [
        'status' => 'ok',
        'timestamp' => date('c'),
        'checks' => [
            'storage_writable' => is_writable(DATA_DIR),
            'ai_configured' => !empty($_ENV['OPENAI_API_KEY']),
            'mail_configured' => !empty($_ENV['MAIL_HOST']),
        ],
    ],
]);
