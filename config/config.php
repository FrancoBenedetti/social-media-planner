<?php
declare(strict_types=1);

use App\Env;

require_once dirname(__DIR__) . '/src/Env.php';
Env::load(dirname(__DIR__) . '/.env');

return [
    'app' => [
        'env' => Env::get('APP_ENV', 'local'),
        'url' => Env::get('APP_URL', 'http://localhost:8000'),
        'timezone' => Env::get('APP_TIMEZONE', 'Africa/Johannesburg'),
        'key' => Env::get('APP_KEY', ''),
        'cron_secret' => Env::get('CRON_SECRET', ''),
        'github_repo' => Env::get('GITHUB_REPO', ''),
        'version' => trim((string) (@file_get_contents(dirname(__DIR__) . '/VERSION') ?: '1.0.0')),
    ],
    'db' => [
        'host' => Env::get('DB_HOST', '127.0.0.1'),
        'port' => (int) Env::get('DB_PORT', '3306'),
        'name' => Env::get('DB_NAME', 'social_planner'),
        'user' => Env::get('DB_USER', 'planner_user'),
        'pass' => Env::get('DB_PASS', ''),
    ],
    'ai' => [
        'url' => Env::get('AI_API_URL', 'https://api.openai.com/v1/chat/completions'),
        'key' => Env::get('AI_API_KEY', ''),
        'model' => Env::get('AI_MODEL', 'gpt-4o-mini'),
    ],
];
