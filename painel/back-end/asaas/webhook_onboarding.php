<?php

require_once __DIR__ . '/../../../config.php';
require_once __DIR__ . '/subscription_onboarding.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function respondAsaasWebhook(int $statusCode, string $message): void
{
    http_response_code($statusCode);
    echo json_encode(['status' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respondAsaasWebhook(405, 'method_not_allowed');
}

$webhookToken = (string) ($_ENV['ASAAS_WEBHOOK_TOKEN'] ?? (getenv('ASAAS_WEBHOOK_TOKEN') ?: ''));
$apiKey = (string) ($_ENV['ASAAS_API_KEY'] ?? (getenv('ASAAS_API_KEY') ?: ''));
if (
    strlen($webhookToken) < 32
    || strlen($webhookToken) > 255
    || ($apiKey !== '' && hash_equals($apiKey, $webhookToken))
) {
    error_log('Asaas onboarding webhook token is not configured.');
    respondAsaasWebhook(503, 'webhook_not_configured');
}

$providedToken = (string) ($_SERVER['HTTP_ASAAS_ACCESS_TOKEN'] ?? '');
if ($providedToken === '' && function_exists('getallheaders')) {
    foreach (getallheaders() as $name => $value) {
        if (strtolower((string) $name) === 'asaas-access-token') {
            $providedToken = (string) $value;
            break;
        }
    }
}
if ($providedToken === '' || !hash_equals($webhookToken, $providedToken)) {
    respondAsaasWebhook(401, 'unauthorized');
}

$contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($contentLength > 1048576) {
    respondAsaasWebhook(413, 'payload_too_large');
}

$input = fopen('php://input', 'rb');
if ($input === false) {
    respondAsaasWebhook(400, 'invalid_payload');
}
$rawPayload = stream_get_contents($input, 1048577);
fclose($input);
if (!is_string($rawPayload) || $rawPayload === '' || strlen($rawPayload) > 1048576) {
    respondAsaasWebhook(400, 'invalid_payload');
}

try {
    $event = json_decode($rawPayload, true, 512, JSON_THROW_ON_ERROR);
} catch (JsonException $exception) {
    respondAsaasWebhook(400, 'invalid_json');
}

if (!is_array($event)) {
    respondAsaasWebhook(400, 'invalid_event');
}

$eventId = (string) ($event['id'] ?? '');
$eventType = (string) ($event['event'] ?? '');
if (
    $eventId === ''
    || strlen($eventId) > 191
    || $eventType === ''
    || strlen($eventType) > 100
) {
    respondAsaasWebhook(400, 'invalid_event');
}

try {
    $activatedUserId = asaas_onboarding_handle_webhook(
        $conn_pdo,
        $eventId,
        $eventType,
        $rawPayload,
        $event
    );
} catch (Throwable $exception) {
    error_log('Asaas onboarding webhook processing failed.');
    respondAsaasWebhook(500, 'processing_failed');
}

if ($activatedUserId !== null) {
    try {
        asaas_onboarding_award_referral($activatedUserId);
    } catch (Throwable $exception) {
        error_log('Referral reward processing failed after webhook activation.');
    }
}

echo json_encode(['status' => 'received']);
