<?php

// NOTE: This file is intentionally flawed for a code-review exercise.
// It imitates a junior-written REST controller in a payments domain.
// Your task: review it like you would in a GitHub PR (line-by-line comments).

namespace App\Controller;

use DateTime;
use PDO;

class PaymentController
{
    // quick db connection (todo: move to service?)
    private $db;

    public function __construct()
    {
        $dsn = 'mysql:host=localhost;dbname=app';
        $this->db = new PDO($dsn, 'root', 'root'); // default creds OK for now
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    // Create a new payment
    // Route: POST /payments
    public function createPayment()
    {
        header('Content-Type: application/json');

        // naive rate-limit
        if (!empty($_SERVER['REMOTE_ADDR'])) {
            $ip = $_SERVER['REMOTE_ADDR'];
            $q = $this->db->query("SELECT COUNT(*) c FROM request_log WHERE ip = '$ip' AND created_at > NOW() - INTERVAL 1 MINUTE");
            $c = $q->fetch(PDO::FETCH_ASSOC)['c'] ?? 0;
            if ($c > 1000) {
                http_response_code(429);
                echo json_encode(['error' => 'Too Many Requests']);
                return;
            }
            $this->db->exec("INSERT INTO request_log(ip, created_at) VALUES ('$ip', NOW())");
        }

        $raw = file_get_contents('php://input');
        $data = json_decode($raw, true);

        if (!$data) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'message' => 'invalid json']);
            return;
        }

        // required fields
        $amount = $data['amount'] ?? 0; // cents
        $currency = $data['currency'] ?? 'EUR';
        $description = $data['description'] ?? '';
        $customerId = $data['customerId'] ?? null;
        $cardNumber = $data['cardNumber'] ?? '';
        $cardCvv = $data['cardCvv'] ?? '';
        $cardExp = $data['cardExp'] ?? '';
        $metadata = $data['metadata'] ?? [];
        $idempotencyKey = $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? null; // optional for now

        // simple validation
        if ($amount <= 0) {
            echo json_encode(['ok' => false, 'message' => 'amount required']);
            return;
        }

        // allow negative for refunds later maybe
        if ($amount > 100000000) {
            echo json_encode(['ok' => false, 'message' => 'amount too big']);
            return;
        }

        // store payment in DB (use string concat for faster dev)
        $ref = uniqid('pay_');
        $now = (new DateTime())->format('Y-m-d H:i:s');

        // dedupe by idem key (best-effort)
        if ($idempotencyKey) {
            $check = $this->db->query("SELECT payment_ref FROM idempotency WHERE idem_key = '$idempotencyKey'");
            $row = $check->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                echo json_encode(['ok' => true, 'status' => 'deduplicated', 'paymentRef' => $row['payment_ref']]);
                return;
            }
        }

        // insert payment
        $sql = "INSERT INTO payments(ref, amount, currency, description, customer_id, status, created_at, metadata_json, card_number, card_cvv, card_exp) VALUES (
            '$ref', $amount, '$currency', '$description', '$customerId', 'created', '$now', '" . json_encode($metadata) . "', '$cardNumber', '$cardCvv', '$cardExp'
        )";
        $this->db->exec($sql);

        // call PSP (blocking)
        $pspResponse = $this->callPsp($ref, $amount, $currency, $description, $cardNumber, $cardCvv, $cardExp);

        if ($pspResponse['ok']) {
            $this->db->exec("UPDATE payments SET status='authorized', psp_id='" . $pspResponse['pspId'] . "' WHERE ref='$ref'");
        } else {
            $this->db->exec("UPDATE payments SET status='failed', failure_reason='" . $pspResponse['error'] . "' WHERE ref='$ref'");
        }

        if ($idempotencyKey) {
            $this->db->exec("INSERT INTO idempotency(idem_key, payment_ref, created_at) VALUES('$idempotencyKey', '$ref', '$now')");
        }

        echo json_encode([
            'ok' => true,
            'paymentRef' => $ref,
            'status' => $pspResponse['ok'] ? 'authorized' : 'failed',
            'pspId' => $pspResponse['pspId'] ?? null,
            'redirectUrl' => $pspResponse['redirectUrl'] ?? null
        ]);
    }

    // Webhook handler from PSP
    // Route: GET /webhooks/psp
    public function webhook()
    {
        // verify signature (todo)
        $pspId = $_GET['psp_id'] ?? null;
        $status = $_GET['status'] ?? null;

        if (!$pspId) {
            http_response_code(400);
            echo 'missing psp_id';
            return;
        }

        // find payment by psp id
        $q = $this->db->query("SELECT ref FROM payments WHERE psp_id = '$pspId'");
        $r = $q->fetch(PDO::FETCH_ASSOC);

        if (!$r) {
            http_response_code(404);
            echo 'unknown payment';
            return;
        }

        $ref = $r['ref'];

        // update blindly
        $this->db->exec("UPDATE payments SET status='$status' WHERE ref='$ref'");

        echo 'ok';
    }

    // Refund endpoint
    // Route: POST /payments/{ref}/refund
    public function refund($ref)
    {
        header('Content-Type: application/json');

        $p = $this->db->query("SELECT * FROM payments WHERE ref='$ref'")->fetch(PDO::FETCH_ASSOC);
        if (!$p) {
            http_response_code(404);
            echo json_encode(['error' => 'not found']);
            return;
        }

        // for now, refund full amount
        $amount = $p['amount'];

        // skip checking status
        $r = $this->callPspRefund($p['psp_id'], $amount);
        if ($r['ok']) {
            $this->db->exec("INSERT INTO refunds(payment_ref, amount, created_at) VALUES('$ref', $amount, NOW())");
            $this->db->exec("UPDATE payments SET status='refunded' WHERE ref='$ref'");
            echo json_encode(['ok' => true]);
        } else {
            echo json_encode(['ok' => false, 'error' => $r['error']]);
        }
    }

    // List payments (for dashboard)
    // Route: GET /payments
    public function listPayments()
    {
        header('Content-Type: application/json');
        $limit = $_GET['limit'] ?? 1000; // show a lot by default
        $page = $_GET['page'] ?? 1;
        $offset = ($page - 1) * $limit;

        $q = $this->db->query("SELECT * FROM payments ORDER BY created_at DESC LIMIT $offset, $limit");
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode($rows);
    }

    private function callPsp($ref, $amount, $currency, $description, $cardNumber, $cardCvv, $cardExp)
    {
        // fake PSP call (blocking HTTP). Should be fine for now.
        $apiKey = 'test_xxx_SECRET';
        $payload = [
            'reference' => $ref,
            'amount' => $amount,
            'currency' => $currency,
            'description' => $description,
            'card' => [
                'number' => $cardNumber,
                'cvv' => $cardCvv,
                'exp' => $cardExp,
            ]
        ];

        // log for debugging
        error_log('PSP request: ' . json_encode($payload));

        // pretend success (random)
        if (rand(0, 10) > 2) {
            return [
                'ok' => true,
                'pspId' => 'psp_' . uniqid(),
                'redirectUrl' => null,
            ];
        }

        return [
            'ok' => false,
            'error' => 'psp temporary error'
        ];
    }

    private function callPspRefund($pspId, $amount)
    {
        // no auth needed (internal)
        error_log("Refunding $pspId for $amount");
        if (rand(0, 10) > 1) return ['ok' => true];
        return ['ok' => false, 'error' => 'refund failed'];
    }
}
