<?php
declare(strict_types=1);

require_once __DIR__ . '/app.php';

$body = file_get_contents('php://input');
$signature = $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '';
if (!is_string($body) || !stripe_signature_is_valid($body, (string) $signature)) {
    http_response_code(400);
    exit('Invalid Stripe signature.');
}

$event = json_decode($body, true);
if (!is_array($event) || empty($event['type'])) {
    http_response_code(400);
    exit('Invalid event payload.');
}

try {
    $object = $event['data']['object'] ?? [];
    if ($event['type'] === 'checkout.session.completed' && ($object['payment_status'] ?? '') === 'paid') {
        $appointmentId = (int) ($object['metadata']['appointment_id'] ?? 0);
        $lookup = db()->prepare(
            'SELECT a.*, u.name, u.email FROM appointments a
             JOIN users u ON u.id = a.user_id
             WHERE a.id = ? AND a.stripe_session_id = ?'
        );
        $lookup->execute([$appointmentId, (string) ($object['id'] ?? '')]);
        $appointment = $lookup->fetch();
        if (!$appointment) {
            http_response_code(400);
            exit('Appointment was not found.');
        }

        db()->prepare('UPDATE appointments SET status = "paid" WHERE id = ?')->execute([$appointmentId]);
        if (empty($appointment['google_event_id'])) {
            try {
                $eventId = create_calendar_event($appointment, ['name' => $appointment['name'], 'email' => $appointment['email']]);
                db()->prepare('UPDATE appointments SET google_event_id = ?, calendar_error = NULL WHERE id = ?')
                    ->execute([$eventId, $appointmentId]);
            } catch (Throwable $calendarException) {
                db()->prepare('UPDATE appointments SET calendar_error = ? WHERE id = ?')
                    ->execute([substr($calendarException->getMessage(), 0, 500), $appointmentId]);
                throw $calendarException;
            }
        }
    } elseif ($event['type'] === 'checkout.session.expired') {
        $appointmentId = (int) ($object['metadata']['appointment_id'] ?? 0);
        db()->prepare(
            'UPDATE appointments SET status = "expired"
             WHERE id = ? AND stripe_session_id = ? AND status = "pending"'
        )->execute([$appointmentId, (string) ($object['id'] ?? '')]);
    }
    http_response_code(200);
    echo 'ok';
} catch (Throwable $exception) {
    error_log('Stripe webhook error: ' . $exception->getMessage());
    http_response_code(500);
    echo 'Webhook processing failed.';
}
