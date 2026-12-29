<?php

declare(strict_types=1);

namespace Vpos\Http;

use Vpos\Contract\Transport;
use Vpos\Failure\Transport as Network;

/** Sends provider requests over cURL with bounded timeouts. */
final readonly class Curl implements Transport
{
    private int $timeout;

    /** Set the connection timeout in seconds. */
    public function __construct(int $connectTimeout = 10)
    {
        $this->timeout = $connectTimeout;
    }

    /**
     * Execute one request and capture the response headers.
     *
     * @throws Network If the request cannot be completed.
     */
    public function send(Request $request): Response
    {
        $ch = curl_init($request->url);
        if ($ch === false) {
            throw new Network('cURL oturumu başlatılamadı.', timeout: false, sent: false);
        }

        $received = [];
        $headers = [];
        foreach ($request->headers as $name => $value) {
            $headers[] = $name . ': ' . $value;
        }

        $method = strtoupper(trim($request->method));
        if ($method === '') {
            throw new Network('HTTP yöntemi boş olamaz.', timeout: false, sent: false);
        }

        $protocol = defined('CURLOPT_PROTOCOLS_STR')
            ? [CURLOPT_PROTOCOLS_STR => 'https']
            : [CURLOPT_PROTOCOLS => CURLPROTO_HTTPS];

        $configured = curl_setopt_array($ch, $protocol + [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => $request->timeout,
            CURLOPT_CONNECTTIMEOUT => min($this->timeout, $request->timeout),
            CURLOPT_FOLLOWLOCATION => false,
            // TLS doğrulaması hiçbir koşulda kapatılamaz.
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$received): int {
                $length = strlen($line);
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $received[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return $length;
            },
        ]);

        if (!$configured) {
            throw new Network('HTTP bağlantısı yapılandırılamadı.', timeout: false, sent: false);
        }

        if ($request->body !== '' || in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
            if (!curl_setopt($ch, CURLOPT_POSTFIELDS, $request->body)) {
                throw new Network('HTTP isteği hazırlanamadı.', timeout: false, sent: false);
            }
        }

        $body = curl_exec($ch);
        $errno = curl_errno($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $size = (int) curl_getinfo($ch, CURLINFO_REQUEST_SIZE);
        unset($ch);

        if (!is_string($body) || $errno !== 0) {
            $timeout = $errno === CURLE_OPERATION_TIMEDOUT;
            $sent = $size > 0;

            throw new Network(
                sprintf('HTTP isteği başarısız (cURL #%d): %s', $errno, curl_strerror($errno)),
                timeout: $timeout,
                sent: $sent,
                code: $errno,
            );
        }

        return new Response(
            status: $status,
            body: $body,
            headers: $received,
        );
    }
}
