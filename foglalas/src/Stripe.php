<?php
declare(strict_types=1);

/** A Stripe válasza hibát jelez, vagy a Stripe nem érhető el (httpStatus = 0). */
final class StripeError extends RuntimeException
{
    public function __construct(string $message, public readonly int $httpStatus = 0, public readonly string $stripeCode = '', public readonly string $param = '')
    {
        parent::__construct($message);
    }
}

/** A Stripe API minimális hívója. */
final class Stripe
{
    private const VERSION = '2026-12-16.endive';

    public function __construct(private string $secretKey) {}

    public function __invoke(string $method, string $path, array $params = [], ?string $idempotencyKey = null): array
    {
        $headers = ['Stripe-Version: ' . self::VERSION];
        if ($idempotencyKey !== null) {
            $headers[] = "Idempotency-Key: $idempotencyKey";
        }
        $c = curl_init('https://api.stripe.com/v1/' . $path);
        curl_setopt_array($c, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_USERPWD => $this->secretKey . ':',
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 20,
        ]);
        if ($method === 'POST') {
            curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($params));
        }
        $body = curl_exec($c);
        if ($body === false) {
            throw new StripeError('Nem érhető el: ' . curl_error($c));
        }
        $status = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        $data = json_decode($body, true);
        if ($status !== 200 || !is_array($data)) {
            throw new StripeError($data['error']['message'] ?? "HTTP $status", $status, $data['error']['code'] ?? '', $data['error']['param'] ?? '');
        }
        return $data;
    }
}
