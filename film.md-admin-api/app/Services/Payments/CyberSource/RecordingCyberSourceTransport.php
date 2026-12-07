<?php

namespace App\Services\Payments\CyberSource;

use Victoriabank\CyberSource\Exception\UnknownStatusException;
use Victoriabank\CyberSource\Transport;

/**
 * Wraps the real transport (official SDK or built-in) and hands every call to the EvidenceRecorder.
 * It changes nothing in what is sent or returned.
 */
class RecordingCyberSourceTransport implements Transport
{
    public function __construct(
        protected Transport $inner,
        protected EvidenceRecorder $recorder,
    ) {}

    public function inner(): Transport
    {
        return $this->inner;
    }

    public function baseUrl(): string
    {
        return $this->inner->baseUrl();
    }

    public function request(string $method, string $path, ?array $body = null): array
    {
        try {
            [$status, $data] = $this->inner->request($method, $path, $body);
        } catch (UnknownStatusException $exception) {
            $this->recorder->recordCall($method, $path, $body, $exception->httpStatus, null, $exception->getMessage());

            throw $exception;
        }

        $this->recorder->recordCall($method, $path, $body, (int) $status, $data);

        return [$status, $data];
    }
}
