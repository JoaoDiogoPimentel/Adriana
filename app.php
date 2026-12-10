<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_set_cookie_params([
        'httponly' => true,
        'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'samesite' => 'Lax',
    ]);
    session_start();
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $directory = dirname(DATABASE_PATH);
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Não foi possível criar a pasta da base de dados: ' . $directory);
    }

    $pdo = new PDO('sqlite:' . DATABASE_PATH, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            email TEXT NOT NULL COLLATE NOCASE UNIQUE,
            password_hash TEXT NOT NULL,
            created_at TEXT NOT NULL
        )'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS appointments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL REFERENCES users(id),
            service TEXT NOT NULL,
            plan TEXT NOT NULL DEFAULT "individual",
            starts_at TEXT NOT NULL,
            ends_at TEXT NOT NULL,
            amount_cents INTEGER NOT NULL,
            currency TEXT NOT NULL DEFAULT "eur",
            status TEXT NOT NULL DEFAULT "pending",
            stripe_session_id TEXT UNIQUE,
            google_event_id TEXT UNIQUE,
            calendar_error TEXT,
            created_at TEXT NOT NULL
        )'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS password_reset_tokens (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
            token_hash TEXT NOT NULL UNIQUE,
            expires_at TEXT NOT NULL,
            created_at TEXT NOT NULL
        )'
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS password_reset_user_created ON password_reset_tokens(user_id, created_at)');
    $appointmentColumns = array_column($pdo->query('PRAGMA table_info(appointments)')->fetchAll(), 'name');
    if (!in_array('plan', $appointmentColumns, true)) {
        $pdo->exec('ALTER TABLE appointments ADD COLUMN plan TEXT NOT NULL DEFAULT "individual"');
    }
    $pdo->exec(
        'CREATE UNIQUE INDEX IF NOT EXISTS one_active_appointment_per_slot
         ON appointments(starts_at) WHERE status IN ("pending", "paid")'
    );

    return $pdo;
}

function services(): array
{
    return [
        'sessao-acompanhamento' => [
            'name' => 'Sessão de Acompanhamento',
            'category' => 'ACOMPANHAMENTO INDIVIDUAL',
            'price' => 6000,
            'description' => 'Sessão individual de acompanhamento com Adriana Iria.',
        ],
        'life-coaching' => [
            'name' => 'Life Coaching',
            'category' => 'DESENVOLVIMENTO HUMANO',
            'price' => 6000,
            'description' => 'Clarifique objetivos, ultrapasse bloqueios emocionais e transforme intenção em planos práticos.',
        ],
        'lideranca' => [
            'name' => 'Coaching de Liderança',
            'category' => 'LIDERANÇA',
            'price' => 6000,
            'description' => 'Lidere com inteligência emocional, empatia e foco em resultados sustentáveis.',
        ],
        'mulheres' => [
            'name' => 'Grupo de Apoio a Mulheres',
            'category' => 'CONEXÃO & EMPODERAMENTO',
            'price' => 6000,
            'description' => 'Um espaço seguro para partilhar, quebrar padrões limitadores e recuperar a autoconfiança.',
        ],
        'recuperacao-fisica' => [
            'name' => 'Recuperação Física',
            'category' => 'CORPO & REGENERAÇÃO',
            'price' => 6000,
            'description' => 'Massagem e alívio de tensões que cuidam do corpo e acolhem aquilo que nele se acumula.',
        ],
    ];
}

function booking_services(): array
{
    $services = services();
    unset($services['sessao-acompanhamento']);
    return $services;
}

function plans(): array
{
    return [
        'individual' => [
            'name' => 'Sessão Individual',
            'sessions' => 1,
            'price' => 6000,
            'label' => '60 MINUTOS',
            'description' => 'Uma sessão personalizada para trabalhar a sua necessidade atual.',
            'saving' => 'Tarifa base por sessão',
            'button' => 'Marcar sessão',
            'icon' => '◌',
        ],
        'pack-6' => [
            'name' => 'Pack Promocional · 6 sessões',
            'sessions' => 6,
            'price' => 32000,
            'label' => '6 × 60 MINUTOS',
            'description' => 'Um percurso consistente para criar novas práticas e consolidar resultados.',
            'saving' => 'Poupe 40 € · cerca de 53 € por sessão',
            'button' => 'Escolher 6 sessões',
            'icon' => '✳',
        ],
        'pack-12' => [
            'name' => 'Pack Promocional · 12 sessões',
            'sessions' => 12,
            'price' => 60000,
            'label' => '12 × 60 MINUTOS',
            'description' => 'Acompanhamento aprofundado para uma transformação sustentada ao longo do tempo.',
            'saving' => 'Poupe 120 € · 50 € por sessão',
            'button' => 'Escolher 12 sessões',
            'icon' => '❋',
        ],
    ];
}

function current_user(): ?array
{
    if (empty($_SESSION['user_id'])) {
        return null;
    }
    $statement = db()->prepare('SELECT id, name, email FROM users WHERE id = ?');
    $statement->execute([(int) $_SESSION['user_id']]);
    $user = $statement->fetch();
    return $user ?: null;
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function require_csrf(): void
{
    $submitted = $_POST['csrf_token'] ?? '';
    if (!is_string($submitted) || !hash_equals(csrf_token(), $submitted)) {
        http_response_code(400);
        exit('A sua sessão expirou. Volte atrás, atualize a página e tente novamente.');
    }
}

function escape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function money(int $cents): string
{
    return number_format($cents / 100, 0, ',', '.') . ' €';
}

function format_local_date(DateTimeImmutable $date): string
{
    $weekdays = [
        1 => 'segunda-feira',
        2 => 'terça-feira',
        3 => 'quarta-feira',
        4 => 'quinta-feira',
        5 => 'sexta-feira',
        6 => 'sábado',
        7 => 'domingo',
    ];
    $months = [
        1 => 'janeiro',
        2 => 'fevereiro',
        3 => 'março',
        4 => 'abril',
        5 => 'maio',
        6 => 'junho',
        7 => 'julho',
        8 => 'agosto',
        9 => 'setembro',
        10 => 'outubro',
        11 => 'novembro',
        12 => 'dezembro',
    ];

    return $weekdays[(int) $date->format('N')] . ', ' . $date->format('j') . ' de '
        . $months[(int) $date->format('n')] . ' · ' . $date->format('H:i');
}

function redirect(string $url): never
{
    header('Location: ' . $url);
    exit;
}

function flash(string $message, string $type = 'success'): void
{
    $_SESSION['flash'] = ['message' => $message, 'type' => $type];
}

function take_flash(): ?array
{
    $flash = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $flash;
}

function available_slots(string $date): array
{
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone(APP_TIMEZONE));
    if (!$parsed || $parsed->format('Y-m-d') !== $date) {
        return [];
    }

    $now = new DateTimeImmutable('now', new DateTimeZone(APP_TIMEZONE));
    $query = db()->prepare(
        'SELECT starts_at FROM appointments
         WHERE status = "paid" OR (status = "pending" AND created_at >= ?)'
    );
    $cutoff = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
        ->modify('-30 minutes')
        ->format(DateTimeInterface::ATOM);
    $query->execute([$cutoff]);
    $booked = array_flip(array_column($query->fetchAll(), 'starts_at'));

    $slots = [];
    for ($hour = 9; $hour <= 17; $hour++) {
        $start = $parsed->setTime($hour, 0);
        if ($start < $now->modify('+2 hours')) {
            continue;
        }
        $utc = $start->setTimezone(new DateTimeZone('UTC'))->format(DateTimeInterface::ATOM);
        if (!isset($booked[$utc])) {
            $slots[] = ['value' => sprintf('%02d:00', $hour), 'label' => $start->format('H:i')];
        }
    }
    return $slots;
}

function stripe_request(string $method, string $path, array $fields = []): array
{
    if (STRIPE_SECRET_KEY === '') {
        throw new RuntimeException('Os pagamentos online ainda não estão configurados.');
    }
    if (!function_exists('curl_init')) {
        throw new RuntimeException('A extensão cURL do PHP é necessária para processar pagamentos.');
    }

    $handle = curl_init('https://api.stripe.com/v1/' . ltrim($path, '/'));
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERPWD => STRIPE_SECRET_KEY . ':',
        CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
        CURLOPT_TIMEOUT => 20,
    ];
    if ($method === 'POST') {
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = http_build_query($fields);
    }
    curl_setopt_array($handle, $options);
    $body = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    $error = curl_error($handle);
    curl_close($handle);

    if ($body === false) {
        throw new RuntimeException($error ?: 'Não foi possível ligar à Stripe.');
    }
    $decoded = json_decode($body, true);
    if ($status < 200 || $status >= 300) {
        $stripeMessage = is_array($decoded) ? ($decoded['error']['message'] ?? '') : '';
        throw new RuntimeException($stripeMessage ?: ($error ?: 'A Stripe recusou o pedido de pagamento.'));
    }
    if (!is_array($decoded)) {
        throw new RuntimeException('O serviço de pagamentos devolveu uma resposta inválida.');
    }
    return $decoded;
}

function base64url(string $value): string
{
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
}

function google_access_token(): string
{
    if (GOOGLE_SERVICE_ACCOUNT_FILE === '' || !is_readable(GOOGLE_SERVICE_ACCOUNT_FILE)) {
        throw new RuntimeException('O Google Calendar ainda não está configurado.');
    }
    if (!function_exists('curl_init') || !function_exists('openssl_sign')) {
        throw new RuntimeException('As extensões cURL e OpenSSL do PHP são necessárias para o Google Calendar.');
    }

    $account = json_decode((string) file_get_contents(GOOGLE_SERVICE_ACCOUNT_FILE), true);
    if (!is_array($account) || empty($account['client_email']) || empty($account['private_key'])) {
        throw new RuntimeException('O ficheiro da conta de serviço Google é inválido.');
    }

    $issued = time();
    $header = base64url(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
    $claims = base64url(json_encode([
        'iss' => $account['client_email'],
        'scope' => 'https://www.googleapis.com/auth/calendar.events',
        'aud' => $account['token_uri'] ?? 'https://oauth2.googleapis.com/token',
        'iat' => $issued,
        'exp' => $issued + 3600,
    ], JSON_THROW_ON_ERROR));
    $unsigned = $header . '.' . $claims;
    if (!openssl_sign($unsigned, $signature, $account['private_key'], OPENSSL_ALGO_SHA256)) {
        throw new RuntimeException('Não foi possível assinar o pedido de acesso ao Google Calendar.');
    }

    $tokenUrl = $account['token_uri'] ?? 'https://oauth2.googleapis.com/token';
    $handle = curl_init($tokenUrl);
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $unsigned . '.' . base64url($signature),
        ]),
        CURLOPT_TIMEOUT => 20,
    ]);
    $body = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    $error = curl_error($handle);
    curl_close($handle);
    $response = is_string($body) ? json_decode($body, true) : null;
    if ($status < 200 || $status >= 300 || !is_array($response) || empty($response['access_token'])) {
        throw new RuntimeException($error ?: 'O Google não conseguiu autorizar o pedido ao calendário.');
    }
    return $response['access_token'];
}

function create_calendar_event(array $appointment, array $user): string
{
    $service = services()[$appointment['service']] ?? null;
    if (!$service) {
        throw new RuntimeException('O serviço selecionado não é reconhecido.');
    }
    $eventId = substr(hash('sha256', 'adriana-appointment-' . $appointment['id']), 0, 40);
    $start = new DateTimeImmutable($appointment['starts_at']);
    $end = new DateTimeImmutable($appointment['ends_at']);
    $attendees = [];
    foreach (array_unique([$user['email'], BOOKING_NOTIFICATION_EMAIL]) as $email) {
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('O endereço de e-mail para notificações de marcações não é válido.');
        }
        $attendees[] = ['email' => $email];
    }
    $payload = [
        'id' => $eventId,
        'summary' => $service['name'] . ' — ' . $user['name'],
        'description' => 'Marcado através de ' . APP_NAME . '. Duração da sessão: 60 minutos.',
        'start' => ['dateTime' => $start->format(DateTimeInterface::ATOM), 'timeZone' => APP_TIMEZONE],
        'end' => ['dateTime' => $end->format(DateTimeInterface::ATOM), 'timeZone' => APP_TIMEZONE],
        'attendees' => $attendees,
    ];
    $url = 'https://www.googleapis.com/calendar/v3/calendars/' . rawurlencode(GOOGLE_CALENDAR_ID) . '/events?sendUpdates=all';
    $handle = curl_init($url);
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . google_access_token(),
            'Content-Type: application/json',
        ],
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR),
        CURLOPT_TIMEOUT => 20,
    ]);
    $body = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    $error = curl_error($handle);
    curl_close($handle);
    if ($status === 409) {
        return $eventId;
    }
    $response = is_string($body) ? json_decode($body, true) : null;
    if ($status < 200 || $status >= 300 || !is_array($response) || empty($response['id'])) {
        throw new RuntimeException($error ?: 'Não foi possível criar o evento no Google Calendar.');
    }
    return $response['id'];
}

function stripe_signature_is_valid(string $body, string $header): bool
{
    if (STRIPE_WEBHOOK_SECRET === '') {
        return false;
    }
    $timestamp = null;
    $signatures = [];
    foreach (explode(',', $header) as $part) {
        $pair = explode('=', trim($part), 2);
        if (count($pair) !== 2) {
            continue;
        }
        if ($pair[0] === 't') {
            $timestamp = $pair[1];
        } elseif ($pair[0] === 'v1') {
            $signatures[] = $pair[1];
        }
    }
    if (!is_string($timestamp) || abs(time() - (int) $timestamp) > 300) {
        return false;
    }
    $expected = hash_hmac('sha256', $timestamp . '.' . $body, STRIPE_WEBHOOK_SECRET);
    foreach ($signatures as $signature) {
        if (hash_equals($expected, $signature)) {
            return true;
        }
    }
    return false;
}
