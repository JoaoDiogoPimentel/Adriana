<?php
declare(strict_types=1);

require_once __DIR__ . '/app.php';

function page_url(string $page): string
{
    return $page === 'home' ? '/' : '/?page=' . rawurlencode($page);
}

if (isset($_GET['action']) && $_GET['action'] === 'slots') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(available_slots((string) ($_GET['date'] ?? '')));
    exit;
}

$error = '';
$submittedEmail = isset($_POST['email']) && is_string($_POST['email']) ? $_POST['email'] : '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        require_csrf();
        $action = (string) ($_POST['action'] ?? '');

        if ($action === 'register') {
            $name = trim((string) ($_POST['name'] ?? ''));
            $email = strtolower(trim((string) ($_POST['email'] ?? '')));
            $password = (string) ($_POST['password'] ?? '');
            if ($name === '' || strlen($name) > 100 || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
                throw new RuntimeException('Introduza o seu nome e um endereço de e-mail válido.');
            }
            if (strlen($password) < 10) {
                throw new RuntimeException('Escolha uma palavra-passe com pelo menos 10 caracteres.');
            }
            $statement = db()->prepare('INSERT INTO users (name, email, password_hash, created_at) VALUES (?, ?, ?, ?)');
            $statement->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT), gmdate(DateTimeInterface::ATOM)]);
            session_regenerate_id(true);
            $_SESSION['user_id'] = (int) db()->lastInsertId();
            flash('Olá, ' . $name . '. A sua conta está pronta.');
            redirect('/');
        }

        if ($action === 'login') {
            $email = strtolower(trim((string) ($_POST['email'] ?? '')));
            $statement = db()->prepare('SELECT id, password_hash FROM users WHERE email = ?');
            $statement->execute([$email]);
            $user = $statement->fetch();
            if (!$user || !password_verify((string) ($_POST['password'] ?? ''), $user['password_hash'])) {
                throw new RuntimeException('O e-mail ou a palavra-passe não estão corretos.');
            }
            session_regenerate_id(true);
            $_SESSION['user_id'] = (int) $user['id'];
            flash('Sessão iniciada.');
            redirect('/');
        }

        if ($action === 'logout') {
            unset($_SESSION['user_id']);
            session_regenerate_id(true);
            redirect('/');
        }

        if ($action === 'forgot-password') {
            $email = strtolower(trim($submittedEmail));
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('Introduza um endereço de e-mail válido.');
            }
            if (!function_exists('mail') || !filter_var(RESET_EMAIL_FROM, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('A recuperação por e-mail ainda não está configurada neste site.');
            }

            $lookup = db()->prepare('SELECT id FROM users WHERE email = ?');
            $lookup->execute([$email]);
            $user = $lookup->fetch();
            if ($user) {
                $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
                $createdAt = $now->format(DateTimeInterface::ATOM);
                $recent = db()->prepare(
                    'SELECT 1 FROM password_reset_tokens WHERE user_id = ? AND created_at >= ? LIMIT 1'
                );
                $recent->execute([
                    $user['id'],
                    $now->modify('-5 minutes')->format(DateTimeInterface::ATOM),
                ]);
                if (!$recent->fetchColumn()) {
                    $token = bin2hex(random_bytes(32));
                    $tokenHash = hash('sha256', $token);
                    $connection = db();
                    $connection->prepare('DELETE FROM password_reset_tokens WHERE user_id = ?')
                        ->execute([$user['id']]);
                    $connection->prepare(
                        'INSERT INTO password_reset_tokens (user_id, token_hash, expires_at, created_at) VALUES (?, ?, ?, ?)'
                    )->execute([
                        $user['id'],
                        $tokenHash,
                        $now->modify('+30 minutes')->format(DateTimeInterface::ATOM),
                        $createdAt,
                    ]);

                    $resetUrl = APP_URL . '/?page=reset-password&token=' . rawurlencode($token);
                    $message = "Recebemos um pedido para redefinir a palavra-passe da sua conta Adriana Iria.\n\n"
                        . "Abra este link nos próximos 30 minutos para escolher uma nova palavra-passe:\n"
                        . $resetUrl . "\n\n"
                        . "Se não pediu esta alteração, ignore este e-mail.";
                    $headers = "From: Adriana Iria <" . RESET_EMAIL_FROM . ">\r\n"
                        . "Content-Type: text/plain; charset=UTF-8";
                    if (!mail($email, 'Redefinição da palavra-passe — Adriana Iria', $message, $headers)) {
                        $connection->prepare('DELETE FROM password_reset_tokens WHERE token_hash = ?')
                            ->execute([$tokenHash]);
                        error_log('Password reset email could not be sent.');
                        throw new RuntimeException('Não foi possível enviar o e-mail de recuperação. Tente novamente mais tarde.');
                    }
                }
            }

            flash('Se existir uma conta com esse e-mail, receberá um link de recuperação válido por 30 minutos.');
            redirect(page_url('login'));
        }

        if ($action === 'reset-password') {
            $token = $_POST['token'] ?? '';
            $password = $_POST['password'] ?? '';
            $passwordConfirmation = $_POST['password_confirmation'] ?? '';
            if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/', $token)) {
                throw new RuntimeException('Este link de recuperação é inválido ou expirou.');
            }
            if (!is_string($password) || strlen($password) < 10) {
                throw new RuntimeException('Escolha uma palavra-passe com pelo menos 10 caracteres.');
            }
            if (!is_string($passwordConfirmation) || !hash_equals($password, $passwordConfirmation)) {
                throw new RuntimeException('As palavras-passe não coincidem.');
            }

            $connection = db();
            $connection->exec('BEGIN IMMEDIATE');
            try {
                $lookup = $connection->prepare(
                    'SELECT user_id FROM password_reset_tokens WHERE token_hash = ? AND expires_at > ?'
                );
                $lookup->execute([
                    hash('sha256', $token),
                    gmdate(DateTimeInterface::ATOM),
                ]);
                $reset = $lookup->fetch();
                if (!$reset) {
                    throw new RuntimeException('Este link de recuperação é inválido ou expirou.');
                }

                $connection->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                    ->execute([password_hash($password, PASSWORD_DEFAULT), $reset['user_id']]);
                $connection->prepare('DELETE FROM password_reset_tokens WHERE user_id = ?')
                    ->execute([$reset['user_id']]);
                $connection->exec('COMMIT');
            } catch (Throwable $exception) {
                $connection->exec('ROLLBACK');
                throw $exception;
            }

            unset($_SESSION['user_id']);
            session_regenerate_id(true);
            flash('Palavra-passe atualizada. Inicie sessão com a nova palavra-passe.');
            redirect(page_url('login'));
        }

        if ($action === 'book') {
            $user = current_user();
            if (!$user) {
                flash('Inicie sessão ou crie uma conta para marcar uma sessão.', 'error');
                redirect(page_url('login'));
            }
            $serviceKey = (string) ($_POST['service'] ?? '');
            $service = booking_services()[$serviceKey] ?? null;
            $planKey = (string) ($_POST['plan'] ?? '');
            $plan = plans()[$planKey] ?? null;
            $date = (string) ($_POST['date'] ?? '');
            $time = (string) ($_POST['time'] ?? '');
            if (!$service || !$plan || !preg_match('/^\d{2}:00$/', $time)) {
                throw new RuntimeException('Escolha uma categoria, um plano e um horário disponível.');
            }
            $slots = array_column(available_slots($date), 'value');
            if (!in_array($time, $slots, true)) {
                throw new RuntimeException('Este horário já não está disponível. Escolha outro.');
            }

            $localStart = DateTimeImmutable::createFromFormat(
                '!Y-m-d H:i',
                $date . ' ' . $time,
                new DateTimeZone(APP_TIMEZONE)
            );
            if (!$localStart || $localStart->format('Y-m-d H:i') !== $date . ' ' . $time) {
                throw new RuntimeException('Escolha uma data e hora válidas.');
            }
            $start = $localStart->setTimezone(new DateTimeZone('UTC'));
            $end = $start->modify('+60 minutes');

            $connection = db();
            $connection->exec('BEGIN IMMEDIATE');
            try {
                $connection->prepare(
                    'UPDATE appointments SET status = "expired"
                     WHERE status = "pending" AND created_at < ?'
                )->execute([
                    (new DateTimeImmutable('now', new DateTimeZone('UTC')))
                        ->modify('-30 minutes')
                        ->format(DateTimeInterface::ATOM),
                ]);
                $insert = $connection->prepare(
                    'INSERT INTO appointments (user_id, service, plan, starts_at, ends_at, amount_cents, currency, status, created_at)
                     VALUES (?, ?, ?, ?, ?, ?, "eur", "pending", ?)'
                );
                $insert->execute([
                    $user['id'],
                    $serviceKey,
                    $planKey,
                    $start->format(DateTimeInterface::ATOM),
                    $end->format(DateTimeInterface::ATOM),
                    $plan['price'],
                    gmdate(DateTimeInterface::ATOM),
                ]);
                $appointmentId = (int) $connection->lastInsertId();
                $connection->exec('COMMIT');
            } catch (Throwable $exception) {
                $connection->exec('ROLLBACK');
                if ($exception instanceof PDOException && str_contains(strtolower($exception->getMessage()), 'unique')) {
                    throw new RuntimeException('Este horário acabou de ser reservado. Escolha outro.');
                }
                throw $exception;
            }

            try {
                $checkout = stripe_request('POST', 'checkout/sessions', [
                    'mode' => 'payment',
                    'success_url' => APP_URL . '/?page=confirmation&session_id={CHECKOUT_SESSION_ID}',
                    'cancel_url' => APP_URL . '/?page=home&cancelled=1',
                    'customer_email' => $user['email'],
                    'client_reference_id' => (string) $appointmentId,
                    'line_items' => [[
                        'quantity' => 1,
                        'price_data' => [
                            'currency' => 'eur',
                            'unit_amount' => $plan['price'],
                            'product_data' => [
                                'name' => $plan['name'],
                                'description' => $plan['sessions'] . ' sessão(ões) de 60 minutos de ' . $service['name'] . ' com Adriana Iria',
                            ],
                        ],
                    ]],
                    'metadata' => [
                        'appointment_id' => (string) $appointmentId,
                        'plan' => $planKey,
                        'service' => $serviceKey,
                        'session_count' => (string) $plan['sessions'],
                    ],
                    'expires_at' => time() + 1800,
                ]);
                $checkoutId = $checkout['id'] ?? '';
                $checkoutUrl = $checkout['url'] ?? '';
                if (!is_string($checkoutId) || $checkoutId === ''
                    || !is_string($checkoutUrl) || filter_var($checkoutUrl, FILTER_VALIDATE_URL) === false
                    || strtolower((string) parse_url($checkoutUrl, PHP_URL_SCHEME)) !== 'https') {
                    throw new RuntimeException('A Stripe não devolveu um endereço seguro de pagamento. Tente novamente.');
                }
                $connection->prepare('UPDATE appointments SET stripe_session_id = ? WHERE id = ?')
                    ->execute([$checkoutId, $appointmentId]);
                redirect($checkoutUrl);
            } catch (Throwable $exception) {
                $connection->prepare('UPDATE appointments SET status = "expired" WHERE id = ? AND status = "pending"')
                    ->execute([$appointmentId]);
                throw $exception;
            }
        }
    } catch (Throwable $exception) {
        $error = $exception->getMessage();
    }
}

$page = (string) ($_GET['page'] ?? 'home');
$allowedPages = ['home', 'login', 'register', 'forgot-password', 'reset-password', 'confirmation'];
if (!in_array($page, $allowedPages, true)) {
    $page = 'home';
}
$user = current_user();
$notice = take_flash();
$serviceList = services();
$bookingServiceList = booking_services();
$planList = plans();
$today = (new DateTimeImmutable('today', new DateTimeZone(APP_TIMEZONE)))->format('Y-m-d');
?>
<!doctype html>
<html lang="pt-PT">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#11110f">
    <meta name="description" content="Adriana Iria — Life Coaching, Coaching de Liderança, Grupo de Apoio a Mulheres e Recuperação Física. Transformação integrada para viver alinhada com o propósito.">
    <title><?= escape(APP_NAME) ?> — Mente, emoções e corpo</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Playfair+Display:wght@400;500;600&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/styles.css?v=<?= filemtime(__DIR__ . '/assets/styles.css') ?>">
    <script src="assets/app.js?v=<?= filemtime(__DIR__ . '/assets/app.js') ?>" defer></script>
</head>
<body>
<header class="site-header">
    <a class="wordmark" href="/" aria-label="Página inicial de Adriana Iria">
        <span class="brand-mark">AI</span>
        <span>ADRIANA <span class="brand-light">IRIA</span></span>
    </a>
    <button class="menu-toggle" type="button" aria-label="Abrir menu de navegação" aria-expanded="false" aria-controls="main-nav">
        <span class="menu-toggle-lines" aria-hidden="true"><span></span><span></span><span></span></span>
    </button>
    <nav class="main-nav" id="main-nav" aria-label="Navegação principal">
        <a href="/#sobre">Sobre mim</a>
        <a href="/#servicos">Serviços</a>
        <a href="/#plans">Pacotes</a>
        <a href="/#aic">AIC</a>
        <a href="/#book">Marcações</a>
        <?php if ($user): ?>
            <span class="welcome">Olá, <?= escape(explode(' ', $user['name'])[0]) ?></span>
            <form method="post" class="inline-form">
                <input type="hidden" name="csrf_token" value="<?= escape(csrf_token()) ?>">
                <input type="hidden" name="action" value="logout">
                <button class="nav-link" type="submit">Terminar sessão</button>
            </form>
        <?php else: ?>
            <a href="/?page=login">Entrar</a>
            <a class="button button-small button-outline" href="/?page=register">Junte-se à Adriana</a>
        <?php endif; ?>
    </nav>
</header>

<?php if ($notice): ?>
    <div class="notice notice-<?= escape($notice['type']) ?>" role="status"><?= escape($notice['message']) ?></div>
<?php endif; ?>
<?php if ($error !== ''): ?>
    <div class="notice notice-error" role="alert"><?= escape($error) ?></div>
<?php endif; ?>
<?php if (isset($_GET['cancelled'])): ?>
    <div class="notice notice-error">O pagamento foi cancelado. O seu horário fica reservado durante 30 minutos; pode escolher outra sessão abaixo.</div>
<?php endif; ?>

<main>
<?php if ($page === 'login' || $page === 'register'): ?>
    <section class="auth-wrap">
        <div class="auth-card">
            <span class="eyebrow">O SEU PRÓXIMO CAPÍTULO COMEÇA AQUI</span>
            <h1><?= $page === 'login' ? 'Que bom que voltou.' : 'Reserve um espaço para si.' ?></h1>
            <p class="muted"><?= $page === 'login' ? 'Inicie sessão para marcar a sua próxima sessão.' : 'Crie uma conta para marcar a sua primeira sessão.' ?></p>
            <form method="post" class="auth-form" autocomplete="on">
                <input type="hidden" name="csrf_token" value="<?= escape(csrf_token()) ?>">
                <input type="hidden" name="action" value="<?= $page === 'login' ? 'login' : 'register' ?>">
                <?php if ($page === 'register'): ?>
                    <label for="name">O seu nome</label>
                    <input id="name" name="name" autocomplete="name" required maxlength="100">
                <?php endif; ?>
                <label for="email">Endereço de e-mail</label>
                <input id="email" name="email" type="email" autocomplete="<?= $page === 'login' ? 'username' : 'email' ?>" value="<?= $page === 'login' ? escape($submittedEmail) : '' ?>" required maxlength="190">
                <label for="password">Palavra-passe</label>
                <input id="password" name="password" type="password" autocomplete="<?= $page === 'login' ? 'current-password' : 'new-password' ?>" minlength="10" required>
                <button class="button button-gold button-full" type="submit"><?= $page === 'login' ? 'Iniciar sessão' : 'Criar conta' ?></button>
            </form>
            <p class="auth-switch">
                <?= $page === 'login' ? 'Ainda não tem conta?' : 'Já tem uma conta?' ?>
                <a href="<?= page_url($page === 'login' ? 'register' : 'login') ?>"><?= $page === 'login' ? 'Crie a sua conta' : 'Inicie sessão' ?></a>
            </p>
            <?php if ($page === 'login'): ?>
                <p class="auth-switch"><a href="<?= page_url('forgot-password') ?>">Esqueceu-se da palavra-passe?</a></p>
            <?php endif; ?>
        </div>
        <aside class="auth-aside">
            <span class="eyebrow">UM MOMENTO SÓ PARA SI</span>
            <p class="serif">“Merece um espaço para respirar, reencontrar-se e seguir em frente com intenção.”</p>
            <span class="gold-rule"></span>
            <span class="small-caps">ADRIANA IRIA · BEM-ESTAR E LIDERANÇA</span>
        </aside>
    </section>
<?php elseif ($page === 'forgot-password'): ?>
    <section class="auth-wrap">
        <div class="auth-card">
            <span class="eyebrow">RECUPERAÇÃO DE CONTA</span>
            <h1>Redefina a sua palavra-passe.</h1>
            <p class="muted">Introduza o e-mail associado à sua conta. Se existir uma conta, enviaremos um link válido por 30 minutos.</p>
            <form method="post" class="auth-form" autocomplete="on">
                <input type="hidden" name="csrf_token" value="<?= escape(csrf_token()) ?>">
                <input type="hidden" name="action" value="forgot-password">
                <label for="email">Endereço de e-mail</label>
                <input id="email" name="email" type="email" autocomplete="email" value="<?= escape($submittedEmail) ?>" required maxlength="190">
                <button class="button button-gold button-full" type="submit">Enviar link de recuperação</button>
            </form>
            <p class="auth-switch"><a href="<?= page_url('login') ?>">Voltar ao início de sessão</a></p>
        </div>
        <aside class="auth-aside">
            <span class="eyebrow">A SUA CONTA, EM SEGURANÇA</span>
            <p class="serif">“O link de recuperação é pessoal e só pode ser usado uma vez.”</p>
            <span class="gold-rule"></span>
            <span class="small-caps">ADRIANA IRIA</span>
        </aside>
    </section>
<?php elseif ($page === 'reset-password'): ?>
    <?php
    $resetToken = isset($_GET['token']) && is_string($_GET['token']) ? $_GET['token'] : '';
    $resetTokenValid = false;
    if (preg_match('/^[a-f0-9]{64}$/', $resetToken)) {
        $tokenLookup = db()->prepare(
            'SELECT 1 FROM password_reset_tokens WHERE token_hash = ? AND expires_at > ?'
        );
        $tokenLookup->execute([
            hash('sha256', $resetToken),
            gmdate(DateTimeInterface::ATOM),
        ]);
        $resetTokenValid = (bool) $tokenLookup->fetchColumn();
    }
    ?>
    <section class="auth-wrap">
        <div class="auth-card">
            <span class="eyebrow">RECUPERAÇÃO DE CONTA</span>
            <h1>Escolha uma nova palavra-passe.</h1>
            <?php if ($resetTokenValid): ?>
                <p class="muted">Escolha uma palavra-passe com pelo menos 10 caracteres.</p>
                <form method="post" class="auth-form" autocomplete="on">
                    <input type="hidden" name="csrf_token" value="<?= escape(csrf_token()) ?>">
                    <input type="hidden" name="action" value="reset-password">
                    <input type="hidden" name="token" value="<?= escape($resetToken) ?>">
                    <label for="password">Nova palavra-passe</label>
                    <input id="password" name="password" type="password" autocomplete="new-password" minlength="10" required>
                    <label for="password-confirmation">Confirme a palavra-passe</label>
                    <input id="password-confirmation" name="password_confirmation" type="password" autocomplete="new-password" minlength="10" required>
                    <button class="button button-gold button-full" type="submit">Guardar nova palavra-passe</button>
                </form>
            <?php else: ?>
                <p class="muted">Este link é inválido ou expirou. Peça um novo link de recuperação.</p>
                <a class="button button-gold button-full" href="<?= page_url('forgot-password') ?>">Pedir novo link</a>
            <?php endif; ?>
        </div>
        <aside class="auth-aside">
            <span class="eyebrow">A SUA CONTA, EM SEGURANÇA</span>
            <p class="serif">“Use uma palavra-passe única e difícil de adivinhar.”</p>
            <span class="gold-rule"></span>
            <span class="small-caps">ADRIANA IRIA</span>
        </aside>
    </section>
<?php elseif ($page === 'confirmation'): ?>
    <?php
    $appointment = null;
    $confirmationPlan = null;
    $confirmationSession = (string) ($_GET['session_id'] ?? '');
    if ($user && $confirmationSession !== '') {
        $lookup = db()->prepare(
            'SELECT service, plan, starts_at, status FROM appointments WHERE stripe_session_id = ? AND user_id = ?'
        );
        $lookup->execute([$confirmationSession, $user['id']]);
        $appointment = $lookup->fetch() ?: null;
        if ($appointment) {
            $confirmationPlan = $planList[$appointment['plan']] ?? null;
        }
    }
    ?>
    <section class="confirmation">
        <span class="success-icon">✓</span>
        <span class="eyebrow">UM ESPAÇO SÓ PARA SI</span>
        <h1><?= $appointment && $appointment['status'] === 'paid' ? 'O seu pagamento foi confirmado.' : 'Agradecemos a sua marcação.' ?></h1>
        <?php if ($appointment): ?>
            <?php if ($confirmationPlan): ?>
                <p class="muted"><strong><?= escape($confirmationPlan['name']) ?></strong> · <?= money($confirmationPlan['price']) ?></p>
            <?php endif; ?>
            <p class="muted"><?= escape($serviceList[$appointment['service']]['name']) ?> · <?= escape(format_local_date((new DateTimeImmutable($appointment['starts_at']))->setTimezone(new DateTimeZone(APP_TIMEZONE)))) ?></p>
            <?php if ($confirmationPlan && $confirmationPlan['sessions'] > 1): ?>
                <p class="muted">A data escolhida fica marcada como a primeira sessão. As restantes sessões serão combinadas consigo após a compra. Receberá um convite de calendário para esta primeira sessão.</p>
            <?php else: ?>
                <p class="muted">Receberá um convite de calendário por e-mail para a sua sessão.</p>
            <?php endif; ?>
        <?php else: ?>
            <p class="muted">O seu pagamento está a ser confirmado. Em breve receberá a confirmação e um convite de calendário.</p>
        <?php endif; ?>
        <a class="button button-gold" href="/">Voltar à página inicial</a>
    </section>
<?php else: ?>
    <section class="hero">
        <div class="hero-content">
            <span class="eyebrow"><span class="eyebrow-dot"></span> MENTE · EMOÇÕES · CORPO</span>
            <h1>Viva alinhada<br>com o seu <em>propósito.</em></h1>
            <p class="hero-copy">Potencio a sua liderança interior e o seu bem-estar integral. Cuidar da mente que lidera e do corpo que transforma é o caminho para uma vida com mais presença, vitalidade e sentido.</p>
            <a class="button button-gold" href="#plans">Conheça os pacotes <span aria-hidden="true">↗</span></a>
            <div class="hero-note">
                <span class="note-stars">MENTE</span>
                <span>EMOÇÕES · CORPO · PROPÓSITO</span>
            </div>
        </div>
        <div class="hero-art" aria-label="Sol dourado abstrato e linhas ondulantes">
            <div class="sun"></div>
            <div class="orbit orbit-one"></div>
            <div class="orbit orbit-two"></div>
            <div class="hero-caption"><span>01 / 02</span><span>CORPO · MENTE · TRANSFORMAÇÃO</span></div>
            <div class="hero-quote">A relação mais importante<br>é a que tem consigo.</div>
        </div>
        <a class="scroll-cue" href="#plans">DESCUBRA MAIS <span>↓</span></a>
    </section>

    <section class="intro-strip" id="approach">
        <span>TRANSFORMAÇÃO INTEGRADA</span>
        <p>Uma abordagem que conecta a sua força interior ao bem-estar do seu corpo.</p>
    </section>

    <section class="about-section section-pad" id="sobre">
        <img class="about-image" src="assets/05A8F8E5-B3C8-4BE0-9F3A-1F62F5F6E0C6.png" alt="Adriana Iria, coach e terapeuta de recuperação física" loading="lazy">
        <div class="about-copy">
            <span class="eyebrow">A MINHA HISTÓRIA</span>
            <h2>Liderança que começa<br>no <em>autoconhecimento.</em></h2>
            <p>A minha trajetória nasce da união entre comunicação, desenvolvimento humano e cuidado físico. Licenciada em Marketing e Publicidade, assumi grandes palcos como oradora e apresentadora e tive uma formação sólida em Master Coaching e Desenvolvimento Humano.</p>
            <p>Enquanto Coach e Trainer na equipa de Ricardo Mendoza — especialista em Resultados Máximos — aperfeiçoei a capacidade de elevar atitudes, comportamentos e motivações. Ao longo de mais de uma década, aprendi que a verdadeira liderança também exige que cuidemos do corpo que executa e das emoções que orientam.</p>
            <p>Hoje, integro Life Coaching, Coaching de Liderança, apoio a mulheres e Recuperação Física numa missão clara: ajudar cada pessoa a viver alinhada com o seu propósito e com máxima vitalidade.</p>
        </div>
    </section>

    <section class="plans-section section-pad" id="plans" aria-labelledby="plans-title">
        <div class="section-heading plans-heading">
            <div>
                <span class="eyebrow">SERVIÇOS & ACOMPANHAMENTO</span>
                <h2 id="plans-title">Escolha o seu <em>caminho.</em></h2>
            </div>
            <p>Apoio integrado para a mente,<br>as emoções e o corpo.</p>
        </div>
        <div class="offerings-grid" id="servicos">
            <article class="offering-card">
                <span class="offering-number">01</span>
                <h3>Coaching de Vida</h3>
                <p>Clarifique os seus objetivos, supere bloqueios e transforme intenções em passos concretos.</p>
            </article>
            <article class="offering-card">
                <span class="offering-number">02</span>
                <h3>Coaching de Liderança</h3>
                <p>Desenvolva uma liderança com inteligência emocional, empatia e foco em resultados.</p>
            </article>
            <article class="offering-card">
                <span class="offering-number">03</span>
                <h3>Grupo de Apoio a Mulheres</h3>
                <p>Um espaço seguro de partilha, conexão e confiança para crescer em conjunto.</p>
            </article>
            <article class="offering-card">
                <span class="offering-number">04</span>
                <h3>Recuperação Física</h3>
                <p>Massagem, relaxamento e alívio de tensões para cuidar do corpo e recuperar vitalidade.</p>
            </article>
        </div>
        <div class="plans-subheading">
            <span class="eyebrow">PLANOS DE SESSÕES</span>
            <p>Escolha o ritmo que melhor acompanha os seus objetivos.</p>
        </div>
        <div class="plans-carousel" data-carousel>
            <div class="plans-viewport">
                <div class="plans-track">
                    <?php $planIndex = 0; foreach ($planList as $key => $plan): $planIndex++; ?>
                        <article class="plan-card <?= $key === 'pack-6' ? 'plan-featured' : '' ?>" aria-label="<?= escape($plan['name']) ?>">
                            <div class="plan-top"><span><?= sprintf('%02d', $planIndex) ?></span><span><?= escape($plan['label']) ?></span></div>
                            <div class="plan-icon" aria-hidden="true"><?= escape($plan['icon']) ?></div>
                            <h3><?= escape($plan['name']) ?></h3>
                            <p><?= escape($plan['description']) ?></p>
                            <div class="plan-price"><strong><?= money($plan['price']) ?></strong><small><?= escape($plan['saving']) ?></small></div>
                            <a class="button button-gold button-full" href="#book" data-plan-select="<?= escape($key) ?>"><?= escape($plan['button']) ?></a>
                        </article>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="carousel-controls" aria-label="Controlos do carrossel">
                <button type="button" class="carousel-arrow carousel-prev" aria-label="Plano anterior">←</button>
                <div class="carousel-dots" aria-label="Escolher plano"></div>
                <button type="button" class="carousel-arrow carousel-next" aria-label="Próximo plano">→</button>
            </div>
        </div>
    </section>

    <section class="aic-section" id="aic">
        <div class="aic-copy">
            <span class="eyebrow">CONTRIBUTO SOCIAL · AIC</span>
            <h2>Transformação que<br>também <em>se partilha.</em></h2>
            <p>O voluntariado na AIC é uma extensão natural dos meus valores: criar oportunidades para que mais pessoas acedam a ferramentas de desenvolvimento pessoal.</p>
            <p>Através de workshops práticos e de um acompanhamento humano, queremos democratizar o conhecimento, apoiar quem mais necessita e gerar impacto direto na comunidade.</p>
            <a class="button button-outline-dark" href="#plans">Conhecer os próximos workshops <span aria-hidden="true">↗</span></a>
        </div>
        <div class="aic-art" aria-hidden="true">
            <div class="aic-circle circle-one"></div>
            <div class="aic-circle circle-two"></div>
            <div class="aic-circle circle-three"></div>
            <span>AIC</span>
        </div>
    </section>

    <section class="booking-section section-pad" id="book">
        <div class="booking-copy">
            <span class="eyebrow">MARCAÇÕES INDIVIDUAIS</span>
            <h2>Abra espaço<br>para a sua <em>transformação.</em></h2>
            <p>Escolha a valência e o horário que lhe convêm. Cada sessão dura 60 minutos e é personalizada à sua realidade.</p>
            <div class="booking-details"><span>◷</span><span><strong>60 minutos, sempre</strong><small>Sessões privadas e individuais</small></span></div>
            <div class="booking-details"><span>✧</span><span><strong>Acompanhamento à sua medida</strong><small>Pagamento seguro com Stripe</small></span></div>
        </div>
        <div class="booking-card">
            <div class="booking-card-heading"><span class="eyebrow">MARQUE A SUA SESSÃO</span><span class="secure-mark">✦ PRIVADO E SEGURO</span></div>
            <?php if (!$user): ?>
                <div class="sign-in-prompt">
                    <div class="prompt-icon">✧</div>
                    <h3>Comece por si.</h3>
                    <p>Inicie sessão ou crie uma conta para escolher um plano, reservar o primeiro horário e pagar em segurança através da Stripe.</p>
                    <a class="button button-gold button-full" href="/?page=register">Criar conta</a>
                    <a class="text-link" href="/?page=login">Já tem conta? Inicie sessão</a>
                </div>
            <?php else: ?>
                <form method="post" class="booking-form" id="booking-form">
                    <input type="hidden" name="csrf_token" value="<?= escape(csrf_token()) ?>">
                    <input type="hidden" name="action" value="book">
                    <label for="plan">Escolha o seu plano</label>
                    <select id="plan" name="plan" required>
                        <?php foreach ($planList as $key => $plan): ?>
                            <option value="<?= escape($key) ?>"><?= escape($plan['name']) ?> — <?= money($plan['price']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <label for="service">Categoria do serviço</label>
                    <select id="service" name="service" required aria-describedby="service-description">
                        <?php foreach ($bookingServiceList as $key => $service): ?>
                            <option value="<?= escape($key) ?>" data-description="<?= escape($service['description']) ?>"><?= escape($service['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <p class="booking-hint" id="service-description"><?= escape(reset($bookingServiceList)['description']) ?></p>
                    <div class="field-row">
                        <div><label for="date">Escolha uma data</label><input id="date" name="date" type="date" min="<?= escape($today) ?>" required></div>
                        <div><label for="time">Horário disponível</label><select id="time" name="time" required disabled><option value="">Selecione primeiro uma data</option></select></div>
                    </div>
                    <p class="booking-hint" id="slot-hint">Os horários são apresentados à hora de Lisboa.</p>
                    <button class="button button-gold button-full" type="submit">Pagar com Stripe <span aria-hidden="true">↗</span></button>
                    <p class="payment-note">Será encaminhada para o checkout seguro da Stripe. O horário escolhido será a primeira sessão do pack; as restantes serão combinadas após o pagamento.</p>
                </form>
            <?php endif; ?>
        </div>
    </section>

    <section class="closing-quote">
        <span class="eyebrow">A SUA TRANSFORMAÇÃO COMEÇA NO INTERIOR</span>
        <p class="serif">“Cuide da mente que lidera.<br>Fortaleça o corpo que a acompanha.”</p>
        <span class="gold-rule"></span>
        <span class="small-caps">COM CARINHO, ADRIANA</span>
    </section>
<?php endif; ?>
</main>

<footer class="site-footer">
    <a class="wordmark footer-brand" href="/"><span class="brand-mark">AI</span><span>ADRIANA <span class="brand-light">IRIA</span></span></a>
    <span>© <?= date('Y') ?> ADRIANA IRIA · BEM-ESTAR E LIDERANÇA</span>
    <a href="#book">Reserve um espaço para si ↑</a>
</footer>
</body>
</html>
